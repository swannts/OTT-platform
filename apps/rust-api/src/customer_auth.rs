use axum::{
    extract::State,
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};
use chrono::{NaiveDate, NaiveDateTime, Utc};
use rand::{distributions::Alphanumeric, Rng};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, MySql, MySqlPool, Transaction};
use uuid::Uuid;

use crate::{
    shared::{
        authenticate, get_setting, hash_laravel_bcrypt, ok_response, storage_url,
        verify_laravel_bcrypt, AuthUser, USER_MORPH,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/register", post(register))
        .route("/api/login", post(login))
        .route("/api/social-login", post(social_login))
        .route("/api/forgot-password", post(forgot_password))
        .route("/api/csrf-token", get(csrf_token))
        .route("/api/check-mobile-exists", post(check_mobile_exists))
        .route("/api/logout", get(logout))
        .route("/api/user", get(current_user))
        .route("/api/user-detail", get(user_detail))
        .route("/api/update-profile", post(update_profile))
        .route("/api/change-password", post(change_password))
        .route("/api/delete-account", post(delete_account))
        .route("/api/change-pin", post(change_pin))
        .route("/api/send-otp", get(send_otp))
        .route("/api/verify-otp", post(verify_otp))
        .route("/api/verify-pin", post(verify_pin))
        .route("/api/update-parental-lock", post(update_parental_lock))
}

#[derive(Debug, Clone, FromRow)]
struct UserRecord {
    id: u64,
    username: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
    email: String,
    mobile: Option<String>,
    login_type: Option<String>,
    file_url: Option<String>,
    gender: Option<String>,
    date_of_birth: Option<NaiveDate>,
    email_verified_at: Option<NaiveDateTime>,
    password: String,
    is_banned: i8,
    is_subscribe: i8,
    status: i8,
    last_notification_seen: Option<NaiveDateTime>,
    address: Option<String>,
    user_type: Option<String>,
    country_code: Option<String>,
    pin: Option<String>,
    pin_hash: Option<String>,
    otp: Option<String>,
    is_parental_lock_enable: Option<i8>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
    deleted_at: Option<NaiveDateTime>,
}

impl UserRecord {
    fn full_name(&self) -> String {
        let first = self.first_name.as_deref().unwrap_or("");
        let last = self.last_name.as_deref().unwrap_or("");
        let joined = format!("{first} {last}").trim().to_owned();
        if joined.is_empty() {
            self.email.clone()
        } else {
            joined
        }
    }
}

#[derive(Debug, Clone, FromRow)]
struct SubscriptionRecord {
    id: u64,
    plan_id: Option<i64>,
    user_id: Option<i64>,
    start_date: Option<NaiveDateTime>,
    end_date: Option<NaiveDateTime>,
    status: Option<String>,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    tax_amount: Option<f64>,
    total_amount: Option<f64>,
    name: Option<String>,
    identifier: Option<String>,
    #[sqlx(rename = "type")]
    plan_interval_type: Option<String>,
    duration: Option<i64>,
    level: i64,
    plan_type: Option<String>,
    payment_id: Option<i64>,
    device_id: Option<String>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
struct DeviceRecord {
    id: u64,
    user_id: Option<i64>,
    device_id: Option<String>,
    device_name: Option<String>,
    active_profile: Option<String>,
    platform: Option<String>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
    deleted_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
struct UserProfileLinks {
    about_self: Option<String>,
    expert: Option<String>,
    facebook_link: Option<String>,
    instagram_link: Option<String>,
    twitter_link: Option<String>,
    dribbble_link: Option<String>,
}

fn api_error_json(status: StatusCode, message: &str, extra: Option<Value>) -> Response {
    let mut body = json!({
        "status": false,
        "message": message,
    });
    if let (Some(obj), Some(Value::Object(ext))) = (body.as_object_mut(), extra) {
        for (k, v) in ext {
            obj.insert(k, v);
        }
    }
    (status, Json(body)).into_response()
}

fn is_valid_email(email: &str) -> bool {
    let trimmed = email.trim();
    let Some((local, domain)) = trimmed.split_once('@') else {
        return false;
    };
    !local.is_empty()
        && !domain.is_empty()
        && domain.contains('.')
        && !trimmed.contains(' ')
        && trimmed.len() <= 191
}

fn format_dt(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|v| v.format("%Y-%m-%d %H:%M:%S").to_string())
}

fn format_date(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|v| v.format("%Y-%m-%d").to_string())
}

pub(crate) fn plan_entitlement_integer_limit(
    plan_type_raw: Option<&str>,
    slug: &str,
) -> Option<i64> {
    let raw = plan_type_raw?.trim();
    if raw.is_empty() {
        return None;
    }
    let parsed: Value = serde_json::from_str(raw).ok()?;
    let mut found: Option<(bool, Option<i64>)> = None;

    fn walk(node: &Value, target: &str, found: &mut Option<(bool, Option<i64>)>) {
        if found.is_some() {
            return;
        }
        match node {
            Value::Object(map) => {
                if map.get("slug").and_then(Value::as_str) == Some(target) {
                    let enabled = map
                        .get("limitation_value")
                        .or_else(|| map.get("enabled"))
                        .map(|v| match v {
                            Value::Bool(b) => *b,
                            Value::Number(n) => n.as_i64().unwrap_or(0) != 0,
                            Value::String(s) => s == "1" || s.eq_ignore_ascii_case("true"),
                            _ => false,
                        })
                        .unwrap_or(false);
                    let limit_val = map.get("limit").and_then(|l| match l {
                        Value::Number(n) => n.as_i64(),
                        Value::String(s) => s.trim().parse::<i64>().ok(),
                        Value::Object(inner) => inner.get("value").and_then(|iv| match iv {
                            Value::Number(n) => n.as_i64(),
                            Value::String(s) => s.trim().parse::<i64>().ok(),
                            _ => None,
                        }),
                        _ => None,
                    });
                    *found = Some((enabled, limit_val));
                    return;
                }
                for child in map.values() {
                    walk(child, target, found);
                }
            }
            Value::Array(items) => {
                for child in items {
                    walk(child, target, found);
                }
            }
            _ => {}
        }
    }

    walk(&parsed, slug, &mut found);
    let (enabled, limit_val) = found?;
    if !enabled {
        return None;
    }
    limit_val.map(|v| v.max(1))
}

async fn fetch_active_subscription(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<SubscriptionRecord>, ApiError> {
    let sub: Option<SubscriptionRecord> = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, amount, discount_percentage, \
                tax_amount, total_amount, name, identifier, `type`, duration, level, plan_type, \
                payment_id, device_id, created_at, updated_at \
         FROM subscriptions \
         WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(sub)
}

fn serialize_plan_details(sub: &SubscriptionRecord) -> Value {
    let plan_type_json: Value = sub
        .plan_type
        .as_deref()
        .and_then(|raw| serde_json::from_str(raw).ok())
        .unwrap_or(Value::Null);
    json!({
        "id": sub.id,
        "plan_id": sub.plan_id,
        "user_id": sub.user_id,
        "start_date": format_date(sub.start_date),
        "end_date": format_date(sub.end_date),
        "status": sub.status,
        "amount": sub.amount,
        "discount_percentage": sub.discount_percentage,
        "tax_amount": sub.tax_amount,
        "total_amount": sub.total_amount,
        "name": sub.name,
        "identifier": sub.identifier,
        "type": sub.plan_interval_type,
        "duration": sub.duration,
        "level": sub.level,
        "plan_type": plan_type_json,
        "payment_id": sub.payment_id,
        "device_id": sub.device_id,
        "created_at": format_date(sub.created_at),
        "updated_at": format_date(sub.updated_at),
    })
}

async fn issue_token_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_name: &str,
    abilities_json: &str,
    expires_minutes: Option<i64>,
) -> Result<(u64, String), ApiError> {
    let plain: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(40)
        .map(char::from)
        .collect();
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let result = if let Some(mins) = expires_minutes {
        sqlx::query(
            "INSERT INTO personal_access_tokens \
             (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(USER_MORPH)
        .bind(user_id)
        .bind(token_name)
        .bind(digest)
        .bind(abilities_json)
        .bind(mins)
        .execute(&mut **tx)
        .await?
    } else {
        sqlx::query(
            "INSERT INTO personal_access_tokens \
             (tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(USER_MORPH)
        .bind(user_id)
        .bind(token_name)
        .bind(digest)
        .bind(abilities_json)
        .execute(&mut **tx)
        .await?
    };
    let id = result.last_insert_id();
    Ok((id, format!("{id}|{plain}")))
}

async fn issue_short_lived_device_mgmt_token(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<String, ApiError> {
    let plain: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(40)
        .map(char::from)
        .collect();
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let result = sqlx::query(
        "INSERT INTO personal_access_tokens \
         (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at) \
         VALUES (?, ?, 'device-management', ?, '[\"device-sessions:manage\"]', \
                 DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .bind(digest)
    .execute(pool)
    .await?;
    let id = result.last_insert_id();
    Ok(format!("{id}|{plain}"))
}

async fn check_device_limit_for_login(
    pool: &MySqlPool,
    user: &UserRecord,
    subscription: Option<&SubscriptionRecord>,
) -> Result<Option<Response>, ApiError> {
    sqlx::query(
        "DELETE FROM devices \
         WHERE user_id = ? \
           AND platform IN ('Windows', 'Linux', 'Mac', 'web') \
           AND updated_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)",
    )
    .bind(user.id)
    .execute(pool)
    .await?;

    let devices: Vec<DeviceRecord> = sqlx::query_as(
        "SELECT id, user_id, device_id, device_name, active_profile, platform, \
                created_at, updated_at, deleted_at \
         FROM devices \
         WHERE user_id = ? AND deleted_at IS NULL \
         ORDER BY id ASC",
    )
    .bind(user.id)
    .fetch_all(pool)
    .await?;

    let limit = subscription
        .and_then(|s| plan_entitlement_integer_limit(s.plan_type.as_deref(), "device-limit"))
        .unwrap_or(1);

    if (devices.len() as i64) < limit {
        return Ok(None);
    }

    let mgmt_token = issue_short_lived_device_mgmt_token(pool, user.id).await?;
    let now_str = Utc::now()
        .naive_utc()
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    let other_device: Vec<Value> = devices
        .into_iter()
        .map(|d| {
            json!({
                "id": d.id,
                "user_id": d.user_id,
                "device_id": d.device_id,
                "device_name": d.device_name,
                "active_profile": d.active_profile,
                "platform": d.platform,
                "created_at": format_dt(d.created_at),
                "updated_at": format_dt(d.updated_at),
                "deleted_at": format_dt(d.deleted_at),
                "session_id": Value::Null,
                "last_activity": now_str,
            })
        })
        .collect();

    Ok(Some(
        (
            StatusCode::NOT_ACCEPTABLE,
            Json(json!({
                "error": "Device limit reached.",
                "other_device": other_device,
                "device_management_token": mgmt_token,
            })),
        )
            .into_response(),
    ))
}

fn serialize_login_resource(
    user: &UserRecord,
    api_token: &str,
    plan_details: Option<&SubscriptionRecord>,
) -> Value {
    json!({
        "id": user.id,
        "first_name": user.first_name,
        "last_name": user.last_name,
        "email": user.email,
        "mobile": user.mobile,
        "login_type": user.login_type,
        "gender": user.gender,
        "date_of_birth": user.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
        "email_verified_at": format_dt(user.email_verified_at),
        "is_banned": user.is_banned,
        "is_subscribe": user.is_subscribe,
        "user_type": user.user_type.as_deref().unwrap_or("user"),
        "is_parental_lock_enable": user.is_parental_lock_enable.unwrap_or(0),
        "status": user.status,
        "last_notification_seen": format_dt(user.last_notification_seen),
        "created_at": format_dt(user.created_at),
        "updated_at": format_dt(user.updated_at),
        "deleted_at": format_dt(user.deleted_at),
        "short_drama_session_token": Value::Null,
        "api_token": api_token,
        "full_name": user.full_name(),
        "is_user_exist": true,
        "profile_image": storage_url(user.file_url.as_deref(), "image", "users"),
        "country_code": user.country_code,
        "media": [],
        "plan_details": plan_details.map(serialize_plan_details),
        "session_id": Value::Null,
        "address": user.address,
    })
}

async fn fetch_user_by_id(pool: &MySqlPool, id: u64) -> Result<Option<UserRecord>, ApiError> {
    let row: Option<UserRecord> = sqlx::query_as(
        "SELECT id, username, first_name, last_name, email, mobile, login_type, file_url, \
                gender, date_of_birth, email_verified_at, password, is_banned, is_subscribe, \
                status, last_notification_seen, address, user_type, country_code, pin, pin_hash, \
                otp, is_parental_lock_enable, created_at, updated_at, deleted_at \
         FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

#[derive(Deserialize)]
struct RegisterPayload {
    first_name: Option<String>,
    last_name: Option<String>,
    username: Option<String>,
    email: Option<String>,
    password: Option<String>,
    mobile: Option<String>,
    address: Option<String>,
    date_of_birth: Option<String>,
    login_type: Option<String>,
    gender: Option<String>,
    country_code: Option<String>,
    is_ajax: Option<Value>,
    device_name: Option<String>,
    platform: Option<String>,
}

async fn register(
    State(state): State<AppState>,
    Json(payload): Json<RegisterPayload>,
) -> Result<Response, ApiError> {
    let first_name = payload.first_name.as_deref().unwrap_or("").trim();
    let last_name = payload.last_name.as_deref().unwrap_or("").trim();
    let email = payload.email.as_deref().unwrap_or("").trim();
    let password = payload.password.as_deref().unwrap_or("");
    let raw_mobile = payload.mobile.as_deref().unwrap_or("").trim();

    if first_name.is_empty() || first_name.len() > 191 {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The first name field is required.",
            None,
        ));
    }
    if last_name.is_empty() || last_name.len() > 191 {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The last name field is required.",
            None,
        ));
    }
    if !is_valid_email(email) {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email field must be a valid email address.",
            None,
        ));
    }
    if password.len() < 8 {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The password field must be at least 8 characters.",
            None,
        ));
    }
    if raw_mobile.is_empty() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The mobile field is required.",
            None,
        ));
    }

    let is_ajax = payload
        .is_ajax
        .as_ref()
        .map(|v| v.as_str() == Some("1") || v.as_i64() == Some(1))
        .unwrap_or(false);
    let mobile = if is_ajax {
        let cc = payload.country_code.as_deref().unwrap_or("").trim();
        format!("+{cc}{raw_mobile}")
    } else {
        raw_mobile.to_owned()
    };

    let dob = payload
        .date_of_birth
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .and_then(|s| NaiveDate::parse_from_str(s.trim(), "%Y-%m-%d").ok());

    let password_hash = hash_laravel_bcrypt(password)?;
    let app_name = get_setting(&state.pool, "app_name")
        .await?
        .unwrap_or_else(|| "OTT".to_owned());

    let mut tx = state.pool.begin().await?;

    let email_exists: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM users WHERE email = ? AND deleted_at IS NULL")
            .bind(email)
            .fetch_one(&mut *tx)
            .await?;
    if email_exists > 0 {
        tx.rollback().await?;
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email has already been taken.",
            None,
        ));
    }

    let mobile_exists: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM users WHERE mobile = ? AND deleted_at IS NULL")
            .bind(&mobile)
            .fetch_one(&mut *tx)
            .await?;
    if mobile_exists > 0 {
        tx.rollback().await?;
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The mobile has already been taken.",
            None,
        ));
    }

    let insert_user = sqlx::query(
        "INSERT INTO users \
         (first_name, last_name, username, email, mobile, address, date_of_birth, password, \
          user_type, login_type, gender, country_code, status, is_banned, is_subscribe, \
          is_parental_lock_enable, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'user', ?, ?, ?, 1, 0, 0, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(first_name)
    .bind(last_name)
    .bind(payload.username.as_deref())
    .bind(email)
    .bind(&mobile)
    .bind(payload.address.as_deref())
    .bind(dob)
    .bind(password_hash)
    .bind(payload.login_type.as_deref())
    .bind(payload.gender.as_deref())
    .bind(payload.country_code.as_deref())
    .execute(&mut *tx)
    .await?;
    let user_id = insert_user.last_insert_id();

    if let Some(role_id) = sqlx::query_scalar::<_, u64>(
        "SELECT id FROM roles WHERE name = 'user' AND guard_name = 'web' LIMIT 1",
    )
    .fetch_optional(&mut *tx)
    .await?
    {
        sqlx::query(
            "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)",
        )
        .bind(role_id)
        .bind(USER_MORPH)
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    }

    let default_avatar = "/storage/avatars/image/icon2.png";
    let profile_res = sqlx::query(
        "INSERT INTO user_multi_profiles \
         (user_id, name, avatar, is_child_profile, created_at, updated_at) \
         VALUES (?, ?, ?, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(first_name.chars().take(12).collect::<String>())
    .bind(default_avatar)
    .execute(&mut *tx)
    .await?;
    let profile_id = profile_res.last_insert_id();

    let (token_id, api_token) =
        issue_token_in_tx(&mut tx, user_id, &app_name, "[\"*\"]", None).await?;

    let device_name = payload
        .device_name
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("OTT device");
    let platform = payload
        .platform
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("unknown");

    sqlx::query(
        "INSERT INTO devices \
         (user_id, sanctum_token_id, device_id, device_name, platform, active_profile, last_activity, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(token_id)
    .bind(Uuid::new_v4().to_string())
    .bind(device_name)
    .bind(platform)
    .bind(profile_id.to_string())
    .execute(&mut *tx)
    .await?;

    tx.commit().await?;

    Ok(ok_response(
        "User registered successfully.",
        json!({
            "id": user_id,
            "first_name": first_name,
            "last_name": last_name,
            "username": payload.username,
            "email": email,
            "mobile": mobile,
            "api_token": api_token,
            "avatar": Value::Null,
            "login_type": payload.login_type,
        }),
    )
    .into_response())
}

#[derive(Deserialize)]
struct LoginPayload {
    email: Option<String>,
    password: Option<String>,
    device_name: Option<String>,
    platform: Option<String>,
}

async fn login(
    State(state): State<AppState>,
    Json(payload): Json<LoginPayload>,
) -> Result<Response, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim();
    let password = payload.password.as_deref().unwrap_or("");

    if email.is_empty() || password.is_empty() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Email and password are required.",
            None,
        ));
    }

    let user: Option<UserRecord> = sqlx::query_as(
        "SELECT id, username, first_name, last_name, email, mobile, login_type, file_url, \
                gender, date_of_birth, email_verified_at, password, is_banned, is_subscribe, \
                status, last_notification_seen, address, user_type, country_code, pin, pin_hash, \
                otp, is_parental_lock_enable, created_at, updated_at, deleted_at \
         FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(email)
    .fetch_optional(&state.pool)
    .await?;

    let Some(user) = user else {
        return Ok(api_error_json(
            StatusCode::BAD_REQUEST,
            "Please register before login.",
            None,
        ));
    };

    let demo_enabled = get_setting(&state.pool, "demo_login").await?.as_deref() == Some("1");
    if !demo_enabled
        && (email == "demo@swann.com" || user.user_type.as_deref() == Some("demo_admin"))
    {
        return Ok(api_error_json(
            StatusCode::FORBIDDEN,
            "Demo login is disabled.",
            None,
        ));
    }

    if !verify_laravel_bcrypt(password, &user.password) {
        return Ok(api_error_json(
            StatusCode::OK,
            "These credentials do not match our records.",
            Some(json!({ "errors": { "error": "Unauthorised" } })),
        ));
    }

    if user.is_banned == 1 || user.status == 0 {
        return Ok(api_error_json(
            StatusCode::BAD_REQUEST,
            "Login failed. Your account is inactive or banned.",
            None,
        ));
    }

    let subscription = if user.is_subscribe == 1 {
        fetch_active_subscription(&state.pool, user.id).await?
    } else {
        None
    };

    if let Some(limit_response) =
        check_device_limit_for_login(&state.pool, &user, subscription.as_ref()).await?
    {
        return Ok(limit_response);
    }

    let app_name = get_setting(&state.pool, "app_name")
        .await?
        .unwrap_or_else(|| "OTT".to_owned());
    let device_name = payload
        .device_name
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("OTT device");
    let platform = payload
        .platform
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("unknown");

    let mut tx = state.pool.begin().await?;
    let (token_id, api_token) =
        issue_token_in_tx(&mut tx, user.id, &app_name, "[\"*\"]", None).await?;
    let active_profile: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(user.id)
    .fetch_optional(&mut *tx)
    .await?;

    sqlx::query(
        "INSERT INTO devices \
         (user_id, sanctum_token_id, device_id, device_name, platform, active_profile, last_activity, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user.id)
    .bind(token_id)
    .bind(Uuid::new_v4().to_string())
    .bind(device_name)
    .bind(platform)
    .bind(active_profile.map(|p| p.to_string()))
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    let body = serialize_login_resource(&user, &api_token, subscription.as_ref());
    Ok(ok_response("User login successfully.", body).into_response())
}

#[derive(Deserialize)]
struct SocialLoginPayload {
    login_type: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
    password: Option<String>,
    user_type: Option<String>,
    device_name: Option<String>,
    platform: Option<String>,
}

async fn social_login(
    State(state): State<AppState>,
    Json(payload): Json<SocialLoginPayload>,
) -> Result<Response, ApiError> {
    let login_type = payload.login_type.as_deref().unwrap_or("").trim();
    if login_type.is_empty() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The login_type field is required.",
            None,
        ));
    }

    let existing: Option<UserRecord> = if login_type == "otp" {
        let mobile = payload.mobile.as_deref().unwrap_or("").trim();
        sqlx::query_as(
            "SELECT id, username, first_name, last_name, email, mobile, login_type, file_url, \
                    gender, date_of_birth, email_verified_at, password, is_banned, is_subscribe, \
                    status, last_notification_seen, address, user_type, country_code, pin, pin_hash, \
                    otp, is_parental_lock_enable, created_at, updated_at, deleted_at \
             FROM users WHERE mobile = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(mobile)
        .fetch_optional(&state.pool)
        .await?
    } else {
        let email = payload.email.as_deref().unwrap_or("").trim();
        sqlx::query_as(
            "SELECT id, username, first_name, last_name, email, mobile, login_type, file_url, \
                    gender, date_of_birth, email_verified_at, password, is_banned, is_subscribe, \
                    status, last_notification_seen, address, user_type, country_code, pin, pin_hash, \
                    otp, is_parental_lock_enable, created_at, updated_at, deleted_at \
             FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(email)
        .fetch_optional(&state.pool)
        .await?
    };

    let (user, message) = if let Some(user_data) = existing {
        let subscription = if user_data.is_subscribe == 1 {
            fetch_active_subscription(&state.pool, user_data.id).await?
        } else {
            None
        };
        if let Some(limit_response) =
            check_device_limit_for_login(&state.pool, &user_data, subscription.as_ref()).await?
        {
            return Ok(limit_response);
        }
        if user_data.login_type.as_deref().unwrap_or("").is_empty() && login_type == "google" {
            return Ok(api_error_json(
                StatusCode::BAD_REQUEST,
                "The email has already been taken.",
                None,
            ));
        }
        (user_data, "Login successful.".to_owned())
    } else {
        let (key_col, key_val) = if login_type == "google" || login_type == "apple" {
            ("email", payload.email.as_deref().unwrap_or("").trim())
        } else {
            ("mobile", payload.mobile.as_deref().unwrap_or("").trim())
        };

        let trashed_count: i64 = if key_col == "email" {
            sqlx::query_scalar(
                "SELECT COUNT(*) FROM users WHERE email = ? AND login_type IS NOT NULL AND deleted_at IS NOT NULL",
            )
            .bind(key_val)
            .fetch_one(&state.pool)
            .await?
        } else {
            sqlx::query_scalar(
                "SELECT COUNT(*) FROM users WHERE mobile = ? AND login_type IS NOT NULL AND deleted_at IS NOT NULL",
            )
            .bind(key_val)
            .fetch_one(&state.pool)
            .await?
        };
        if trashed_count > 0 {
            let msg = if login_type == "google" {
                "The email has already been taken."
            } else {
                "The username has already been taken."
            };
            return Ok(api_error_json(StatusCode::BAD_REQUEST, msg, None));
        }

        if login_type == "otp" {
            return Ok((
                StatusCode::BAD_REQUEST,
                Json(json!({
                    "status": false,
                    "message": {
                        "status": true,
                        "is_user_exist": false,
                    }
                })),
            )
                .into_response());
        }

        let email = payload.email.as_deref().unwrap_or("").trim();
        if !is_valid_email(email) {
            return Ok(api_error_json(
                StatusCode::UNPROCESSABLE_ENTITY,
                "The email field must be a valid email address.",
                None,
            ));
        }
        let first_name = payload.first_name.as_deref().unwrap_or("").trim();
        let last_name = payload.last_name.as_deref().unwrap_or("").trim();
        let raw_pw = payload
            .password
            .as_deref()
            .filter(|s| !s.is_empty())
            .unwrap_or(email);
        let password_hash = hash_laravel_bcrypt(raw_pw)?;
        let user_type = payload
            .user_type
            .as_deref()
            .filter(|s| !s.trim().is_empty())
            .unwrap_or("user");

        let mut tx = state.pool.begin().await?;
        let res = sqlx::query(
            "INSERT INTO users \
             (first_name, last_name, email, mobile, password, user_type, login_type, \
              status, is_banned, is_subscribe, is_parental_lock_enable, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0, 0, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(first_name)
        .bind(last_name)
        .bind(email)
        .bind(payload.mobile.as_deref())
        .bind(password_hash)
        .bind(user_type)
        .bind(login_type)
        .execute(&mut *tx)
        .await?;
        let new_user_id = res.last_insert_id();

        if let Some(role_id) = sqlx::query_scalar::<_, u64>(
            "SELECT id FROM roles WHERE name = ? AND guard_name = 'web' LIMIT 1",
        )
        .bind(user_type)
        .fetch_optional(&mut *tx)
        .await?
        {
            sqlx::query(
                "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)",
            )
            .bind(role_id)
            .bind(USER_MORPH)
            .bind(new_user_id)
            .execute(&mut *tx)
            .await?;
        }

        let profile_name: String = if first_name.is_empty() {
            "User".to_owned()
        } else {
            first_name.chars().take(12).collect()
        };
        sqlx::query(
            "INSERT INTO user_multi_profiles \
             (user_id, name, avatar, is_child_profile, created_at, updated_at) \
             VALUES (?, ?, '/storage/avatars/image/icon2.png', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(new_user_id)
        .bind(profile_name)
        .execute(&mut *tx)
        .await?;
        tx.commit().await?;

        let created = fetch_user_by_id(&state.pool, new_user_id)
            .await?
            .ok_or(ApiError::NotFound)?;
        (created, format!("{user_type} saved successfully."))
    };

    let app_name = get_setting(&state.pool, "app_name")
        .await?
        .unwrap_or_else(|| "OTT".to_owned());
    let device_name = payload
        .device_name
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("OTT device");
    let platform = payload
        .platform
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("unknown");

    let mut tx = state.pool.begin().await?;
    let (token_id, api_token) =
        issue_token_in_tx(&mut tx, user.id, &app_name, "[\"*\"]", None).await?;
    let active_profile: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(user.id)
    .fetch_optional(&mut *tx)
    .await?;

    sqlx::query(
        "INSERT INTO devices \
         (user_id, sanctum_token_id, device_id, device_name, platform, active_profile, last_activity, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user.id)
    .bind(token_id)
    .bind(Uuid::new_v4().to_string())
    .bind(device_name)
    .bind(platform)
    .bind(active_profile.map(|p| p.to_string()))
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    let subscription = if user.is_subscribe == 1 {
        fetch_active_subscription(&state.pool, user.id).await?
    } else {
        None
    };

    let body = json!({
        "id": user.id,
        "first_name": user.first_name,
        "last_name": user.last_name,
        "email": user.email,
        "mobile": user.mobile,
        "login_type": user.login_type,
        "gender": user.gender,
        "date_of_birth": user.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
        "email_verified_at": format_dt(user.email_verified_at),
        "is_banned": user.is_banned,
        "is_subscribe": user.is_subscribe,
        "status": user.status,
        "last_notification_seen": format_dt(user.last_notification_seen),
        "created_at": format_dt(user.created_at),
        "updated_at": format_dt(user.updated_at),
        "deleted_at": format_dt(user.deleted_at),
        "api_token": api_token,
        "short_drama_session_token": Value::Null,
        "full_name": user.full_name(),
        "is_user_exist": true,
        "profile_image": storage_url(user.file_url.as_deref(), "image", "users"),
        "media": [],
        "plan_details": subscription.as_ref().map(serialize_plan_details),
    });

    Ok(ok_response(&message, body).into_response())
}

#[derive(Deserialize)]
struct ForgotPasswordPayload {
    email: Option<String>,
}

async fn forgot_password(
    State(state): State<AppState>,
    Json(payload): Json<ForgotPasswordPayload>,
) -> Result<Response, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim();
    if !is_valid_email(email) {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email field must be a valid email address.",
            None,
        ));
    }

    let user: Option<(u64, Option<String>)> = sqlx::query_as(
        "SELECT id, login_type FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(email)
    .fetch_optional(&state.pool)
    .await?;

    let Some((_, login_type)) = user else {
        return Ok(api_error_json(
            StatusCode::NOT_FOUND,
            "This email is not registered. Please check your email address.",
            None,
        ));
    };

    if matches!(login_type.as_deref(), Some("otp") | Some("google")) {
        return Ok(api_error_json(
            StatusCode::NOT_FOUND,
            "User does not have permission to change password.",
            None,
        ));
    }

    let plain_token: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(64)
        .map(char::from)
        .collect();
    let token_hash = hash_laravel_bcrypt(&plain_token)?;

    sqlx::query(
        "INSERT INTO password_reset_tokens (email, token, created_at) \
         VALUES (?, ?, UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE token = VALUES(token), created_at = UTC_TIMESTAMP()",
    )
    .bind(email)
    .bind(token_hash)
    .execute(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "We have emailed your password reset link.",
        })),
    )
        .into_response())
}

async fn csrf_token() -> Json<Value> {
    Json(json!({
        "csrf_token": Value::Null,
        "message": "CSRF token not available for this request type",
    }))
}

#[derive(Deserialize)]
struct CheckMobilePayload {
    mobile: Option<String>,
}

async fn check_mobile_exists(
    State(state): State<AppState>,
    Json(payload): Json<CheckMobilePayload>,
) -> Result<Json<Value>, ApiError> {
    let mobile = payload.mobile.as_deref().unwrap_or("").trim();
    if mobile.is_empty() {
        return Ok(Json(json!({
            "status": false,
            "message": "Mobile number is required.",
        })));
    }

    let count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM users WHERE mobile = ? AND deleted_at IS NULL")
            .bind(mobile)
            .fetch_one(&state.pool)
            .await?;

    if count > 0 {
        Ok(Json(json!({
            "status": true,
            "message": "Mobile is registered.",
        })))
    } else {
        Ok(Json(json!({
            "status": false,
            "message": "Mobile is not registered.",
        })))
    }
}

async fn logout(State(state): State<AppState>, headers: HeaderMap) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;

    let mut tx = state.pool.begin().await?;
    sqlx::query("DELETE FROM tv_login_sessions WHERE user_id = ?")
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;
    sqlx::query(
        "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND device_token_id = ? AND ended_at IS NULL",
    )
    .bind(auth.id)
    .bind(auth.token_id)
    .execute(&mut *tx)
    .await?;
    sqlx::query("DELETE FROM devices WHERE user_id = ? AND sanctum_token_id = ?")
        .bind(auth.id)
        .bind(auth.token_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
        .bind(auth.token_id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "User logout successfully.",
        })),
    )
        .into_response())
}

async fn current_user(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let user = fetch_user_by_id(&state.pool, auth.id)
        .await?
        .ok_or(ApiError::Unauthorized)?;

    Ok(Json(json!({
        "id": user.id,
        "username": user.username,
        "first_name": user.first_name,
        "last_name": user.last_name,
        "email": user.email,
        "mobile": user.mobile,
        "login_type": user.login_type,
        "file_url": user.file_url,
        "gender": user.gender,
        "date_of_birth": user.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
        "email_verified_at": format_dt(user.email_verified_at),
        "is_banned": user.is_banned,
        "is_subscribe": user.is_subscribe,
        "status": user.status,
        "last_notification_seen": format_dt(user.last_notification_seen),
        "address": user.address,
        "user_type": user.user_type,
        "country_code": user.country_code,
        "is_parental_lock_enable": user.is_parental_lock_enable.unwrap_or(0),
        "created_at": format_dt(user.created_at),
        "updated_at": format_dt(user.updated_at),
        "deleted_at": format_dt(user.deleted_at),
    })))
}

async fn user_detail(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let user = fetch_user_by_id(&state.pool, auth.id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    let profile: Option<UserProfileLinks> = sqlx::query_as(
        "SELECT about_self, expert, facebook_link, instagram_link, twitter_link, dribbble_link \
         FROM user_profiles WHERE user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(auth.id)
    .fetch_optional(&state.pool)
    .await?;

    Ok(ok_response(
        "User details retrieved successfully.",
        json!({
            "id": user.id,
            "username": user.username,
            "first_name": user.first_name,
            "last_name": user.last_name,
            "email": user.email,
            "mobile": user.mobile,
            "login_type": user.login_type,
            "file_url": user.file_url,
            "gender": user.gender,
            "date_of_birth": user.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
            "is_banned": user.is_banned,
            "is_subscribe": user.is_subscribe,
            "status": user.status,
            "address": user.address,
            "user_type": user.user_type,
            "country_code": user.country_code,
            "is_parental_lock_enable": user.is_parental_lock_enable.unwrap_or(0),
            "about_self": profile.as_ref().and_then(|p| p.about_self.clone()),
            "expert": profile.as_ref().and_then(|p| p.expert.clone()),
            "facebook_link": profile.as_ref().and_then(|p| p.facebook_link.clone()),
            "instagram_link": profile.as_ref().and_then(|p| p.instagram_link.clone()),
            "twitter_link": profile.as_ref().and_then(|p| p.twitter_link.clone()),
            "dribbble_link": profile.as_ref().and_then(|p| p.dribbble_link.clone()),
        }),
    )
    .into_response())
}

#[derive(Deserialize)]
struct UpdateProfilePayload {
    email: Option<String>,
    mobile: Option<String>,
    date_of_birth: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
    gender: Option<String>,
    address: Option<String>,
    country_code: Option<String>,
    username: Option<String>,
}

async fn update_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<UpdateProfilePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let email = payload.email.as_deref().unwrap_or("").trim();
    let mobile = payload.mobile.as_deref().unwrap_or("").trim();
    let dob_raw = payload.date_of_birth.as_deref().unwrap_or("").trim();

    if !is_valid_email(email) {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email field must be a valid email address.",
            None,
        ));
    }
    if mobile.is_empty() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The mobile field is required.",
            None,
        ));
    }
    let Some(dob) = NaiveDate::parse_from_str(dob_raw, "%Y-%m-%d").ok() else {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The date_of_birth field must be a valid date (YYYY-MM-DD).",
            None,
        ));
    };
    if dob > Utc::now().date_naive() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The date_of_birth must be a date before or equal to today.",
            None,
        ));
    }

    let mut tx = state.pool.begin().await?;
    let email_taken: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE email = ? AND id != ? AND deleted_at IS NULL",
    )
    .bind(email)
    .bind(auth.id)
    .fetch_one(&mut *tx)
    .await?;
    if email_taken > 0 {
        tx.rollback().await?;
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email has already been taken.",
            None,
        ));
    }

    let mobile_taken: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE mobile = ? AND id != ? AND deleted_at IS NULL",
    )
    .bind(mobile)
    .bind(auth.id)
    .fetch_one(&mut *tx)
    .await?;
    if mobile_taken > 0 {
        tx.rollback().await?;
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The mobile has already been taken.",
            None,
        ));
    }

    sqlx::query(
        "UPDATE users SET \
            email = ?, mobile = ?, date_of_birth = ?, \
            first_name = COALESCE(?, first_name), \
            last_name = COALESCE(?, last_name), \
            gender = COALESCE(?, gender), \
            address = COALESCE(?, address), \
            country_code = COALESCE(?, country_code), \
            username = COALESCE(?, username), \
            updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(email)
    .bind(mobile)
    .bind(dob)
    .bind(payload.first_name.as_deref())
    .bind(payload.last_name.as_deref())
    .bind(payload.gender.as_deref())
    .bind(payload.address.as_deref())
    .bind(payload.country_code.as_deref())
    .bind(payload.username.as_deref())
    .bind(auth.id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    let updated = fetch_user_by_id(&state.pool, auth.id)
        .await?
        .ok_or(ApiError::NotFound)?;
    let roles: Vec<String> = sqlx::query_scalar(
        "SELECT r.name FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ?",
    )
    .bind(auth.id)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?;

    Ok(ok_response(
        "Profile updated successfully.",
        json!({
            "id": updated.id,
            "username": updated.username,
            "first_name": updated.first_name,
            "last_name": updated.last_name,
            "email": updated.email,
            "mobile": updated.mobile,
            "login_type": updated.login_type,
            "file_url": storage_url(updated.file_url.as_deref(), "image", "users"),
            "gender": updated.gender,
            "date_of_birth": updated.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
            "is_banned": updated.is_banned,
            "is_subscribe": updated.is_subscribe,
            "status": updated.status,
            "address": updated.address,
            "user_type": updated.user_type,
            "country_code": updated.country_code,
            "user_role": roles,
            "created_at": format_dt(updated.created_at),
            "updated_at": format_dt(updated.updated_at),
        }),
    )
    .into_response())
}

#[derive(Deserialize)]
struct ChangePasswordPayload {
    old_password: Option<String>,
    new_password: Option<String>,
    device_name: Option<String>,
    platform: Option<String>,
}

async fn change_password(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<ChangePasswordPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let old_pw = payload.old_password.as_deref().unwrap_or("");
    let new_pw = payload.new_password.as_deref().unwrap_or("");

    if old_pw.is_empty() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The old_password field is required.",
            None,
        ));
    }
    if new_pw.len() < 8 {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The new_password field must be at least 8 characters.",
            None,
        ));
    }
    if new_pw == old_pw {
        return Ok(api_error_json(
            StatusCode::BAD_REQUEST,
            "New password cannot be the same as old password.",
            None,
        ));
    }

    let user = fetch_user_by_id(&state.pool, auth.id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    if !verify_laravel_bcrypt(old_pw, &user.password) {
        return Ok(api_error_json(
            StatusCode::OK,
            "Old password does not match.",
            None,
        ));
    }

    let new_hash = hash_laravel_bcrypt(new_pw)?;
    let app_name = get_setting(&state.pool, "app_name")
        .await?
        .unwrap_or_else(|| "OTT".to_owned());
    let device_name = payload
        .device_name
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("OTT device");
    let platform = payload
        .platform
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or("unknown");

    let mut tx = state.pool.begin().await?;
    sqlx::query(
        "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND device_token_id = ? AND ended_at IS NULL",
    )
    .bind(auth.id)
    .bind(auth.token_id)
    .execute(&mut *tx)
    .await?;
    sqlx::query("DELETE FROM devices WHERE user_id = ? AND sanctum_token_id = ?")
        .bind(auth.id)
        .bind(auth.token_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
        .bind(auth.token_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("UPDATE users SET password = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(new_hash)
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;

    let (token_id, api_token) =
        issue_token_in_tx(&mut tx, auth.id, &app_name, "[\"*\"]", None).await?;
    let active_profile: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(auth.id)
    .fetch_optional(&mut *tx)
    .await?;
    sqlx::query(
        "INSERT INTO devices \
         (user_id, sanctum_token_id, device_id, device_name, platform, active_profile, last_activity, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(auth.id)
    .bind(token_id)
    .bind(Uuid::new_v4().to_string())
    .bind(device_name)
    .bind(platform)
    .bind(active_profile.map(|p| p.to_string()))
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(ok_response(
        "Password changed successfully.",
        json!({
            "api_token": api_token,
            "name": user.full_name(),
        }),
    )
    .into_response())
}

pub(crate) async fn delete_account_data(pool: &MySqlPool, user_id: u64) -> Result<(), ApiError> {
    let mut tx = pool.begin().await?;
    sqlx::query("DELETE FROM devices WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM user_multi_profiles WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("UPDATE subscriptions SET status = 'deactivated', updated_at = UTC_TIMESTAMP() WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM continue_watch WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM watchlist WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM entertainment_download WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM user_reminder WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?")
        .bind(user_id)
        .bind(USER_MORPH)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM users WHERE id = ?")
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;
    Ok(())
}

async fn delete_account(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth: AuthUser = authenticate(&state, &headers).await?;
    delete_account_data(&state.pool, auth.id).await?;
    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "Account deleted successfully.",
        })),
    )
        .into_response())
}

pub(crate) fn extract_pin_string(value: &Value) -> Option<String> {
    match value {
        Value::String(s) => {
            let trimmed = s.trim();
            if trimmed.is_empty() {
                None
            } else {
                Some(trimmed.to_owned())
            }
        }
        Value::Number(n) => Some(n.to_string()),
        Value::Array(arr) => {
            let mut out = String::new();
            for item in arr {
                match item {
                    Value::String(s) => out.push_str(s.trim()),
                    Value::Number(n) => out.push_str(&n.to_string()),
                    _ => return None,
                }
            }
            if out.is_empty() {
                None
            } else {
                Some(out)
            }
        }
        _ => None,
    }
}

pub(crate) fn pin_matches(stored: &str, provided: &str) -> bool {
    if stored.is_empty() {
        return false;
    }
    if stored.starts_with("$2y$") || stored.starts_with("$2b$") || stored.starts_with("$2a$") {
        return verify_laravel_bcrypt(provided, stored);
    }
    stored.as_bytes() == provided.as_bytes()
}

#[derive(Deserialize)]
struct PinPayload {
    pin: Option<Value>,
}

async fn change_pin(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<PinPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let Some(pin) = payload.pin.as_ref().and_then(extract_pin_string) else {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The pin field is required.",
            None,
        ));
    };
    if pin.len() != 4 || !pin.chars().all(|c| c.is_ascii_digit()) {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The pin must be 4 digits.",
            None,
        ));
    }

    let user = fetch_user_by_id(&state.pool, auth.id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    let stored_pin = user
        .pin_hash
        .as_deref()
        .filter(|s| !s.is_empty())
        .or_else(|| user.pin.as_deref().filter(|s| !s.is_empty()))
        .unwrap_or("");
    if !stored_pin.is_empty() && pin_matches(stored_pin, &pin) {
        return Ok(api_error_json(
            StatusCode::BAD_REQUEST,
            "New PIN must be different.",
            None,
        ));
    }

    let is_new_pin = user.pin_hash.as_deref().unwrap_or("").is_empty()
        && user.pin.as_deref().unwrap_or("").is_empty();
    let msg = if !user.otp.as_deref().unwrap_or("").is_empty() {
        "PIN changed successfully."
    } else {
        "PIN set successfully."
    };
    let pin_hashed = hash_laravel_bcrypt(&pin)?;
    let new_lock_state = if is_new_pin {
        1
    } else {
        user.is_parental_lock_enable.unwrap_or(0)
    };

    sqlx::query(
        "UPDATE users SET pin_hash = ?, pin = NULL, is_parental_lock_enable = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(pin_hashed)
    .bind(new_lock_state)
    .bind(auth.id)
    .execute(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": msg,
            "is_parental_lock_enable": new_lock_state,
        })),
    )
        .into_response())
}

async fn send_otp(State(state): State<AppState>, headers: HeaderMap) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let otp = rand::thread_rng().gen_range(1000..=9999).to_string();

    sqlx::query("UPDATE users SET otp = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(&otp)
        .bind(auth.id)
        .execute(&state.pool)
        .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "OTP sent successfully",
        })),
    )
        .into_response())
}

#[derive(Deserialize)]
struct VerifyOtpPayload {
    otp: Option<String>,
}

async fn verify_otp(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<VerifyOtpPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let otp = payload.otp.as_deref().unwrap_or("").trim();
    if otp.is_empty() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The otp field is required.",
            None,
        ));
    }

    let matched: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM users WHERE id = ? AND otp = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(auth.id)
    .bind(otp)
    .fetch_optional(&state.pool)
    .await?;

    if matched.is_none() {
        return Ok(api_error_json(StatusCode::OK, "Invalid OTP.", None));
    }

    sqlx::query("UPDATE users SET otp = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(auth.id)
        .execute(&state.pool)
        .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "OTP verified successfully.",
        })),
    )
        .into_response())
}

async fn verify_pin(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<PinPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let Some(pin) = payload.pin.as_ref().and_then(extract_pin_string) else {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The pin field is required.",
            None,
        ));
    };

    let user = fetch_user_by_id(&state.pool, auth.id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    let stored = user
        .pin_hash
        .as_deref()
        .filter(|s| !s.is_empty())
        .or_else(|| user.pin.as_deref().filter(|s| !s.is_empty()))
        .unwrap_or("");

    if !pin_matches(stored, &pin) {
        return Ok(api_error_json(StatusCode::BAD_REQUEST, "Invalid Pin", None));
    }

    if user.pin_hash.as_deref().unwrap_or("").is_empty() {
        let hashed = hash_laravel_bcrypt(&pin)?;
        sqlx::query(
            "UPDATE users SET pin_hash = ?, pin = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(hashed)
        .bind(auth.id)
        .execute(&state.pool)
        .await?;
    }

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "Pin verified successfully",
        })),
    )
        .into_response())
}

#[derive(Deserialize)]
struct ParentalLockPayload {
    is_parental_lock_enable: Option<Value>,
}

async fn update_parental_lock(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<ParentalLockPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let enabled = match payload.is_parental_lock_enable {
        Some(Value::Bool(b)) => i8::from(b),
        Some(Value::Number(n)) if n.as_i64() == Some(1) => 1,
        Some(Value::Number(n)) if n.as_i64() == Some(0) => 0,
        Some(Value::String(ref s)) if s == "1" || s.eq_ignore_ascii_case("true") => 1,
        Some(Value::String(ref s)) if s == "0" || s.eq_ignore_ascii_case("false") => 0,
        _ => {
            return Ok(api_error_json(
                StatusCode::UNPROCESSABLE_ENTITY,
                "The is_parental_lock_enable field must be 0 or 1.",
                None,
            ))
        }
    };

    sqlx::query(
        "UPDATE users SET is_parental_lock_enable = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(enabled)
    .bind(auth.id)
    .execute(&state.pool)
    .await?;

    let msg = if enabled == 1 {
        "Parental lock activated successfully."
    } else {
        "Parental lock deactivated successfully."
    };

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": msg,
        })),
    )
        .into_response())
}
