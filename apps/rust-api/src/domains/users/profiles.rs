use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};
use chrono::{NaiveDate, NaiveDateTime};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::{FromRow, MySqlPool};

use crate::{
    domains::auth::customer::{
        delete_account_data, extract_pin_string, pin_matches, plan_entitlement_integer_limit,
    },
    shared::{
        authenticate, hash_laravel_bcrypt, ok_response, pagination_bounds, storage_url, USER_MORPH,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/profile-details", get(profile_details))
        .route("/api/v2/profile-details", get(profile_details_v2))
        .route("/api/v3/profile-details", get(profile_details_v3))
        .route("/api/account-setting", get(account_setting))
        .route("/api/device-logout", get(device_logout))
        .route("/api/logout-all", get(logout_all))
        .route("/api/delete-account", get(delete_account_get))
        .route("/api/device-sessions/revoke", post(revoke_device_session))
        .route(
            "/api/device-sessions/revoke-all",
            post(revoke_all_device_sessions),
        )
        .route("/api/user-profile-list", get(user_profile_list))
        .route("/api/save-userprofile", post(save_user_profile))
        .route("/api/get-userprofile/{id}", get(get_user_profile))
        .route("/api/delete-userprofile", post(delete_user_profile))
        .route("/api/select-userprofile/{id}", post(select_user_profile))
}

#[derive(Debug, Clone, FromRow)]
struct UserRow {
    id: u64,
    first_name: Option<String>,
    last_name: Option<String>,
    email: String,
    mobile: Option<String>,
    gender: Option<String>,
    date_of_birth: Option<NaiveDate>,
    login_type: Option<String>,
    email_verified_at: Option<NaiveDateTime>,
    is_banned: i8,
    is_subscribe: i8,
    status: i8,
    last_notification_seen: Option<NaiveDateTime>,
    file_url: Option<String>,
    user_type: Option<String>,
    is_parental_lock_enable: Option<i8>,
    country_code: Option<String>,
    address: Option<String>,
    pin: Option<String>,
    pin_hash: Option<String>,
}

#[derive(Debug, Clone, FromRow)]
struct SubscriptionRow {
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
}

#[derive(Debug, Clone, FromRow)]
struct DeviceRow {
    id: u64,
    user_id: Option<i64>,
    sanctum_token_id: Option<u64>,
    device_id: Option<String>,
    device_name: Option<String>,
    active_profile: Option<String>,
    platform: Option<String>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
struct MultiProfileRow {
    id: u64,
    user_id: u64,
    name: String,
    avatar: Option<String>,
    is_child_profile: i8,
}

#[derive(Debug, Clone, FromRow)]
struct WatchlistRow {
    id: u64,
    entertainment_id: Option<i64>,
    user_id: Option<i64>,
    profile_id: Option<i64>,
    entertainment_type: Option<String>,
    created_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
struct ContinueWatchRow {
    id: u64,
    entertainment_id: Option<i64>,
    user_id: Option<i64>,
    profile_id: Option<i64>,
    entertainment_type: Option<String>,
    episode_id: Option<i64>,
    watched_time: Option<String>,
    total_watched_time: Option<String>,
    created_at: Option<NaiveDateTime>,
}

fn api_error_json(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({
            "status": false,
            "message": message,
        })),
    )
        .into_response()
}

fn format_dt(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|v| v.format("%Y-%m-%d %H:%M:%S").to_string())
}

fn format_date(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|v| v.format("%Y-%m-%d").to_string())
}

async fn fetch_user_row(pool: &MySqlPool, user_id: u64) -> Result<UserRow, ApiError> {
    sqlx::query_as::<_, UserRow>(
        "SELECT id, first_name, last_name, email, mobile, gender, date_of_birth, login_type, \
                email_verified_at, is_banned, is_subscribe, status, last_notification_seen, \
                file_url, user_type, is_parental_lock_enable, country_code, address, pin, pin_hash \
         FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?
    .ok_or(ApiError::NotFound)
}

async fn fetch_active_subscription(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<SubscriptionRow>, ApiError> {
    let sub = sqlx::query_as::<_, SubscriptionRow>(
        "SELECT id, plan_id, user_id, start_date, end_date, status, amount, discount_percentage, \
                tax_amount, total_amount, name, identifier, `type`, duration, level, plan_type \
         FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(sub)
}

fn serialize_plan_for_v3(sub: &SubscriptionRow) -> Value {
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
        "plan_type": sub.plan_type,
    })
}

async fn resolve_profile_id(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
    requested_profile_id: Option<u64>,
) -> Result<Option<u64>, ApiError> {
    if let Some(pid) = requested_profile_id {
        let owned: Option<u64> = sqlx::query_scalar(
            "SELECT id FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(pid)
        .bind(user_id)
        .fetch_optional(pool)
        .await?;
        if owned.is_some() {
            return Ok(owned);
        }
    }

    let device_active: Option<String> = sqlx::query_scalar(
        "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .bind(token_id)
    .fetch_optional(pool)
    .await?
    .flatten();

    if let Some(pid) = device_active.and_then(|s| s.parse::<u64>().ok()) {
        return Ok(Some(pid));
    }

    let first: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(first)
}

#[derive(Default, Deserialize)]
struct ProfileDetailsQuery {
    profile_id: Option<u64>,
}

async fn profile_details_inner(
    state: &AppState,
    headers: &HeaderMap,
    query: ProfileDetailsQuery,
    include_watching_profiles: bool,
) -> Result<Response, ApiError> {
    let auth = authenticate(state, headers).await?;
    let user = fetch_user_row(&state.pool, auth.id).await?;
    let profile_id =
        resolve_profile_id(&state.pool, auth.id, auth.token_id, query.profile_id).await?;
    let subscription = if user.is_subscribe == 1 {
        fetch_active_subscription(&state.pool, auth.id).await?
    } else {
        None
    };

    let full_name = format!(
        "{} {}",
        user.first_name.as_deref().unwrap_or(""),
        user.last_name.as_deref().unwrap_or("")
    )
    .trim()
    .to_owned();

    if include_watching_profiles {
        let profiles: Vec<MultiProfileRow> = sqlx::query_as(
            "SELECT id, user_id, name, avatar, is_child_profile \
             FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC",
        )
        .bind(auth.id)
        .fetch_all(&state.pool)
        .await?;

        let active_profile_id: Option<u64> = sqlx::query_scalar(
            "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1",
        )
        .bind(auth.id)
        .bind(auth.token_id)
        .fetch_optional(&state.pool)
        .await?
        .flatten()
        .and_then(|s: String| s.parse::<u64>().ok());

        let parental_lock = user.is_parental_lock_enable.unwrap_or(0);
        let serialized_profiles: Vec<Value> = profiles
            .into_iter()
            .map(|p| {
                let is_active = i8::from(active_profile_id == Some(p.id));
                let is_protected = if p.is_child_profile == 1 {
                    0
                } else {
                    parental_lock
                };
                json!({
                    "id": p.id,
                    "user_id": p.user_id,
                    "name": p.name,
                    "avatar": p.avatar,
                    "is_active": is_active,
                    "is_child_profile": p.is_child_profile,
                    "is_protected_profile": is_protected,
                })
            })
            .collect();

        return Ok(ok_response(
            "User details retrieved successfully.",
            json!({
                "id": user.id,
                "first_name": user.first_name,
                "last_name": user.last_name,
                "full_name": full_name,
                "email": user.email,
                "mobile": user.mobile,
                "gender": user.gender,
                "date_of_birth": user.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
                "login_type": user.login_type,
                "email_verified_at": format_dt(user.email_verified_at),
                "user_type": user.user_type.as_deref().unwrap_or("user"),
                "is_subscribe": user.is_subscribe,
                "is_parental_lock_enable": parental_lock,
                "profile_image": storage_url(user.file_url.as_deref(), "image", "users"),
                "country_code": user.country_code,
                "address": user.address,
                "plan_details": subscription.as_ref().map(serialize_plan_for_v3),
                "watching_profiles": serialized_profiles,
            }),
        )
        .into_response());
    }

    let watchlists: Vec<WatchlistRow> = if let Some(pid) = profile_id {
        sqlx::query_as(
            "SELECT id, entertainment_id, user_id, profile_id, entertainment_type, created_at \
             FROM watchlist WHERE user_id = ? AND profile_id = ? AND deleted_at IS NULL ORDER BY id DESC",
        )
        .bind(auth.id)
        .bind(pid)
        .fetch_all(&state.pool)
        .await?
    } else {
        Vec::new()
    };

    let continue_watch: Vec<ContinueWatchRow> = if let Some(pid) = profile_id {
        sqlx::query_as(
            "SELECT id, entertainment_id, user_id, profile_id, entertainment_type, episode_id, \
                    watched_time, total_watched_time, created_at \
             FROM continue_watch WHERE user_id = ? AND profile_id = ? AND deleted_at IS NULL ORDER BY created_at DESC",
        )
        .bind(auth.id)
        .bind(pid)
        .fetch_all(&state.pool)
        .await?
    } else {
        Vec::new()
    };

    let watchlist_json: Vec<Value> = watchlists
        .into_iter()
        .map(|w| {
            json!({
                "id": w.id,
                "entertainment_id": w.entertainment_id,
                "user_id": w.user_id,
                "profile_id": w.profile_id,
                "entertainment_type": w.entertainment_type,
                "created_at": format_dt(w.created_at),
            })
        })
        .collect();

    let continue_json: Vec<Value> = continue_watch
        .into_iter()
        .map(|c| {
            json!({
                "id": c.id,
                "entertainment_id": c.entertainment_id,
                "user_id": c.user_id,
                "profile_id": c.profile_id,
                "entertainment_type": c.entertainment_type,
                "episode_id": c.episode_id,
                "watched_time": c.watched_time,
                "total_watched_time": c.total_watched_time,
                "created_at": format_dt(c.created_at),
            })
        })
        .collect();

    Ok(ok_response(
        "User details retrieved successfully.",
        json!({
            "id": user.id,
            "first_name": user.first_name,
            "last_name": user.last_name,
            "full_name": full_name,
            "email": user.email,
            "mobile": user.mobile,
            "gender": user.gender,
            "date_of_birth": user.date_of_birth.map(|d| d.format("%Y-%m-%d").to_string()),
            "login_type": user.login_type,
            "email_verified_at": format_dt(user.email_verified_at),
            "is_banned": user.is_banned,
            "is_subscribe": user.is_subscribe,
            "status": user.status,
            "last_notification_seen": format_dt(user.last_notification_seen),
            "is_user_exist": true,
            "profile_image": storage_url(user.file_url.as_deref(), "image", "users"),
            "media": [],
            "plan_details": subscription.as_ref().map(serialize_plan_for_v3),
            "watchlists": watchlist_json,
            "continue_watch": continue_json,
        }),
    )
    .into_response())
}

async fn profile_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileDetailsQuery>,
) -> Result<Response, ApiError> {
    profile_details_inner(&state, &headers, query, false).await
}

async fn profile_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileDetailsQuery>,
) -> Result<Response, ApiError> {
    profile_details_inner(&state, &headers, query, false).await
}

async fn profile_details_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileDetailsQuery>,
) -> Result<Response, ApiError> {
    profile_details_inner(&state, &headers, query, true).await
}

fn serialize_device(device: &DeviceRow) -> Value {
    json!({
        "id": device.id,
        "user_id": device.user_id,
        "device_id": device.device_id,
        "device_name": device.device_name,
        "active_profile": device.active_profile,
        "platform": device.platform,
        "created_at": format_dt(device.created_at),
        "updated_at": format_dt(device.updated_at),
    })
}

async fn account_setting(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let user = fetch_user_row(&state.pool, auth.id).await?;
    let devices: Vec<DeviceRow> = sqlx::query_as(
        "SELECT id, user_id, sanctum_token_id, device_id, device_name, active_profile, \
                platform, created_at, updated_at \
         FROM devices WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC",
    )
    .bind(auth.id)
    .fetch_all(&state.pool)
    .await?;

    let mut your_device: Option<Value> = None;
    let mut other_devices: Vec<Value> = Vec::new();
    for device in &devices {
        if device.sanctum_token_id == Some(auth.token_id) && your_device.is_none() {
            your_device = Some(serialize_device(device));
        } else {
            other_devices.push(serialize_device(device));
        }
    }

    let plan_details = if user.is_subscribe == 1 {
        fetch_active_subscription(&state.pool, auth.id)
            .await?
            .map(|s| serialize_plan_for_v3(&s))
    } else {
        None
    };

    Ok(ok_response(
        "Account setting retrieved successfully.",
        json!({
            "is_parental_lock_enable": user.is_parental_lock_enable,
            "plan_details": plan_details,
            "register_mobile_number": user.mobile,
            "your_device": your_device,
            "other_device": if devices.is_empty() { Value::Null } else { json!(other_devices) },
        }),
    )
    .into_response())
}

#[derive(Deserialize)]
struct DeviceLogoutQuery {
    id: Option<u64>,
}

async fn device_logout(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<DeviceLogoutQuery>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let Some(device_row_id) = query.id.filter(|id| *id >= 1) else {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The id field is required.",
        ));
    };

    let device: Option<(u64, Option<u64>)> = sqlx::query_as(
        "SELECT id, sanctum_token_id FROM devices WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(device_row_id)
    .bind(auth.id)
    .fetch_optional(&state.pool)
    .await?;

    let Some((_, token_id)) = device else {
        return Ok(api_error_json(StatusCode::NOT_FOUND, "Device not found."));
    };

    let mut tx = state.pool.begin().await?;
    if let Some(tid) = token_id {
        sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND id = ?")
            .bind(auth.id)
            .bind(tid)
            .execute(&mut *tx)
            .await?;
    }
    sqlx::query("DELETE FROM devices WHERE id = ? AND user_id = ?")
        .bind(device_row_id)
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "Device logged out successfully.",
        })),
    )
        .into_response())
}

async fn logout_all(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let mut tx = state.pool.begin().await?;
    sqlx::query("DELETE FROM devices WHERE user_id = ?")
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?")
        .bind(auth.id)
        .bind(USER_MORPH)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    Ok(ok_response("Device logged out successfully.", json!([])).into_response())
}

async fn delete_account_get(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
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

#[derive(Deserialize)]
struct RevokeDevicePayload {
    device_id: Option<u64>,
}

async fn revoke_device_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<RevokeDevicePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    if !auth.has_ability("device-sessions:manage") {
        return Err(ApiError::Forbidden);
    }
    let Some(device_row_id) = payload.device_id.filter(|id| *id >= 1) else {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The device_id field is required.",
        ));
    };

    let mut tx = state.pool.begin().await?;
    let device: Option<(u64, Option<u64>)> = sqlx::query_as(
        "SELECT id, sanctum_token_id FROM devices WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(device_row_id)
    .bind(auth.id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some((_, token_id)) = device else {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    };

    if token_id == Some(auth.token_id) {
        tx.rollback().await?;
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This temporary device-management session cannot revoke itself.",
        ));
    }

    if let Some(tid) = token_id {
        sqlx::query(
            "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
             WHERE user_id = ? AND device_token_id = ? AND ended_at IS NULL",
        )
        .bind(auth.id)
        .bind(tid)
        .execute(&mut *tx)
        .await?;
        sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND id = ?")
            .bind(auth.id)
            .bind(tid)
            .execute(&mut *tx)
            .await?;
    }

    sqlx::query("DELETE FROM devices WHERE id = ? AND user_id = ?")
        .bind(device_row_id)
        .bind(auth.id)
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
            "message": "Device session revoked.",
        })),
    )
        .into_response())
}

async fn revoke_all_device_sessions(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    if !auth.has_ability("device-sessions:manage") {
        return Err(ApiError::Forbidden);
    }

    let mut tx = state.pool.begin().await?;
    let token_ids: Vec<Option<u64>> = sqlx::query_scalar(
        "SELECT sanctum_token_id FROM devices WHERE user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(auth.id)
    .fetch_all(&mut *tx)
    .await?;

    for tid in token_ids.into_iter().flatten() {
        sqlx::query(
            "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
             WHERE user_id = ? AND device_token_id = ? AND ended_at IS NULL",
        )
        .bind(auth.id)
        .bind(tid)
        .execute(&mut *tx)
        .await?;
    }

    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_type = ? AND tokenable_id = ?")
        .bind(USER_MORPH)
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM devices WHERE user_id = ?")
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;

    tx.commit().await?;
    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "All device sessions revoked. Sign in again to continue.",
        })),
    )
        .into_response())
}

#[derive(Default, Deserialize)]
struct ProfileListQuery {
    page: Option<u64>,
    per_page: Option<u64>,
}

async fn serialize_user_profiles(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
    parental_lock: i8,
    profiles: Vec<MultiProfileRow>,
) -> Result<Vec<Value>, ApiError> {
    let active_profile_id: Option<u64> = sqlx::query_scalar(
        "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .bind(token_id)
    .fetch_optional(pool)
    .await?
    .flatten()
    .and_then(|s: String| s.parse::<u64>().ok());

    Ok(profiles
        .into_iter()
        .map(|p| {
            let is_active = i8::from(active_profile_id == Some(p.id));
            let is_protected = if p.is_child_profile == 1 {
                0
            } else {
                parental_lock
            };
            json!({
                "id": p.id,
                "user_id": p.user_id,
                "name": p.name,
                "avatar": p.avatar,
                "is_active": is_active,
                "is_child_profile": p.is_child_profile,
                "is_protected_profile": is_protected,
            })
        })
        .collect())
}

async fn user_profile_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileListQuery>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let per_page = query.per_page.unwrap_or(10).clamp(1, 50);
    let (_, _, offset) = pagination_bounds(query.page, Some(per_page), 10);

    let profiles: Vec<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL \
         ORDER BY id ASC LIMIT ? OFFSET ?",
    )
    .bind(auth.id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let parental_lock = auth.is_parental_lock_enable.unwrap_or(0);
    let data =
        serialize_user_profiles(&state.pool, auth.id, auth.token_id, parental_lock, profiles)
            .await?;

    Ok(ok_response("Profile list retrieved successfully.", json!(data)).into_response())
}

#[derive(Deserialize)]
struct SaveUserProfilePayload {
    id: Option<u64>,
    name: Option<String>,
    is_child_profile: Option<Value>,
    avatar: Option<String>,
}

async fn save_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveUserProfilePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let name = payload.name.as_deref().unwrap_or("").trim();
    if name.is_empty() {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The name field is required.",
        ));
    }
    if name.chars().count() > 12 {
        return Ok(api_error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Name cannot exceed 12 characters.",
        ));
    }

    let is_child: i8 = match payload.is_child_profile {
        Some(Value::Bool(true)) => 1,
        Some(Value::Number(ref n)) if n.as_i64() == Some(1) => 1,
        Some(Value::String(ref s)) if s == "1" || s.eq_ignore_ascii_case("true") => 1,
        _ => 0,
    };

    let avatar = payload
        .avatar
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("/storage/avatars/image/icon2.png");

    let mut tx = state.pool.begin().await?;
    let existing: Option<MultiProfileRow> = if let Some(pid) = payload.id {
        sqlx::query_as(
            "SELECT id, user_id, name, avatar, is_child_profile \
             FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE",
        )
        .bind(pid)
        .bind(auth.id)
        .fetch_optional(&mut *tx)
        .await?
    } else {
        None
    };

    let is_update = existing.is_some();
    let target_id = if let Some(ref ex) = existing {
        let total_count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL",
        )
        .bind(auth.id)
        .fetch_one(&mut *tx)
        .await?;
        if total_count <= 1 && is_child == 1 {
            tx.rollback().await?;
            return Ok(api_error_json(
                StatusCode::NOT_ACCEPTABLE,
                "If you only have one parent profile, you cannot convert it to a child profile.",
            ));
        }
        let other_parents: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM user_multi_profiles WHERE user_id = ? AND is_child_profile = 0 AND id != ? AND deleted_at IS NULL",
        )
        .bind(auth.id)
        .bind(ex.id)
        .fetch_one(&mut *tx)
        .await?;
        if other_parents < 1 && is_child == 1 {
            tx.rollback().await?;
            return Ok(api_error_json(
                StatusCode::NOT_ACCEPTABLE,
                "At least one parent profile is required.",
            ));
        }

        sqlx::query(
            "UPDATE user_multi_profiles SET name = ?, avatar = ?, is_child_profile = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?",
        )
        .bind(name)
        .bind(avatar)
        .bind(is_child)
        .bind(ex.id)
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;
        ex.id
    } else {
        let count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL FOR UPDATE",
        )
        .bind(auth.id)
        .fetch_one(&mut *tx)
        .await?;
        let max_profiles = if auth.is_subscribe.unwrap_or(0) == 1 {
            fetch_active_subscription(&state.pool, auth.id)
                .await?
                .and_then(|s| {
                    plan_entitlement_integer_limit(s.plan_type.as_deref(), "profile-limit")
                })
                .unwrap_or(1)
        } else {
            1
        };
        if count >= max_profiles {
            tx.rollback().await?;
            return Ok(api_error_json(
                StatusCode::NOT_ACCEPTABLE,
                "Profile limit reached for your current plan.",
            ));
        }

        let res = sqlx::query(
            "INSERT INTO user_multi_profiles (user_id, name, avatar, is_child_profile, created_at, updated_at) \
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(auth.id)
        .bind(name)
        .bind(avatar)
        .bind(is_child)
        .execute(&mut *tx)
        .await?;
        res.last_insert_id()
    };
    tx.commit().await?;

    let all_profiles: Vec<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC",
    )
    .bind(auth.id)
    .fetch_all(&state.pool)
    .await?;
    let user_profile = all_profiles.iter().find(|p| p.id == target_id).cloned();
    let parental_lock = auth.is_parental_lock_enable.unwrap_or(0);
    let serialized = serialize_user_profiles(
        &state.pool,
        auth.id,
        auth.token_id,
        parental_lock,
        all_profiles,
    )
    .await?;

    let msg = if is_update {
        "Profile updated successfully."
    } else {
        "Profile added successfully."
    };

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": msg,
            "data": serialized,
            "user_profile": user_profile.map(|p| json!({
                "id": p.id,
                "user_id": p.user_id,
                "name": p.name,
                "avatar": p.avatar,
                "is_child_profile": p.is_child_profile,
            })),
        })),
    )
        .into_response())
}

async fn get_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let profile: Option<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .bind(auth.id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(profile) = profile else {
        return Ok(api_error_json(StatusCode::NOT_FOUND, "Profile not found."));
    };

    let parental_lock = auth.is_parental_lock_enable.unwrap_or(0);
    let mut list = serialize_user_profiles(
        &state.pool,
        auth.id,
        auth.token_id,
        parental_lock,
        vec![profile],
    )
    .await?;
    let item = list.pop().unwrap_or(Value::Null);
    Ok(ok_response("Profile retrieved successfully.", item).into_response())
}

#[derive(Deserialize)]
struct DeleteUserProfilePayload {
    profile_id: Option<u64>,
}

async fn delete_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteUserProfilePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let Some(profile_id) = payload.profile_id else {
        return Ok(api_error_json(StatusCode::NOT_FOUND, "Profile not found."));
    };

    let mut tx = state.pool.begin().await?;
    let profile: Option<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(profile_id)
    .bind(auth.id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(profile) = profile else {
        tx.rollback().await?;
        return Ok(api_error_json(StatusCode::NOT_FOUND, "Profile not found."));
    };

    if profile.is_child_profile == 0 {
        let remaining_parents: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM user_multi_profiles WHERE user_id = ? AND is_child_profile = 0 AND id != ? AND deleted_at IS NULL",
        )
        .bind(auth.id)
        .bind(profile.id)
        .fetch_one(&mut *tx)
        .await?;
        if remaining_parents < 1 {
            tx.rollback().await?;
            return Ok(api_error_json(
                StatusCode::NOT_ACCEPTABLE,
                "At least one parent profile is required.",
            ));
        }
    }

    sqlx::query("DELETE FROM user_multi_profiles WHERE id = ? AND user_id = ?")
        .bind(profile.id)
        .bind(auth.id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "Profile deleted successfully.",
        })),
    )
        .into_response())
}

#[derive(Default, Deserialize)]
struct SelectProfilePayload {
    pin: Option<Value>,
}

async fn select_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
    payload: Option<Json<SelectProfilePayload>>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    let target: Option<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .bind(auth.id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(target) = target else {
        return Ok(api_error_json(StatusCode::NOT_FOUND, "Profile not found."));
    };

    let user = fetch_user_row(&state.pool, auth.id).await?;
    if target.is_child_profile == 0 && user.is_parental_lock_enable.unwrap_or(0) == 1 {
        let pin_str = payload
            .as_ref()
            .and_then(|p| p.pin.as_ref())
            .and_then(extract_pin_string);
        let Some(pin_str) = pin_str else {
            return Ok(api_error_json(
                StatusCode::NOT_ACCEPTABLE,
                "Parental lock is enabled. Please enter your PIN.",
            ));
        };
        let stored = user
            .pin_hash
            .as_deref()
            .filter(|s| !s.is_empty())
            .or_else(|| user.pin.as_deref().filter(|s| !s.is_empty()))
            .unwrap_or("");
        if !pin_matches(stored, &pin_str) {
            return Ok(api_error_json(StatusCode::NOT_ACCEPTABLE, "Invalid PIN."));
        }
        if user.pin_hash.as_deref().unwrap_or("").is_empty() {
            let hashed = hash_laravel_bcrypt(&pin_str)?;
            sqlx::query(
                "UPDATE users SET pin_hash = ?, pin = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
            )
            .bind(hashed)
            .bind(auth.id)
            .execute(&state.pool)
            .await?;
        }
    }

    let mut tx = state.pool.begin().await?;
    let device_id: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE",
    )
    .bind(auth.id)
    .bind(auth.token_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(device_id) = device_id else {
        tx.rollback().await?;
        return Ok(api_error_json(
            StatusCode::CONFLICT,
            "Register this device before selecting a profile.",
        ));
    };

    sqlx::query("DELETE FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND id != ?")
        .bind(auth.id)
        .bind(auth.token_id)
        .bind(device_id)
        .execute(&mut *tx)
        .await?;

    sqlx::query("UPDATE devices SET active_profile = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(id.to_string())
        .bind(device_id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    let all_profiles: Vec<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC",
    )
    .bind(auth.id)
    .fetch_all(&state.pool)
    .await?;
    let serialized = serialize_user_profiles(
        &state.pool,
        auth.id,
        auth.token_id,
        user.is_parental_lock_enable.unwrap_or(0),
        all_profiles,
    )
    .await?;

    Ok(ok_response("Profile selected successfully.", json!(serialized)).into_response())
}
