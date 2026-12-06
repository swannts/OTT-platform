use std::env;

use chrono::{Duration, Utc};
use serde_json::{json, Value};
use sqlx::MySqlPool;
use uuid::Uuid;

use crate::{
    shared::{get_setting, issue_sanctum_token, storage_url},
    ApiError,
};

use super::{
    models::{
        CheckSessionRequest, ServiceReply, SessionRequest, SubscriptionRow, WebQrScanRequest,
    },
    repository,
};

pub async fn initiate_session(pool: &MySqlPool) -> Result<ServiceReply, ApiError> {
    let session_id = Uuid::new_v4().to_string();
    let expires_at = Utc::now() + Duration::minutes(5);

    repository::insert_tv_login_session(pool, &session_id, expires_at.naive_utc()).await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "session_id": session_id,
            "expires_at": expires_at.to_rfc3339(),
        }),
    })
}

pub async fn confirm_session(
    pool: &MySqlPool,
    user_id: u64,
    payload: SessionRequest,
) -> Result<ServiceReply, ApiError> {
    validate_uuid(&payload.session_id)?;

    let Some(id) = repository::find_active_tv_session_id(pool, &payload.session_id).await? else {
        return Ok(ServiceReply::Json {
            status: 404,
            body: json!({
                "status": false,
                "message": "Session not found or expired.",
            }),
        });
    };

    repository::confirm_tv_login_session(pool, id, user_id).await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "TV linked successfully.",
        }),
    })
}

pub async fn check_session(
    pool: &MySqlPool,
    payload: CheckSessionRequest,
) -> Result<ServiceReply, ApiError> {
    validate_uuid(&payload.session_id)?;

    let mut tx = pool.begin().await?;

    let Some(session) =
        repository::find_confirmed_tv_session_for_update(&mut tx, &payload.session_id).await?
    else {
        return Ok(ServiceReply::Json {
            status: 410,
            body: json!({ "status": "expired" }),
        });
    };

    let (Some(_confirmed_at), Some(user_id)) = (session.confirmed_at, session.user_id) else {
        return Ok(ServiceReply::Json {
            status: 200,
            body: json!({
                "status": false,
                "message": "Credentials do not match.",
                "data": { "error": "Unauthorised" }
            }),
        });
    };

    let rows_affected = repository::consume_tv_login_session(&mut tx, session.id).await?;
    if rows_affected != 1 {
        return Ok(ServiceReply::Json {
            status: 409,
            body: json!({ "status": "consumed" }),
        });
    }

    tx.commit().await?;

    let Some(user) = repository::find_user_by_id(pool, user_id).await? else {
        return Ok(ServiceReply::Json {
            status: 404,
            body: json!({ "status": "user_not_found" }),
        });
    };

    let subscription = repository::find_active_subscription(pool, user.id).await?;

    let default_limit = env::var("DEVICE_LIMIT")
        .ok()
        .and_then(|v| v.parse::<i64>().ok())
        .unwrap_or(1)
        .max(1);
    let device_limit = subscription
        .as_ref()
        .and_then(|s| s.plan_type.as_deref())
        .and_then(|pt| extract_integer_limit(pt, "device-limit"))
        .unwrap_or(default_limit);

    let devices = repository::find_user_devices(pool, user.id).await?;

    if (devices.len() as i64) >= device_limit {
        let formatted_devices: Vec<Value> = devices
            .into_iter()
            .map(|d| {
                json!({
                    "id": d.id,
                    "user_id": d.user_id,
                    "device_id": d.device_id,
                    "device_name": d.device_name,
                    "active_profile": d.active_profile,
                    "platform": d.platform,
                    "created_at": d.created_at.map(|t| t.to_rfc3339()),
                    "updated_at": d.updated_at.map(|t| t.to_rfc3339()),
                    "deleted_at": d.deleted_at.map(|t| t.to_rfc3339()),
                })
            })
            .collect();

        return Ok(ServiceReply::Json {
            status: 406,
            body: json!({
                "status": true,
                "status_code": 406,
                "message": "Your device limit has been reached.",
                "other_device": formatted_devices,
            }),
        });
    }

    if user.is_banned.unwrap_or(0) == 1 || user.status.unwrap_or(0) == 0 {
        return Ok(ServiceReply::Json {
            status: 200,
            body: json!({
                "status": false,
                "message": "Invalid login credentials.",
            }),
        });
    }

    let app_name = get_setting(pool, "app_name")
        .await?
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "OTT Platform".to_owned());

    let plain_token = issue_sanctum_token(pool, user.id, &app_name, "[\"*\"]").await?;
    let token_id = plain_token
        .split_once('|')
        .and_then(|(id, _)| id.parse::<u64>().ok())
        .ok_or(ApiError::BadRequest("failed to parse issued token"))?;

    let first_profile_id = repository::find_first_profile_id(pool, user.id).await?;

    let device_id = Uuid::new_v4().to_string();
    let device_name = payload
        .device_name
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "TV device".to_owned());
    let platform = payload
        .platform
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "tv".to_owned());
    let active_profile_str = first_profile_id.map(|id| id.to_string());

    repository::insert_device(
        pool,
        user.id,
        token_id,
        &device_id,
        &device_name,
        &platform,
        active_profile_str.as_deref(),
        &session.session_id,
    )
    .await?;

    let plan_details = if user.is_subscribe.unwrap_or(0) == 1 {
        subscription.as_ref().map(format_plan_details)
    } else {
        None
    };

    let resource = json!({
        "id": user.id,
        "first_name": user.first_name,
        "last_name": user.last_name,
        "email": user.email,
        "mobile": user.mobile,
        "login_type": user.login_type,
        "gender": user.gender,
        "date_of_birth": user.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
        "email_verified_at": user.email_verified_at.map(|t| t.to_rfc3339()),
        "is_banned": user.is_banned,
        "is_subscribe": user.is_subscribe.unwrap_or(0),
        "user_type": user.user_type.as_deref().unwrap_or("user"),
        "is_parental_lock_enable": user.is_parental_lock_enable.unwrap_or(0),
        "status": user.status,
        "last_notification_seen": user.last_notification_seen.map(|t| t.to_rfc3339()),
        "created_at": user.created_at.map(|t| t.to_rfc3339()),
        "updated_at": user.updated_at.map(|t| t.to_rfc3339()),
        "deleted_at": user.deleted_at.map(|t| t.to_rfc3339()),
        "short_drama_session_token": Value::Null,
        "api_token": plain_token,
        "full_name": user.full_name(),
        "is_user_exist": true,
        "profile_image": storage_url(user.file_url.as_deref(), "image", "users"),
        "country_code": user.country_code,
        "media": Value::Null,
        "plan_details": plan_details,
        "session_id": session.session_id,
        "address": user.address,
    });

    Ok(ServiceReply::Ok {
        message: "User login successfully.",
        data: resource,
    })
}

pub async fn web_qr_scan(
    pool: &MySqlPool,
    user_id: u64,
    payload: WebQrScanRequest,
) -> Result<ServiceReply, ApiError> {
    validate_uuid(&payload.session_id)?;

    if payload.qr_type.as_deref() == Some("television") {
        let Some(id) = repository::find_active_tv_session_id(pool, &payload.session_id).await?
        else {
            return Ok(ServiceReply::Json {
                status: 404,
                body: json!({
                    "status": false,
                    "message": "Session not found or expired.",
                }),
            });
        };

        repository::confirm_tv_login_session(pool, id, user_id).await?;

        return Ok(ServiceReply::Json {
            status: 200,
            body: json!({
                "status": true,
                "message": "TV linked successfully.",
            }),
        });
    }

    let Some(qr_session) = repository::find_web_qr_session(pool, &payload.session_id).await? else {
        return Err(ApiError::NotFound);
    };

    if qr_session.created_at < Utc::now() - Duration::minutes(2) {
        return Ok(ServiceReply::Json {
            status: 410,
            body: json!({ "message": "QR session expired" }),
        });
    }

    repository::authenticate_web_qr_session(pool, qr_session.id, user_id).await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "QR scanned successfully.",
        }),
    })
}

fn validate_uuid(raw: &str) -> Result<Uuid, ApiError> {
    Uuid::parse_str(raw.trim()).map_err(|_| ApiError::BadRequest("invalid session_id UUID"))
}

fn format_plan_details(sub: &SubscriptionRow) -> Value {
    let plan_type_json: Value = sub
        .plan_type
        .as_deref()
        .and_then(|s| serde_json::from_str(s).ok())
        .unwrap_or(Value::Null);

    json!({
        "id": sub.id,
        "plan_id": sub.plan_id,
        "user_id": sub.user_id,
        "device_id": sub.device_id,
        "name": sub.name,
        "identifier": sub.identifier,
        "type": sub.plan_interval_type,
        "duration": sub.duration,
        "level": sub.level,
        "amount": sub.amount,
        "discount_percentage": sub.discount_percentage,
        "tax_amount": sub.tax_amount,
        "total_amount": sub.total_amount,
        "plan_type": plan_type_json,
        "status": sub.status,
        "is_manual": sub.is_manual,
        "payment_id": sub.payment_id,
        "start_date": sub.start_date.map(|t| t.format("%Y-%m-%d").to_string()),
        "end_date": sub.end_date.map(|t| t.format("%Y-%m-%d").to_string()),
        "created_at": sub.created_at.map(|t| t.format("%Y-%m-%d").to_string()),
        "updated_at": sub.updated_at.map(|t| t.format("%Y-%m-%d").to_string()),
    })
}

pub(crate) fn extract_integer_limit(snapshot_json: &str, slug: &str) -> Option<i64> {
    let parsed: Value = serde_json::from_str(snapshot_json).ok()?;
    find_limitation_in_value(&parsed, slug)
}

fn find_limitation_in_value(node: &Value, target_slug: &str) -> Option<i64> {
    match node {
        Value::Object(map) => {
            if map.get("slug").and_then(Value::as_str) == Some(target_slug) {
                let enabled = map
                    .get("limitation_value")
                    .or_else(|| map.get("enabled"))
                    .map(value_is_truthy)
                    .unwrap_or(false);
                if !enabled {
                    return None;
                }
                let raw_limit = map.get("limit")?;
                let inner = raw_limit.get("value").unwrap_or(raw_limit);
                return parse_positive_i64(inner);
            }
            for child in map.values() {
                if let Some(found) = find_limitation_in_value(child, target_slug) {
                    return Some(found);
                }
            }
            None
        }
        Value::Array(items) => {
            for child in items {
                if let Some(found) = find_limitation_in_value(child, target_slug) {
                    return Some(found);
                }
            }
            None
        }
        _ => None,
    }
}

fn value_is_truthy(val: &Value) -> bool {
    match val {
        Value::Bool(b) => *b,
        Value::Number(n) => n.as_i64().map(|v| v != 0).unwrap_or(false),
        Value::String(s) => matches!(s.as_str(), "1" | "true" | "TRUE" | "yes"),
        _ => false,
    }
}

fn parse_positive_i64(val: &Value) -> Option<i64> {
    match val {
        Value::Number(n) => n.as_i64().map(|v| v.max(1)),
        Value::String(s) => s.trim().parse::<i64>().ok().map(|v| v.max(1)),
        _ => None,
    }
}
