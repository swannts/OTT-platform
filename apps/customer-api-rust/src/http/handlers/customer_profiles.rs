use argon2::password_hash::PasswordVerifier;
use argon2::{Algorithm, Argon2, Params as ArgonParams, Version};
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::http::UploadedFile;
use laravel::prelude::*;
use laravel::validation::ValidRequest;
use serde::Serialize;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[laravel::query]
pub struct ProfileListFilters {
    #[default = 10]
    pub per_page: u32,
    #[default = 1]
    pub page: u32,
}

#[laravel::input]
#[derive(Default)]
struct DeleteProfileInput {
    profile_id: Option<Value>,
}

#[laravel::input]
#[validate(anyone)]
pub struct SaveProfileInput {
    id: Option<i64>,
    #[validate(required, max_length(12))]
    name: String,
    is_child_profile: Option<Value>,
    #[validate(max_length(2048))]
    avatar: Option<String>,
    #[validate(image, max_kilobytes(5120))]
    file_url: Option<UploadedFile>,
}

#[laravel::input]
#[validate(anyone)]
pub struct SelectProfileInput {
    pin: Option<Value>,
}

#[derive(db::FromRow)]
struct ProfileRecord {
    id: i64,
    user_id: i64,
    name: String,
    avatar: Option<String>,
    is_child_profile: Option<i64>,
}

#[derive(db::FromRow)]
struct ParentalLockRecord {
    is_parental_lock_enable: Option<i64>,
}

#[derive(Serialize)]
struct ProfileItem {
    id: i64,
    user_id: i64,
    name: String,
    avatar: Option<String>,
    is_active: i64,
    is_child_profile: i64,
    is_protected_profile: i64,
}

/// Return only profiles belonging to the authenticated customer. The mobile
/// client's user_id query parameter is intentionally ignored.
pub async fn index(Query(filters): Query<ProfileListFilters>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let lock: Option<ParentalLockRecord> = db::table("users")
        .select(["is_parental_lock_enable"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let is_parental_lock_enabled = lock.and_then(|record| record.is_parental_lock_enable).unwrap_or(0) != 0;

    let per_page = u64::from(filters.per_page.clamp(1, 50));
    let page = u64::from(filters.page.max(1));
    let profiles: Vec<ProfileRecord> = db::table("user_multi_profiles")
        .select(["id", "user_id", "name", "avatar", "is_child_profile"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .paginate::<ProfileRecord>(per_page)
        .page(page)
        .await?
        .into_items();

    let data: Vec<ProfileItem> = profiles
        .into_iter()
        .map(|profile| {
            let is_child_profile = profile.is_child_profile.unwrap_or(0);
            ProfileItem {
                id: profile.id,
                user_id: profile.user_id,
                name: profile.name,
                avatar: profile_avatar_url(
                    profile.avatar,
                    std::env::var("PUBLIC_ASSET_BASE_URL")
                        .or_else(|_| std::env::var("APP_URL"))
                        .ok()
                        .as_deref(),
                ),
                is_active: i64::from(viewer.active_profile_id == Some(profile.id)),
                is_child_profile,
                is_protected_profile: i64::from(is_child_profile == 0 && is_parental_lock_enabled),
            }
        })
        .collect();

    Ok(Json(json!({
        "status": true,
        "data": data,
        "message": "Profile list loaded",
    }))
    .into_response())
}

/// Return a single profile only when it belongs to the authenticated account.
pub async fn show(Params(profile_id): Params<i64>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if profile_id <= 0 {
        return Ok(error_response(StatusCode::NOT_FOUND, "Profile not found."));
    }
    let profile: Option<ProfileRecord> = db::table("user_multi_profiles")
        .select(["id", "user_id", "name", "avatar", "is_child_profile"])
        .filter(col("id").eq(profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(profile) = profile else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Profile not found."));
    };
    let lock: Option<ParentalLockRecord> = db::table("users")
        .select(["is_parental_lock_enable"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let is_child_profile = profile.is_child_profile.unwrap_or(0);
    let item = ProfileItem {
        id: profile.id,
        user_id: profile.user_id,
        name: profile.name,
        avatar: profile_avatar_url(
            profile.avatar,
            std::env::var("PUBLIC_ASSET_BASE_URL")
                .or_else(|_| std::env::var("APP_URL"))
                .ok()
                .as_deref(),
        ),
        is_active: i64::from(viewer.active_profile_id == Some(profile.id)),
        is_child_profile,
        is_protected_profile: i64::from(
            is_child_profile == 0 && lock.and_then(|record| record.is_parental_lock_enable).unwrap_or(0) != 0,
        ),
    };
    Ok(Json(json!({ "status": true, "data": item, "message": "Profile loaded." })).into_response())
}

/// Create or update one of the authenticated customer's profiles.
pub async fn save(input: ValidRequest<SaveProfileInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let child = match form.is_child_profile.as_ref().map(parse_child_flag).transpose() {
        Ok(value) => value.unwrap_or(false),
        Err(()) => {
            return Ok(error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "is_child_profile must be a boolean value.",
            ));
        }
    };
    let supplied_avatar = form.avatar.as_deref().map(str::trim).filter(|value| !value.is_empty());
    if supplied_avatar.is_some_and(|value| !is_allowed_avatar_url(value)) {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "External avatar URLs are not allowed.",
        ));
    }

    let default_avatar = format!(
        "{}/storage/avatars/image/icon2.png",
        asset_base_url().trim_end_matches('/')
    );
    let mut avatar = supplied_avatar.unwrap_or(&default_avatar).to_owned();
    let name = form.name.trim().to_owned();
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let write_result = db::transaction(async |_| {
        let account: Option<ProfileId> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        if account.is_none() {
            return Ok(Err(StatusCode::UNAUTHORIZED));
        }

        let current: Option<ProfileRecord> = if let Some(profile_id) = form.id {
            db::table("user_multi_profiles")
                .select(["id", "user_id", "name", "avatar", "is_child_profile"])
                .filter(col("id").eq(profile_id))
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .first()
                .await?
        } else {
            None
        };
        let is_update = current.is_some();
        let profile_count = db::table("user_multi_profiles")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .count()
            .await?;

        if is_update && child {
            if profile_count <= 1 {
                return Ok(Err(StatusCode::NOT_ACCEPTABLE));
            }
            let parents = db::table("user_multi_profiles")
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .filter(col("is_child_profile").eq(0))
                .filter(col("id").ne(form.id.unwrap_or_default()))
                .count()
                .await?;
            if parents == 0 {
                return Ok(Err(StatusCode::NOT_ACCEPTABLE));
            }
        }
        if !is_update {
            let user: Option<ProfileLimitRecord> = db::table("users")
                .select(["is_subscribe"])
                .filter(col("id").eq(viewer.user_id))
                .first()
                .await?;
            let max_profiles = if user.and_then(|user| user.is_subscribe).unwrap_or(0) != 0 {
                active_profile_limit(viewer.user_id).await?.unwrap_or(1)
            } else {
                1
            };
            if profile_count >= u64::try_from(max_profiles).unwrap_or(1) {
                return Ok(Err(StatusCode::NOT_ACCEPTABLE));
            }
        }

        let profile_id = if let Some(current) = current {
            db::table("user_multi_profiles")
                .filter(col("id").eq(current.id))
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .update(db::values! {
                    name: name.as_str(),
                    avatar: avatar.as_str(),
                    is_child_profile: i64::from(child),
                    updated_at: now.clone(),
                })
                .await?;
            current.id
        } else {
            db::table("user_multi_profiles")
                .insert(db::values! {
                    user_id: viewer.user_id,
                    name: name.as_str(),
                    avatar: avatar.as_str(),
                    is_child_profile: i64::from(child),
                    created_at: now.clone(),
                    updated_at: now.clone(),
                })
                .await?;
            let created: Option<ProfileId> = db::table("user_multi_profiles")
                .select(["id"])
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .order_by(col("id").desc())
                .first()
                .await?;
            let Some(created) = created else {
                return Ok(Err(StatusCode::INTERNAL_SERVER_ERROR));
            };
            created.id
        };

        Ok(Ok((profile_id, is_update)))
    })
    .await?;
    let (profile_id, is_update) = match write_result {
        Ok(result) => result,
        Err(status) => {
            let message = match status {
                StatusCode::UNAUTHORIZED => "Unauthenticated.",
                StatusCode::NOT_ACCEPTABLE => "The profile change violates your account's profile limits.",
                _ => "The profile could not be saved.",
            };
            return Ok(error_response(status, message));
        }
    };

    if let Some(file) = form.file_url {
        let path = file.store("avatars").disk("public").await?;
        avatar.clone_from(&format!("{}/storage/{}", asset_base_url().trim_end_matches('/'), path));
        db::table("user_multi_profiles")
            .filter(col("id").eq(profile_id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! { avatar: avatar.as_str(), updated_at: now })
            .await?;
    }

    let lock: Option<ParentalLockRecord> = db::table("users")
        .select(["is_parental_lock_enable"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let parental_lock = lock.and_then(|record| record.is_parental_lock_enable).unwrap_or(0) != 0;
    let profiles: Vec<ProfileRecord> = db::table("user_multi_profiles")
        .select(["id", "user_id", "name", "avatar", "is_child_profile"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .get()
        .await?;
    let items: Vec<ProfileItem> = profiles
        .into_iter()
        .map(|profile| make_profile_item(profile, viewer.active_profile_id, parental_lock))
        .collect();
    let user_profile = items
        .iter()
        .find(|profile| profile.id == profile_id)
        .map(|profile| json!(profile))
        .unwrap_or(Value::Null);
    let message = if is_update {
        "Profile updated."
    } else {
        "Profile added."
    };
    Ok(
        Json(json!({ "status": true, "data": items, "message": message, "user_profile": user_profile }))
            .into_response(),
    )
}

/// Soft-delete a profile owned by the authenticated customer while preserving
/// the invariant that every account retains at least one parent profile.
pub async fn select(
    Params(profile_id): Params<i64>,
    input: ValidRequest<SelectProfileInput>,
) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let pin = match form.pin.as_ref().map(parse_pin).transpose() {
        Ok(pin) => pin,
        Err(()) => {
            return Ok(error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "PIN must contain up to eight single-digit values.",
            ));
        }
    };
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let selected = db::transaction(async |_| {
        let account: Option<ProfilePinAccount> = db::table("users")
            .select(["is_parental_lock_enable", "pin_hash", "pin"])
            .filter(col("id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(account) = account else {
            return Ok(Err(StatusCode::UNAUTHORIZED));
        };
        let profile: Option<ProfileRecord> = db::table("user_multi_profiles")
            .select(["id", "user_id", "name", "avatar", "is_child_profile"])
            .filter(col("id").eq(profile_id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        let Some(profile) = profile else {
            return Ok(Err(StatusCode::NOT_FOUND));
        };

        if profile.is_child_profile.unwrap_or(0) == 0 && account.is_parental_lock_enable.unwrap_or(0) != 0 {
            let Some(pin_value) = pin.as_deref() else {
                return Ok(Err(StatusCode::NOT_ACCEPTABLE));
            };
            let stored = account.pin_hash.as_deref().or(account.pin.as_deref()).unwrap_or("");
            if !verify_profile_pin(pin_value, stored) {
                return Ok(Err(StatusCode::NOT_ACCEPTABLE));
            }
            if account.pin_hash.is_none() {
                let upgraded_hash = match bcrypt::hash(pin_value, bcrypt::DEFAULT_COST) {
                    Ok(hash) => hash,
                    Err(_) => return Ok(Err(StatusCode::INTERNAL_SERVER_ERROR)),
                };
                db::table("users")
                    .filter(col("id").eq(viewer.user_id))
                    .update(db::values! {
                        pin_hash: upgraded_hash,
                        pin: Option::<String>::None,
                        updated_at: now.clone(),
                    })
                    .await?;
            }
        }

        let device: Option<DeviceTokenRecord> = db::table("devices")
            .select(["id"])
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
            .order_by(col("id").desc())
            .lock_for_update()
            .first()
            .await?;
        let Some(device) = device else {
            return Ok(Err(StatusCode::CONFLICT));
        };
        db::table("devices")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
            .filter(col("id").ne(device.id))
            .delete()
            .await?;
        db::table("devices")
            .filter(col("id").eq(device.id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
            .update(db::values! { active_profile: profile_id.to_string(), updated_at: now.clone() })
            .await?;
        Ok(Ok(profile_id))
    })
    .await?;
    if let Err(status) = selected {
        let message = match status {
            StatusCode::UNAUTHORIZED => "Unauthenticated.",
            StatusCode::NOT_FOUND => "Profile not found.",
            StatusCode::NOT_ACCEPTABLE => "A valid parental PIN is required for this profile.",
            StatusCode::CONFLICT => "Register this device before selecting a profile.",
            _ => "The profile could not be selected.",
        };
        return Ok(error_response(status, message));
    }

    let lock: Option<ParentalLockRecord> = db::table("users")
        .select(["is_parental_lock_enable"])
        .filter(col("id").eq(viewer.user_id))
        .first()
        .await?;
    let parental_lock = lock.and_then(|record| record.is_parental_lock_enable).unwrap_or(0) != 0;
    let profiles: Vec<ProfileRecord> = db::table("user_multi_profiles")
        .select(["id", "user_id", "name", "avatar", "is_child_profile"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .get()
        .await?;
    let data: Vec<ProfileItem> = profiles
        .into_iter()
        .map(|profile| make_profile_item(profile, Some(profile_id), parental_lock))
        .collect();
    Ok(Json(json!({ "status": true, "data": data, "message": "Profile selected." })).into_response())
}

pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty()) {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }
    let input: DeleteProfileInput = input_body(&request)?;
    let Some(profile_id) = input
        .profile_id
        .as_ref()
        .and_then(|value| {
            value
                .as_i64()
                .or_else(|| value.as_str().and_then(|raw| raw.parse::<i64>().ok()))
        })
        .filter(|id| *id > 0)
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A valid profile_id is required.",
        ));
    };

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let deleted = db::transaction(async |_| {
        let _: Option<ProfileId> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let profile: Option<ProfileRecord> = db::table("user_multi_profiles")
            .select(["id", "user_id", "name", "avatar", "is_child_profile"])
            .filter(col("id").eq(profile_id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        let Some(profile) = profile else {
            return Ok(Err(StatusCode::NOT_FOUND));
        };

        if profile.is_child_profile.unwrap_or(0) == 0 {
            let parents: Vec<ProfileId> = db::table("user_multi_profiles")
                .select(["id"])
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .filter(col("is_child_profile").eq(0))
                .filter(col("id").ne(profile_id))
                .get()
                .await?;
            if !parents.into_iter().any(|parent| parent.id > 0) {
                return Ok(Err(StatusCode::NOT_ACCEPTABLE));
            }
        }

        let affected = db::table("user_multi_profiles")
            .filter(col("id").eq(profile_id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! { deleted_at: now.clone(), updated_at: now.clone() })
            .await?;
        Ok(Ok(affected == 1))
    })
    .await?;

    match deleted {
        Err(StatusCode::NOT_FOUND) => Ok(error_response(StatusCode::NOT_FOUND, "Profile not found.")),
        Err(StatusCode::NOT_ACCEPTABLE) => Ok(error_response(
            StatusCode::NOT_ACCEPTABLE,
            "At least one parent profile is required.",
        )),
        Ok(false) => Ok(error_response(StatusCode::CONFLICT, "Profile could not be deleted.")),
        Ok(true) => Ok(Json(json!({ "status": true, "data": null, "message": "Profile deleted." })).into_response()),
        Err(_) => Ok(error_response(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Profile could not be deleted.",
        )),
    }
}

#[derive(db::FromRow)]
struct ProfileId {
    id: i64,
}

#[derive(db::FromRow)]
struct ProfileLimitRecord {
    is_subscribe: Option<i64>,
}

#[derive(db::FromRow)]
struct SubscriptionSnapshot {
    plan_type: Option<String>,
}

#[derive(db::FromRow)]
struct ProfilePinAccount {
    is_parental_lock_enable: Option<i64>,
    pin_hash: Option<String>,
    pin: Option<String>,
}

#[derive(db::FromRow)]
struct DeviceTokenRecord {
    id: i64,
}

fn profile_avatar_url(raw: Option<String>, app_url: Option<&str>) -> Option<String> {
    let raw = raw?.trim().to_owned();
    if raw.is_empty() {
        return None;
    }
    if raw.starts_with("https://") || raw.starts_with("http://") {
        return Some(raw);
    }
    if raw.contains('\\') || raw.split('/').any(|segment| matches!(segment, "." | "..")) {
        return None;
    }

    let file_name = raw.rsplit('/').next()?;
    if file_name.is_empty() {
        return None;
    }

    let app_url = app_url?;
    Some(format!(
        "{}/storage/avatars/{}",
        app_url.trim_end_matches('/'),
        file_name
    ))
}

fn make_profile_item(
    profile: ProfileRecord,
    active_profile_id: Option<i64>,
    parental_lock_enabled: bool,
) -> ProfileItem {
    let is_child_profile = profile.is_child_profile.unwrap_or(0);
    ProfileItem {
        id: profile.id,
        user_id: profile.user_id,
        name: profile.name,
        avatar: profile_avatar_url(
            profile.avatar,
            std::env::var("PUBLIC_ASSET_BASE_URL")
                .or_else(|_| std::env::var("APP_URL"))
                .ok()
                .as_deref(),
        ),
        is_active: i64::from(active_profile_id == Some(profile.id)),
        is_child_profile,
        is_protected_profile: i64::from(is_child_profile == 0 && parental_lock_enabled),
    }
}

fn parse_child_flag(value: &Value) -> Result<bool, ()> {
    match value {
        Value::Bool(value) => Ok(*value),
        Value::Number(value) if value.as_i64() == Some(0) => Ok(false),
        Value::Number(value) if value.as_i64() == Some(1) => Ok(true),
        Value::String(value) if matches!(value.trim(), "0" | "false") => Ok(false),
        Value::String(value) if matches!(value.trim(), "1" | "true") => Ok(true),
        _ => Err(()),
    }
}

fn asset_base_url() -> String {
    std::env::var("PUBLIC_ASSET_BASE_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_default()
}

fn is_allowed_avatar_url(value: &str) -> bool {
    let Ok(url) = reqwest::Url::parse(value) else {
        return !value.starts_with("//") && !value.contains('\\');
    };
    if !matches!(url.scheme(), "http" | "https") {
        return false;
    }
    let Ok(app_url) = reqwest::Url::parse(&asset_base_url()) else {
        return false;
    };
    url.host_str() == app_url.host_str()
}

fn parse_pin(value: &Value) -> Result<String, ()> {
    let Value::Array(digits) = value else {
        return Err(());
    };
    if digits.len() > 8 {
        return Err(());
    }
    digits
        .iter()
        .map(|digit| match digit {
            Value::Number(number) if (0..=9).contains(&number.as_i64().unwrap_or(-1)) => Ok(number.to_string()),
            Value::String(value) if value.len() == 1 && value.as_bytes()[0].is_ascii_digit() => Ok(value.clone()),
            _ => Err(()),
        })
        .collect::<Result<String, ()>>()
}

fn verify_profile_pin(pin: &str, stored: &str) -> bool {
    if pin.is_empty() {
        return false;
    }
    if let Some(hash) = stored.strip_prefix("$2y$") {
        let normalized_hash = format!("$2b${hash}");
        return bcrypt::verify(pin, &normalized_hash).unwrap_or(false);
    }
    if stored.starts_with("$2a$") || stored.starts_with("$2b$") || stored.starts_with("$2x$") {
        return bcrypt::verify(pin, stored).unwrap_or(false);
    }
    if stored.starts_with("$argon2") {
        let Ok(parsed) = argon2::password_hash::PasswordHash::new(stored) else {
            return false;
        };
        let algorithm = match parsed.algorithm.as_str() {
            "argon2i" => Algorithm::Argon2i,
            "argon2id" => Algorithm::Argon2id,
            _ => return false,
        };
        let Ok(params) = ArgonParams::try_from(&parsed) else {
            return false;
        };
        return Argon2::new(algorithm, Version::V0x13, params)
            .verify_password(pin.as_bytes(), &parsed)
            .is_ok();
    }
    constant_time_equal(pin.as_bytes(), stored.as_bytes())
}

fn constant_time_equal(left: &[u8], right: &[u8]) -> bool {
    if left.len() != right.len() {
        return false;
    }
    left.iter()
        .zip(right)
        .fold(0_u8, |difference, (left, right)| difference | (left ^ right))
        == 0
}

async fn active_profile_limit(user_id: i64) -> laravel::Result<Option<i64>> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let subscription: Option<SubscriptionSnapshot> = db::table("subscriptions")
        .select(["plan_type"])
        .filter(col("user_id").eq(user_id))
        .filter(col("status").eq("active"))
        .filter(col("deleted_at").is_null())
        .filter(col("end_date").is_null() | col("end_date").ge(now))
        .order_by(col("id").desc())
        .first()
        .await?;
    Ok(subscription
        .and_then(|subscription| subscription.plan_type)
        .and_then(|snapshot| serde_json::from_str::<Value>(&snapshot).ok())
        .and_then(|snapshot| profile_limit_from_snapshot(&snapshot)))
}

fn profile_limit_from_snapshot(snapshot: &Value) -> Option<i64> {
    match snapshot {
        Value::Array(items) => items.iter().find_map(profile_limit_from_snapshot),
        Value::Object(item) => {
            if item.get("slug").and_then(Value::as_str) == Some("profile-limit") {
                let enabled = item
                    .get("limitation_value")
                    .or_else(|| item.get("enabled"))
                    .is_some_and(json_truthy);
                if !enabled {
                    return None;
                }
                let limit = item.get("limit")?;
                let raw_limit = limit.get("value").unwrap_or(limit);
                return raw_limit
                    .as_i64()
                    .or_else(|| raw_limit.as_str()?.parse::<i64>().ok())
                    .filter(|value| *value >= 1);
            }
            item.values().find_map(profile_limit_from_snapshot)
        }
        _ => None,
    }
}

fn json_truthy(value: &Value) -> bool {
    match value {
        Value::Bool(value) => *value,
        Value::Number(value) => value.as_i64().is_some_and(|value| value != 0),
        Value::String(value) => !value.is_empty() && value != "0",
        _ => false,
    }
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({"status": false, "message": message, "code": status.as_u16()})),
    )
        .into_response()
}

fn input_body<T: laravel::validation::FromInput + Default>(request: &Request) -> laravel::Result<T> {
    if request.content().is_some_and(|body| !body.is_empty()) {
        request.parse()
    } else {
        Ok(T::default())
    }
}

#[cfg(test)]
mod tests {
    use super::{
        ProfileItem, parse_child_flag, parse_pin, profile_avatar_url, profile_limit_from_snapshot, verify_profile_pin,
    };
    use serde_json::json;

    #[test]
    fn profile_response_keeps_the_mobile_integer_flags_and_hides_parent_lock_for_child_profiles() {
        let profile = ProfileItem {
            id: 4,
            user_id: 9,
            name: "Family".to_owned(),
            avatar: None,
            is_active: 1,
            is_child_profile: 1,
            is_protected_profile: 0,
        };
        let value = serde_json::to_value(profile).expect("profile serializes");
        assert_eq!(value["is_active"], 1);
        assert_eq!(value["is_child_profile"], 1);
        assert_eq!(value["is_protected_profile"], 0);
    }

    #[test]
    fn avatar_urls_preserve_absolute_urls_and_map_local_avatar_paths() {
        assert_eq!(
            profile_avatar_url(Some("https://cdn.example/avatar.png".to_owned()), None),
            Some("https://cdn.example/avatar.png".to_owned())
        );
        assert_eq!(
            profile_avatar_url(Some("avatars/avatar.png".to_owned()), Some("https://noor.example")),
            Some("https://noor.example/storage/avatars/avatar.png".to_owned())
        );
        assert_eq!(
            profile_avatar_url(Some("../avatar.png".to_owned()), Some("https://noor.example")),
            None
        );
    }

    #[test]
    fn child_profile_flags_accept_json_and_multipart_boolean_shapes() {
        assert_eq!(parse_child_flag(&json!(true)), Ok(true));
        assert_eq!(parse_child_flag(&json!(0)), Ok(false));
        assert_eq!(parse_child_flag(&json!("1")), Ok(true));
        assert_eq!(parse_child_flag(&json!("invalid")), Err(()));
    }

    #[test]
    fn subscription_profile_limit_reads_enabled_nested_plan_snapshot() {
        let snapshot = json!([
            { "slug": "device-limit", "limitation_value": 1, "limit": { "value": "4" } },
            { "slug": "profile-limit", "limitation_value": 1, "limit": { "value": "5" } },
        ]);
        assert_eq!(profile_limit_from_snapshot(&snapshot), Some(5));
        let disabled = json!({ "slug": "profile-limit", "limitation_value": 0, "limit": { "value": "5" } });
        assert_eq!(profile_limit_from_snapshot(&disabled), None);
    }

    #[test]
    fn profile_pin_accepts_digit_arrays_and_verifies_legacy_and_hashed_values() {
        assert_eq!(parse_pin(&json!([1, "2", 3, "4"])), Ok("1234".to_owned()));
        assert!(parse_pin(&json!("1234")).is_err());
        assert!(parse_pin(&json!(["12"])).is_err());
        assert!(verify_profile_pin("1234", "1234"));
        assert!(!verify_profile_pin("", ""));
        assert!(!verify_profile_pin("1235", "1234"));

        let hash = bcrypt::hash("1234", 4).expect("test PIN hash");
        assert!(verify_profile_pin("1234", &hash));
        assert!(verify_profile_pin("1234", &hash.replacen("$2b$", "$2y$", 1)));
        assert!(!verify_profile_pin("1235", &hash));

        use argon2::password_hash::{PasswordHasher, SaltString};
        use argon2::{Algorithm, Argon2, Params, Version};
        let salt = SaltString::from_b64("MTIzNDU2Nzg5MDEyMzQ1Ng").expect("static salt");
        for algorithm in [Algorithm::Argon2i, Algorithm::Argon2id] {
            let params = Params::new(32, 1, 1, None).expect("test parameters");
            let argon = Argon2::new(algorithm, Version::V0x13, params);
            let hash = argon
                .hash_password("1234".as_bytes(), &salt)
                .expect("test Argon2 PIN hash")
                .to_string();
            assert!(verify_profile_pin("1234", &hash));
            assert!(!verify_profile_pin("1235", &hash));
        }
    }
}
