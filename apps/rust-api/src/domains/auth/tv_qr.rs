use std::env;

use axum::{
    extract::State,
    http::{HeaderMap, StatusCode},
    routing::{get, post},
    Json, Router,
};
use chrono::{DateTime, Duration, Utc};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::{FromRow, MySqlPool};
use uuid::Uuid;

use crate::{
    shared::{authenticate, get_setting, issue_sanctum_token, ok_response, storage_url},
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/tv/initiate-session", get(initiate_session))
        .route("/api/tv/check-session", post(check_session))
        .route("/api/tv/confrim-session", post(confirm_session))
        .route("/api/web-qr-scan", post(web_qr_scan))
}

#[derive(Deserialize)]
struct SessionRequest {
    session_id: String,
}

#[derive(Deserialize)]
struct CheckSessionRequest {
    session_id: String,
    device_name: Option<String>,
    platform: Option<String>,
}

#[derive(Deserialize)]
struct WebQrScanRequest {
    session_id: String,
    #[serde(rename = "type")]
    qr_type: Option<String>,
}

#[derive(FromRow)]
struct TvSessionRow {
    id: u64,
    session_id: String,
    user_id: Option<u64>,
    confirmed_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
struct WebQrSessionRow {
    id: u64,
    created_at: DateTime<Utc>,
}

#[derive(FromRow)]
struct TvUserRow {
    id: u64,
    first_name: Option<String>,
    last_name: Option<String>,
    email: String,
    mobile: Option<String>,
    login_type: Option<String>,
    gender: Option<String>,
    date_of_birth: Option<chrono::NaiveDate>,
    email_verified_at: Option<DateTime<Utc>>,
    is_banned: Option<i8>,
    is_subscribe: Option<i8>,
    user_type: Option<String>,
    is_parental_lock_enable: Option<i8>,
    status: Option<i8>,
    last_notification_seen: Option<DateTime<Utc>>,
    created_at: Option<DateTime<Utc>>,
    updated_at: Option<DateTime<Utc>>,
    deleted_at: Option<DateTime<Utc>>,
    file_url: Option<String>,
    country_code: Option<String>,
    address: Option<String>,
}

impl TvUserRow {
    fn full_name(&self) -> String {
        match (&self.first_name, &self.last_name) {
            (Some(f), Some(l)) if !f.is_empty() || !l.is_empty() => {
                format!("{f} {l}").trim().to_owned()
            }
            (Some(f), None) if !f.is_empty() => f.clone(),
            _ => self.email.clone(),
        }
    }
}

#[derive(FromRow)]
struct DeviceRow {
    id: u64,
    user_id: Option<u64>,
    device_id: Option<String>,
    device_name: Option<String>,
    active_profile: Option<String>,
    platform: Option<String>,
    created_at: Option<DateTime<Utc>>,
    updated_at: Option<DateTime<Utc>>,
    deleted_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
struct SubscriptionRow {
    id: u64,
    plan_id: Option<u64>,
    user_id: Option<u64>,
    device_id: Option<String>,
    name: Option<String>,
    identifier: Option<String>,
    #[sqlx(rename = "type")]
    plan_interval_type: Option<String>,
    duration: Option<i64>,
    level: Option<i64>,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    tax_amount: Option<f64>,
    total_amount: Option<f64>,
    plan_type: Option<String>,
    status: Option<String>,
    is_manual: Option<i8>,
    payment_id: Option<u64>,
    start_date: Option<DateTime<Utc>>,
    end_date: Option<DateTime<Utc>>,
    created_at: Option<DateTime<Utc>>,
    updated_at: Option<DateTime<Utc>>,
}

async fn initiate_session(
    State(state): State<AppState>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let session_id = Uuid::new_v4().to_string();
    let expires_at = Utc::now() + Duration::minutes(5);

    sqlx::query(
        "INSERT INTO tv_login_sessions (session_id, expires_at, created_at, updated_at) \
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&session_id)
    .bind(expires_at.naive_utc())
    .execute(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "session_id": session_id,
            "expires_at": expires_at.to_rfc3339(),
        })),
    ))
}

async fn confirm_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SessionRequest>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    validate_uuid(&payload.session_id)?;

    let session_id: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM tv_login_sessions \
         WHERE session_id = ? AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1",
    )
    .bind(&payload.session_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(id) = session_id else {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({
                "status": false,
                "message": "Session not found or expired.",
            })),
        ));
    };

    sqlx::query(
        "UPDATE tv_login_sessions \
         SET user_id = ?, confirmed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(user.id)
    .bind(id)
    .execute(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "TV linked successfully.",
        })),
    ))
}

async fn check_session(
    State(state): State<AppState>,
    Json(payload): Json<CheckSessionRequest>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    validate_uuid(&payload.session_id)?;

    let mut tx = state.pool.begin().await?;

    let session: Option<TvSessionRow> = sqlx::query_as(
        "SELECT id, session_id, user_id, confirmed_at \
         FROM tv_login_sessions \
         WHERE session_id = ? AND confirmed_at IS NOT NULL AND confirmed_at < expires_at \
         LIMIT 1 FOR UPDATE",
    )
    .bind(&payload.session_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(session) = session else {
        return Ok((StatusCode::GONE, Json(json!({ "status": "expired" }))));
    };

    let (Some(_confirmed_at), Some(user_id)) = (session.confirmed_at, session.user_id) else {
        return Ok((
            StatusCode::OK,
            Json(json!({
                "status": false,
                "message": "Credentials do not match.",
                "data": { "error": "Unauthorised" }
            })),
        ));
    };

    let claimed = sqlx::query(
        "UPDATE tv_login_sessions \
         SET consumed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND consumed_at IS NULL",
    )
    .bind(session.id)
    .execute(&mut *tx)
    .await?;

    if claimed.rows_affected() != 1 {
        return Ok((StatusCode::CONFLICT, Json(json!({ "status": "consumed" }))));
    }

    tx.commit().await?;

    let user: Option<TvUserRow> = sqlx::query_as(
        "SELECT id, first_name, last_name, email, mobile, login_type, gender, date_of_birth, \
                email_verified_at, is_banned, is_subscribe, user_type, is_parental_lock_enable, \
                status, last_notification_seen, created_at, updated_at, deleted_at, file_url, \
                country_code, address \
         FROM users WHERE id = ? LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(user) = user else {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "status": "user_not_found" })),
        ));
    };

    let subscription: Option<SubscriptionRow> = sqlx::query_as(
        "SELECT id, plan_id, user_id, device_id, name, identifier, `type`, duration, level, \
                amount, discount_percentage, tax_amount, total_amount, plan_type, status, \
                is_manual, payment_id, start_date, end_date, created_at, updated_at \
         FROM subscriptions \
         WHERE user_id = ? AND status = 'active' AND (end_date IS NULL OR end_date > UTC_TIMESTAMP()) \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user.id)
    .fetch_optional(&state.pool)
    .await?;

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

    let devices: Vec<DeviceRow> = sqlx::query_as(
        "SELECT id, user_id, device_id, device_name, active_profile, platform, \
                created_at, updated_at, deleted_at \
         FROM devices WHERE user_id = ? AND deleted_at IS NULL",
    )
    .bind(user.id)
    .fetch_all(&state.pool)
    .await?;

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

        return Ok((
            StatusCode::NOT_ACCEPTABLE,
            Json(json!({
                "status": true,
                "status_code": 406,
                "message": "Your device limit has been reached.",
                "other_device": formatted_devices,
            })),
        ));
    }

    if user.is_banned.unwrap_or(0) == 1 || user.status.unwrap_or(0) == 0 {
        return Ok((
            StatusCode::OK,
            Json(json!({
                "status": false,
                "message": "Invalid login credentials.",
            })),
        ));
    }

    let app_name = get_setting(&state.pool, "app_name")
        .await?
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "OTT Platform".to_owned());

    let plain_token = issue_sanctum_token(&state.pool, user.id, &app_name, "[\"*\"]").await?;
    let token_id = plain_token
        .split_once('|')
        .and_then(|(id, _)| id.parse::<u64>().ok())
        .ok_or(ApiError::BadRequest("failed to parse issued token"))?;

    let first_profile_id: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(user.id)
    .fetch_optional(&state.pool)
    .await?;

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

    sqlx::query(
        "INSERT INTO devices \
         (user_id, sanctum_token_id, device_id, device_name, platform, active_profile, session_id, last_activity, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user.id)
    .bind(token_id)
    .bind(&device_id)
    .bind(&device_name)
    .bind(&platform)
    .bind(&active_profile_str)
    .bind(&session.session_id)
    .execute(&state.pool)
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

    Ok(ok_response("User login successfully.", resource))
}

async fn web_qr_scan(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<WebQrScanRequest>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    validate_uuid(&payload.session_id)?;

    if payload.qr_type.as_deref() == Some("television") {
        let tv_session_id: Option<u64> = sqlx::query_scalar(
            "SELECT id FROM tv_login_sessions \
             WHERE session_id = ? AND expires_at > UTC_TIMESTAMP() \
             LIMIT 1",
        )
        .bind(&payload.session_id)
        .fetch_optional(&state.pool)
        .await?;

        let Some(id) = tv_session_id else {
            return Ok((
                StatusCode::NOT_FOUND,
                Json(json!({
                    "status": false,
                    "message": "Session not found or expired.",
                })),
            ));
        };

        sqlx::query(
            "UPDATE tv_login_sessions \
             SET user_id = ?, confirmed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
             WHERE id = ?",
        )
        .bind(user.id)
        .bind(id)
        .execute(&state.pool)
        .await?;

        return Ok((
            StatusCode::OK,
            Json(json!({
                "status": true,
                "message": "TV linked successfully.",
            })),
        ));
    }

    let qr_session: Option<WebQrSessionRow> =
        sqlx::query_as("SELECT id, created_at FROM web_qr_sessions WHERE session_id = ? LIMIT 1")
            .bind(&payload.session_id)
            .fetch_optional(&state.pool)
            .await?;

    let Some(qr_session) = qr_session else {
        return Err(ApiError::NotFound);
    };

    if qr_session.created_at < Utc::now() - Duration::minutes(2) {
        return Ok((
            StatusCode::GONE,
            Json(json!({ "message": "QR session expired" })),
        ));
    }

    sqlx::query(
        "UPDATE web_qr_sessions \
         SET user_id = ?, status = 'authenticated', confirmed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(user.id)
    .bind(qr_session.id)
    .execute(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "QR scanned successfully.",
        })),
    ))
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

#[allow(dead_code)]
async fn _unused_pool_check(_pool: &MySqlPool) {}
