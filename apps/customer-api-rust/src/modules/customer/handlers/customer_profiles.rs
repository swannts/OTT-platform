use laravel::http::{StatusCode, UploadedFile};
use laravel::prelude::*;
use laravel::validation::ValidRequest;
use serde_json::{Value, json};

use crate::modules::authentication::resolve_customer_viewer;
use crate::modules::customer::profile_policy::{
    ProfileItem, default_avatar_url, is_allowed_avatar_url, make_profile_item, parse_child_flag, parse_pin,
    parse_profile_id, uploaded_avatar_url,
};
use crate::modules::customer::profile_repository::ProfileRepository;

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

/// Return only profiles belonging to the authenticated customer. The mobile
/// client's user_id query parameter is intentionally ignored.
pub async fn index(Query(filters): Query<ProfileListFilters>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let repository = ProfileRepository;
    let is_parental_lock_enabled = repository.is_parental_lock_enabled(viewer.user_id).await?;
    let per_page = u64::from(filters.per_page.clamp(1, 50));
    let page = u64::from(filters.page.max(1));
    let profiles = repository.list_paginated(viewer.user_id, per_page, page).await?;

    let data: Vec<ProfileItem> = profiles
        .into_iter()
        .map(|profile| make_profile_item(profile, viewer.active_profile_id, is_parental_lock_enabled))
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

    let repository = ProfileRepository;
    let Some(profile) = repository.find_for_user(viewer.user_id, profile_id).await? else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Profile not found."));
    };
    let is_parental_lock_enabled = repository.is_parental_lock_enabled(viewer.user_id).await?;
    let item = make_profile_item(profile, viewer.active_profile_id, is_parental_lock_enabled);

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

    let default_avatar = default_avatar_url();
    let avatar = supplied_avatar.unwrap_or(&default_avatar);
    let name = form.name.trim();
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let repository = ProfileRepository;

    let (profile_id, is_update) = match repository
        .save_profile(viewer.user_id, form.id, name, avatar, child, &now)
        .await?
    {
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
        let avatar_url = uploaded_avatar_url(&path);
        repository
            .update_avatar(viewer.user_id, profile_id, &avatar_url, &now)
            .await?;
    }

    let parental_lock = repository.is_parental_lock_enabled(viewer.user_id).await?;
    let items: Vec<ProfileItem> = repository
        .list_all(viewer.user_id)
        .await?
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

/// Switch the authenticated device session to the selected customer profile.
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
    let repository = ProfileRepository;

    if let Err(status) = repository
        .select_active_profile(
            viewer.user_id,
            viewer.sanctum_token_id,
            profile_id,
            pin.as_deref(),
            &now,
        )
        .await?
    {
        let message = match status {
            StatusCode::UNAUTHORIZED => "Unauthenticated.",
            StatusCode::NOT_FOUND => "Profile not found.",
            StatusCode::NOT_ACCEPTABLE => "A valid parental PIN is required for this profile.",
            StatusCode::CONFLICT => "Register this device before selecting a profile.",
            _ => "The profile could not be selected.",
        };
        return Ok(error_response(status, message));
    }

    let parental_lock = repository.is_parental_lock_enabled(viewer.user_id).await?;
    let data: Vec<ProfileItem> = repository
        .list_all(viewer.user_id)
        .await?
        .into_iter()
        .map(|profile| make_profile_item(profile, Some(profile_id), parental_lock))
        .collect();

    Ok(Json(json!({ "status": true, "data": data, "message": "Profile selected." })).into_response())
}

/// Soft-delete a profile owned by the authenticated customer while preserving
/// the invariant that every account retains at least one parent profile.
pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let input: DeleteProfileInput = input_body(&request)?;
    let Some(profile_id) = parse_profile_id(input.profile_id.as_ref()) else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A valid profile_id is required.",
        ));
    };

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let deleted = ProfileRepository
        .soft_delete_profile(viewer.user_id, profile_id, &now)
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
