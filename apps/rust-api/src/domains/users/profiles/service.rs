use chrono::NaiveDateTime;
use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::{
    domains::auth::customer::{
        delete_account_data, extract_pin_string, pin_matches, plan_entitlement_integer_limit,
    },
    shared::{hash_laravel_bcrypt, pagination_bounds, storage_url, AuthUser},
    ApiError,
};

use super::{
    models::{
        DeleteUserProfilePayload, DeviceLogoutQuery, DeviceRow, MultiProfileRow,
        ProfileDetailsQuery, ProfileListQuery, RevokeDevicePayload, SaveUserProfilePayload,
        SelectProfilePayload, ServiceReply, SubscriptionRow,
    },
    repository,
};

fn api_error_reply(status: u16, message: &str) -> ServiceReply {
    ServiceReply::Json {
        status,
        body: json!({
            "status": false,
            "message": message,
        }),
    }
}

fn format_dt(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|v| v.format("%Y-%m-%d %H:%M:%S").to_string())
}

fn format_date(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|v| v.format("%Y-%m-%d").to_string())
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
        let owned = repository::find_owned_profile_id(pool, pid, user_id).await?;
        if owned.is_some() {
            return Ok(owned);
        }
    }

    if let Some(pid) = repository::find_device_active_profile_id(pool, user_id, token_id).await? {
        return Ok(Some(pid));
    }

    repository::find_first_profile_id(pool, user_id).await
}

pub async fn profile_details(
    pool: &MySqlPool,
    auth: &AuthUser,
    query: ProfileDetailsQuery,
    include_watching_profiles: bool,
) -> Result<ServiceReply, ApiError> {
    let user = repository::fetch_user_row(pool, auth.id).await?;
    let profile_id = resolve_profile_id(pool, auth.id, auth.token_id, query.profile_id).await?;
    let subscription = if user.is_subscribe == 1 {
        repository::fetch_active_subscription(pool, auth.id).await?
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
        let profiles = repository::fetch_all_user_profiles(pool, auth.id).await?;
        let active_profile_id =
            repository::find_device_active_profile_id(pool, auth.id, auth.token_id).await?;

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

        return Ok(ServiceReply::Ok {
            message: "User details retrieved successfully.",
            data: json!({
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
        });
    }

    let watchlists = if let Some(pid) = profile_id {
        repository::fetch_watchlist_for_profile(pool, auth.id, pid).await?
    } else {
        Vec::new()
    };

    let continue_watch = if let Some(pid) = profile_id {
        repository::fetch_continue_watch_for_profile(pool, auth.id, pid).await?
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

    Ok(ServiceReply::Ok {
        message: "User details retrieved successfully.",
        data: json!({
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
    })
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

pub async fn account_setting(pool: &MySqlPool, auth: &AuthUser) -> Result<ServiceReply, ApiError> {
    let user = repository::fetch_user_row(pool, auth.id).await?;
    let devices = repository::fetch_user_devices(pool, auth.id).await?;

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
        repository::fetch_active_subscription(pool, auth.id)
            .await?
            .map(|s| serialize_plan_for_v3(&s))
    } else {
        None
    };

    Ok(ServiceReply::Ok {
        message: "Account setting retrieved successfully.",
        data: json!({
            "is_parental_lock_enable": user.is_parental_lock_enable,
            "plan_details": plan_details,
            "register_mobile_number": user.mobile,
            "your_device": your_device,
            "other_device": if devices.is_empty() { Value::Null } else { json!(other_devices) },
        }),
    })
}

pub async fn device_logout(
    pool: &MySqlPool,
    user_id: u64,
    query: DeviceLogoutQuery,
) -> Result<ServiceReply, ApiError> {
    let Some(device_row_id) = query.id.filter(|id| *id >= 1) else {
        return Ok(api_error_reply(422, "The id field is required."));
    };

    let Some((_, token_id)) =
        repository::find_device_by_id_and_user(pool, device_row_id, user_id).await?
    else {
        return Ok(api_error_reply(404, "Device not found."));
    };

    let mut tx = pool.begin().await?;
    if let Some(tid) = token_id {
        repository::delete_token_by_user_and_id_in_tx(&mut tx, user_id, tid).await?;
    }
    repository::delete_device_by_id_and_user_in_tx(&mut tx, device_row_id, user_id).await?;
    tx.commit().await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "Device logged out successfully.",
        }),
    })
}

pub async fn logout_all(pool: &MySqlPool, user_id: u64) -> Result<ServiceReply, ApiError> {
    let mut tx = pool.begin().await?;
    repository::delete_all_devices_by_user_in_tx(&mut tx, user_id).await?;
    repository::delete_all_tokens_by_user_in_tx(&mut tx, user_id).await?;
    tx.commit().await?;

    Ok(ServiceReply::Ok {
        message: "Device logged out successfully.",
        data: json!([]),
    })
}

pub async fn delete_account_get(pool: &MySqlPool, user_id: u64) -> Result<ServiceReply, ApiError> {
    delete_account_data(pool, user_id).await?;
    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "Account deleted successfully.",
        }),
    })
}

pub async fn revoke_device_session(
    pool: &MySqlPool,
    auth: &AuthUser,
    payload: RevokeDevicePayload,
) -> Result<ServiceReply, ApiError> {
    if !auth.has_ability("device-sessions:manage") {
        return Err(ApiError::Forbidden);
    }
    let Some(device_row_id) = payload.device_id.filter(|id| *id >= 1) else {
        return Ok(api_error_reply(422, "The device_id field is required."));
    };

    let mut tx = pool.begin().await?;
    let Some((_, token_id)) =
        repository::find_device_by_id_and_user_for_update(&mut tx, device_row_id, auth.id).await?
    else {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    };

    if token_id == Some(auth.token_id) {
        tx.rollback().await?;
        return Ok(api_error_reply(
            422,
            "This temporary device-management session cannot revoke itself.",
        ));
    }

    if let Some(tid) = token_id {
        repository::end_playback_sessions_for_token_in_tx(&mut tx, auth.id, tid).await?;
        repository::delete_token_by_user_and_id_in_tx(&mut tx, auth.id, tid).await?;
    }

    repository::delete_device_by_id_and_user_in_tx(&mut tx, device_row_id, auth.id).await?;
    repository::delete_token_by_id_in_tx(&mut tx, auth.token_id).await?;

    tx.commit().await?;
    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "Device session revoked.",
        }),
    })
}

pub async fn revoke_all_device_sessions(
    pool: &MySqlPool,
    auth: &AuthUser,
) -> Result<ServiceReply, ApiError> {
    if !auth.has_ability("device-sessions:manage") {
        return Err(ApiError::Forbidden);
    }

    let mut tx = pool.begin().await?;
    let token_ids = repository::fetch_device_token_ids_for_update(&mut tx, auth.id).await?;

    for tid in token_ids.into_iter().flatten() {
        repository::end_playback_sessions_for_token_in_tx(&mut tx, auth.id, tid).await?;
    }

    repository::delete_all_tokens_by_user_in_tx(&mut tx, auth.id).await?;
    repository::delete_all_devices_by_user_in_tx(&mut tx, auth.id).await?;

    tx.commit().await?;
    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "All device sessions revoked. Sign in again to continue.",
        }),
    })
}

async fn serialize_user_profiles(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
    parental_lock: i8,
    profiles: Vec<MultiProfileRow>,
) -> Result<Vec<Value>, ApiError> {
    let active_profile_id =
        repository::find_device_active_profile_id(pool, user_id, token_id).await?;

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

pub async fn user_profile_list(
    pool: &MySqlPool,
    auth: &AuthUser,
    query: ProfileListQuery,
) -> Result<ServiceReply, ApiError> {
    let per_page = query.per_page.unwrap_or(10).clamp(1, 50);
    let (_, _, offset) = pagination_bounds(query.page, Some(per_page), 10);

    let profiles = repository::fetch_user_profiles_page(pool, auth.id, per_page, offset).await?;

    let parental_lock = auth.is_parental_lock_enable.unwrap_or(0);
    let data =
        serialize_user_profiles(pool, auth.id, auth.token_id, parental_lock, profiles).await?;

    Ok(ServiceReply::Ok {
        message: "Profile list retrieved successfully.",
        data: json!(data),
    })
}

pub async fn save_user_profile(
    pool: &MySqlPool,
    auth: &AuthUser,
    payload: SaveUserProfilePayload,
) -> Result<ServiceReply, ApiError> {
    let name = payload.name.as_deref().unwrap_or("").trim();
    if name.is_empty() {
        return Ok(api_error_reply(422, "The name field is required."));
    }
    if name.chars().count() > 12 {
        return Ok(api_error_reply(422, "Name cannot exceed 12 characters."));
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

    let mut tx = pool.begin().await?;
    let existing = if let Some(pid) = payload.id {
        repository::fetch_profile_for_update(&mut tx, pid, auth.id).await?
    } else {
        None
    };

    let is_update = existing.is_some();
    let target_id = if let Some(ref ex) = existing {
        let total_count = repository::count_user_profiles_in_tx(&mut tx, auth.id).await?;
        if total_count <= 1 && is_child == 1 {
            tx.rollback().await?;
            return Ok(api_error_reply(
                406,
                "If you only have one parent profile, you cannot convert it to a child profile.",
            ));
        }
        let other_parents =
            repository::count_other_parent_profiles_in_tx(&mut tx, auth.id, ex.id).await?;
        if other_parents < 1 && is_child == 1 {
            tx.rollback().await?;
            return Ok(api_error_reply(
                406,
                "At least one parent profile is required.",
            ));
        }

        repository::update_user_profile_in_tx(&mut tx, ex.id, auth.id, name, avatar, is_child)
            .await?;
        ex.id
    } else {
        let count = repository::count_user_profiles_for_update(&mut tx, auth.id).await?;
        let max_profiles = if auth.is_subscribe.unwrap_or(0) == 1 {
            repository::fetch_active_subscription(pool, auth.id)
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
            return Ok(api_error_reply(
                406,
                "Profile limit reached for your current plan.",
            ));
        }

        repository::insert_user_profile_in_tx(&mut tx, auth.id, name, avatar, is_child).await?
    };
    tx.commit().await?;

    let all_profiles = repository::fetch_all_user_profiles(pool, auth.id).await?;
    let user_profile = all_profiles.iter().find(|p| p.id == target_id).cloned();
    let parental_lock = auth.is_parental_lock_enable.unwrap_or(0);
    let serialized =
        serialize_user_profiles(pool, auth.id, auth.token_id, parental_lock, all_profiles).await?;

    let msg = if is_update {
        "Profile updated successfully."
    } else {
        "Profile added successfully."
    };

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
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
        }),
    })
}

pub async fn get_user_profile(
    pool: &MySqlPool,
    auth: &AuthUser,
    id: u64,
) -> Result<ServiceReply, ApiError> {
    let Some(profile) = repository::fetch_user_profile_by_id(pool, id, auth.id).await? else {
        return Ok(api_error_reply(404, "Profile not found."));
    };

    let parental_lock = auth.is_parental_lock_enable.unwrap_or(0);
    let mut list =
        serialize_user_profiles(pool, auth.id, auth.token_id, parental_lock, vec![profile]).await?;
    let item = list.pop().unwrap_or(Value::Null);

    Ok(ServiceReply::Ok {
        message: "Profile retrieved successfully.",
        data: item,
    })
}

pub async fn delete_user_profile(
    pool: &MySqlPool,
    user_id: u64,
    payload: DeleteUserProfilePayload,
) -> Result<ServiceReply, ApiError> {
    let Some(profile_id) = payload.profile_id else {
        return Ok(api_error_reply(404, "Profile not found."));
    };

    let mut tx = pool.begin().await?;
    let Some(profile) = repository::fetch_profile_for_update(&mut tx, profile_id, user_id).await?
    else {
        tx.rollback().await?;
        return Ok(api_error_reply(404, "Profile not found."));
    };

    if profile.is_child_profile == 0 {
        let remaining_parents =
            repository::count_other_parent_profiles_in_tx(&mut tx, user_id, profile.id).await?;
        if remaining_parents < 1 {
            tx.rollback().await?;
            return Ok(api_error_reply(
                406,
                "At least one parent profile is required.",
            ));
        }
    }

    repository::delete_user_profile_in_tx(&mut tx, profile.id, user_id).await?;
    tx.commit().await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "Profile deleted successfully.",
        }),
    })
}

pub async fn select_user_profile(
    pool: &MySqlPool,
    auth: &AuthUser,
    id: u64,
    payload: Option<SelectProfilePayload>,
) -> Result<ServiceReply, ApiError> {
    let Some(target) = repository::fetch_user_profile_by_id(pool, id, auth.id).await? else {
        return Ok(api_error_reply(404, "Profile not found."));
    };

    let user = repository::fetch_user_row(pool, auth.id).await?;
    if target.is_child_profile == 0 && user.is_parental_lock_enable.unwrap_or(0) == 1 {
        let pin_str = payload
            .as_ref()
            .and_then(|p| p.pin.as_ref())
            .and_then(extract_pin_string);
        let Some(pin_str) = pin_str else {
            return Ok(api_error_reply(
                406,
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
            return Ok(api_error_reply(406, "Invalid PIN."));
        }
        if user.pin_hash.as_deref().unwrap_or("").is_empty() {
            let hashed = hash_laravel_bcrypt(&pin_str)?;
            repository::migrate_user_pin_hash(pool, auth.id, &hashed).await?;
        }
    }

    let mut tx = pool.begin().await?;
    let Some(device_id) =
        repository::find_latest_device_id_for_token_for_update(&mut tx, auth.id, auth.token_id)
            .await?
    else {
        tx.rollback().await?;
        return Ok(api_error_reply(
            409,
            "Register this device before selecting a profile.",
        ));
    };

    repository::delete_duplicate_devices_for_token_in_tx(
        &mut tx,
        auth.id,
        auth.token_id,
        device_id,
    )
    .await?;
    repository::update_device_active_profile_in_tx(&mut tx, device_id, &id.to_string()).await?;
    tx.commit().await?;

    let all_profiles = repository::fetch_all_user_profiles(pool, auth.id).await?;
    let serialized = serialize_user_profiles(
        pool,
        auth.id,
        auth.token_id,
        user.is_parental_lock_enable.unwrap_or(0),
        all_profiles,
    )
    .await?;

    Ok(ServiceReply::Ok {
        message: "Profile selected successfully.",
        data: json!(serialized),
    })
}
