use argon2::Argon2;
use argon2::password_hash::{PasswordHash, PasswordVerifier};
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use laravel::time::ToSpan;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use uuid::Uuid;

use crate::http::assets::public_asset_url;
use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[laravel::input]
#[derive(Default)]
struct LoginInput {
    email: Option<String>,
    password: Option<String>,
    device_name: Option<String>,
    platform: Option<String>,
    is_ajax: Option<Value>,
}

#[laravel::input]
#[derive(Default)]
struct RegisterInput {
    first_name: Option<String>,
    last_name: Option<String>,
    username: Option<String>,
    name: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
    password: Option<String>,
    country_code: Option<String>,
    address: Option<String>,
    date_of_birth: Option<String>,
    login_type: Option<String>,
    gender: Option<String>,
    is_ajax: Option<Value>,
    device_name: Option<String>,
    platform: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct CheckMobileInput {
    mobile: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct ChangePasswordInput {
    old_password: Option<String>,
    new_password: Option<String>,
    device_name: Option<String>,
    platform: Option<String>,
}

#[derive(db::FromRow)]
struct LoginUser {
    id: i64,
    first_name: Option<String>,
    last_name: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
    login_type: Option<String>,
    gender: Option<String>,
    date_of_birth: Option<String>,
    email_verified_at: Option<String>,
    is_banned: Option<i64>,
    is_subscribe: Option<i64>,
    is_parental_lock_enable: Option<i64>,
    status: Option<i64>,
    last_notification_seen: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
    deleted_at: Option<String>,
    file_url: Option<String>,
    country_code: Option<String>,
    address: Option<String>,
    user_type: Option<String>,
    password_hash: Option<String>,
}

#[derive(db::FromRow)]
struct LoginSubscription {
    id: i64,
    plan_id: Option<i64>,
    user_id: Option<i64>,
    start_date: Option<String>,
    end_date: Option<String>,
    status: Option<String>,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    tax_amount: Option<f64>,
    total_amount: Option<f64>,
    name: Option<String>,
    identifier: Option<String>,
    r#type: Option<String>,
    duration: Option<i64>,
    level: Option<i64>,
    plan_type: Option<String>,
    payment_id: Option<i64>,
    device_id: Option<String>,
    coupon_discount: Option<f64>,
    is_trial: Option<i64>,
    is_manual: Option<i64>,
    cancel_at_period_end: Option<i64>,
    cancelled_at: Option<String>,
    cancellation_reason: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

#[derive(db::FromRow)]
struct DeviceRecord {
    id: i64,
    user_id: Option<i64>,
    device_id: Option<String>,
    device_name: Option<String>,
    active_profile: Option<String>,
    platform: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

#[derive(db::FromRow)]
struct SettingValue {
    val: Option<String>,
}

#[derive(db::FromRow)]
struct ProfileId {
    id: i64,
}

#[derive(db::FromRow)]
struct RoleId {
    id: i64,
}

#[derive(db::FromRow)]
struct UserPasswordSnapshot {
    name: Option<String>,
    password_hash: String,
}

enum RegistrationOutcome {
    EmailTaken,
    MobileTaken,
    Created { user_id: i64, token: String },
}

enum PasswordChangeOutcome {
    AccountMissing,
    OldPasswordMismatch,
    Changed { token: String, name: Option<String> },
}

#[derive(db::FromRow)]
struct MobileRecord {
    id: i64,
}

#[derive(db::FromRow)]
struct TvDeviceRecord {
    id: i64,
    user_id: Option<i64>,
    device_id: Option<String>,
    device_name: Option<String>,
    active_profile: Option<String>,
    platform: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
    deleted_at: Option<String>,
}

pub async fn check_mobile_exists(request: Request) -> laravel::Result<Response> {
    let input: CheckMobileInput = request.parse()?;
    let Some(mobile) = input.mobile.as_deref().map(str::trim).filter(|value| !value.is_empty()) else {
        return Ok(Json(json!({ "status": false, "message": "Mobile number is required" })).into_response());
    };
    let user_id: Option<i64> = db::table("users")
        .select(["id"])
        .filter(col("mobile").eq(mobile))
        .filter(col("deleted_at").is_null())
        .first::<MobileRecord>()
        .await?
        .map(|record| record.id);
    let (status, message) = if user_id.is_some() {
        (true, "Mobile is registered")
    } else {
        (false, "Mobile is not registered")
    };
    Ok(Json(json!({ "status": status, "message": message })).into_response())
}

pub async fn change_password(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: ChangePasswordInput = request.parse()?;
    let Some(old_password) = input.old_password.as_deref().filter(|value| !value.is_empty()) else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The old password field is required.",
        ));
    };
    let Some(new_password) = input
        .new_password
        .as_deref()
        .filter(|value| value.chars().count() >= 8 && value.len() <= 72)
    else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The new password must be at least 8 characters.",
        ));
    };
    if old_password == new_password {
        return Ok(error(
            StatusCode::BAD_REQUEST,
            "The new password must be different from the current password.",
        ));
    }
    if !writes_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer authentication write database is not configured.",
        ));
    }
    let old_password = old_password.to_owned();
    let next_password = new_password.to_owned();
    let password_hash = tokio::task::spawn_blocking(move || bcrypt::hash(next_password, 12))
        .await
        .map_err(|_| laravel::Error::msg("Password hashing task failed"))?
        .map_err(|_| laravel::Error::msg("Password hashing failed"))?;
    let device_name = input
        .device_name
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "OTT device".to_owned());
    let platform = input
        .platform
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "unknown".to_owned());
    let token_name = std::env::var("APP_NAME").unwrap_or_else(|_| "OTT Platform".to_owned());
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let outcome = db::transaction(async |_| {
        let user: Option<UserPasswordSnapshot> = db::table("users")
            .select(["name", "password as password_hash"])
            .filter(col("id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(user) = user else {
            return Ok(PasswordChangeOutcome::AccountMissing);
        };
        if !verify_password(&old_password, &user.password_hash) {
            return Ok(PasswordChangeOutcome::OldPasswordMismatch);
        }
        let profile: Option<ProfileId> = db::table("user_multi_profiles")
            .select(["id"])
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").asc())
            .first()
            .await?;
        db::table("playback_sessions")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .filter(col("ended_at").is_null())
            .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
            .await?;
        db::table("devices")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
            .delete()
            .await?;
        db::table("personal_access_tokens")
            .filter(col("id").eq(viewer.sanctum_token_id))
            .filter(col("tokenable_id").eq(viewer.user_id))
            .filter(col("tokenable_type").eq("App\\Models\\User"))
            .delete()
            .await?;
        db::table("users")
            .filter(col("id").eq(viewer.user_id))
            .update(db::values! { password: password_hash, updated_at: now.clone() })
            .await?;
        let (token_id, plain_token) = create_token(viewer.user_id, &token_name, "[\"*\"]", None, &now).await?;
        let session_id = Uuid::new_v4().to_string();
        db::table("devices")
            .insert(db::values! {
                user_id: viewer.user_id,
                sanctum_token_id: token_id,
                device_id: Uuid::new_v4().to_string(),
                device_name: device_name.clone(),
                platform: platform.clone(),
                active_profile: profile.map(|profile| profile.id.to_string()),
                session_id: session_id,
                last_activity: now.clone(),
                created_at: now.clone(),
                updated_at: now.clone(),
            })
            .await?;
        Ok(PasswordChangeOutcome::Changed {
            token: plain_token,
            name: user.name,
        })
    })
    .await?;
    match outcome {
        PasswordChangeOutcome::AccountMissing => Ok(error(StatusCode::BAD_REQUEST, "Customer account was not found.")),
        PasswordChangeOutcome::OldPasswordMismatch => Ok(Json(json!({
            "status": false,
            "message": "The old password is incorrect.",
        }))
        .into_response()),
        PasswordChangeOutcome::Changed { token, name } => Ok(Json(json!({
            "status": true,
            "data": { "api_token": token, "name": name },
            "message": "Password updated successfully.",
        }))
        .into_response()),
    }
}

pub async fn register(request: Request) -> laravel::Result<Response> {
    let input: RegisterInput = request.parse()?;
    let Some(first_name) = required_text(input.first_name.as_deref(), 191) else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The first name field is required.",
        ));
    };
    let Some(last_name) = required_text(input.last_name.as_deref(), 191) else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The last name field is required.",
        ));
    };
    let Some(email) = input
        .email
        .as_deref()
        .map(str::trim)
        .filter(|email| email.len() <= 191 && valid_email(email))
    else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email field must be a valid email address.",
        ));
    };
    let Some(mut mobile) = required_text(input.mobile.as_deref(), 255).map(str::to_owned) else {
        return Ok(error(StatusCode::UNPROCESSABLE_ENTITY, "The mobile field is required."));
    };
    let Some(password) = input
        .password
        .as_deref()
        .filter(|password| valid_registration_password(password))
    else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The password must be at least 8 characters and contain letters and numbers.",
        ));
    };
    if !writes_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer registration write database is not configured.",
        ));
    }

    if is_ajax(&input.is_ajax)
        && let Some(country_code) = input.country_code.as_deref().filter(|value| !value.trim().is_empty())
    {
        mobile = format!("+{}{}", country_code.trim(), mobile);
    }

    let password = password.to_owned();
    let password_hash = tokio::task::spawn_blocking(move || bcrypt::hash(password, 12))
        .await
        .map_err(|_| laravel::Error::msg("Password hashing task failed"))?
        .map_err(|_| laravel::Error::msg("Password hashing failed"))?;
    let full_name = format!("{first_name} {last_name}");
    let username = input
        .username
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .map(str::to_owned);
    let now_text = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let device_name = input
        .device_name
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "OTT device".to_owned());
    let platform = input
        .platform
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "unknown".to_owned());
    let token_name = std::env::var("APP_NAME").unwrap_or_else(|_| "OTT Platform".to_owned());
    let first_name = first_name.to_owned();
    let last_name = last_name.to_owned();
    let email = email.to_owned();
    let country_code = input.country_code.filter(|value| !value.trim().is_empty());
    let address = input.address.filter(|value| !value.trim().is_empty());
    let date_of_birth = input.date_of_birth.filter(|value| !value.trim().is_empty());
    let login_type = input.login_type.filter(|value| !value.trim().is_empty());
    let gender = input.gender.filter(|value| !value.trim().is_empty());

    let outcome = db::transaction(async |_| {
        if db::table("users")
            .filter(col("email").eq(email.as_str()))
            .count()
            .await?
            > 0
        {
            return Ok(RegistrationOutcome::EmailTaken);
        }
        if db::table("users")
            .filter(col("mobile").eq(mobile.as_str()))
            .count()
            .await?
            > 0
        {
            return Ok(RegistrationOutcome::MobileTaken);
        }
        let role: Option<RoleId> = db::table("roles")
            .select(["id"])
            .filter(col("name").eq("user"))
            .filter(col("guard_name").eq("web"))
            .first()
            .await?;
        let role_id = if let Some(role) = role {
            role.id
        } else {
            db::table("roles")
                .insert_get_id(
                    db::values! {
                        name: "user",
                        title: "user",
                        guard_name: "web",
                        is_fixed: false,
                        created_at: now_text.clone(),
                        updated_at: now_text.clone(),
                    },
                    "id",
                )
                .await?
        };
        let user_id = db::table("users")
            .insert_get_id(
                db::values! {
                    first_name: first_name.clone(),
                    last_name: last_name.clone(),
                    username: username.clone(),
                    name: full_name.clone(),
                    email: email.clone(),
                    mobile: mobile.clone(),
                    address: address.clone(),
                    date_of_birth: date_of_birth.clone(),
                    password: password_hash.clone(),
                    user_type: "user",
                    login_type: login_type.clone(),
                    gender: gender.clone(),
                    country_code: country_code.clone(),
                    created_at: now_text.clone(),
                    updated_at: now_text.clone(),
                },
                "id",
            )
            .await?;
        db::table("model_has_roles")
            .insert(db::values! {
                role_id: role_id,
                model_type: "App\\Models\\User",
                model_id: user_id,
            })
            .await?;

        let assets_base = std::env::var("PUBLIC_ASSET_BASE_URL")
            .or_else(|_| std::env::var("APP_URL"))
            .unwrap_or_default();
        let profile_avatar = format!("{}/storage/avatars/image/icon2.png", assets_base.trim_end_matches('/'));
        let kid_avatar = format!("{}/storage/avatars/image/icon4.png", assets_base.trim_end_matches('/'));
        let profile_id = db::table("user_multi_profiles")
            .insert_get_id(
                db::values! {
                    user_id: user_id,
                    name: first_name.clone(),
                    avatar: profile_avatar,
                    is_child_profile: 0,
                    created_at: now_text.clone(),
                    updated_at: now_text.clone(),
                },
                "id",
            )
            .await?;
        db::table("user_multi_profiles")
            .insert(db::values! {
                user_id: user_id,
                name: "Kids",
                avatar: kid_avatar,
                is_child_profile: 1,
                created_at: now_text.clone(),
                updated_at: now_text.clone(),
            })
            .await?;

        let (token_id, plain_token) = create_token(user_id, &token_name, "[\"*\"]", None, &now_text).await?;
        let session_id = Uuid::new_v4().to_string();
        db::table("devices")
            .insert(db::values! {
                user_id: user_id,
                sanctum_token_id: token_id,
                device_id: Uuid::new_v4().to_string(),
                device_name: device_name.clone(),
                platform: platform.clone(),
                active_profile: profile_id.to_string(),
                session_id: session_id,
                last_activity: now_text.clone(),
                created_at: now_text.clone(),
                updated_at: now_text.clone(),
            })
            .await?;
        Ok(RegistrationOutcome::Created {
            user_id,
            token: plain_token,
        })
    })
    .await?;

    match outcome {
        RegistrationOutcome::EmailTaken => Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email has already been taken.",
        )),
        RegistrationOutcome::MobileTaken => Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The mobile has already been taken.",
        )),
        RegistrationOutcome::Created { user_id, token } => Ok(Json(json!({
            "status": true,
            "data": {
                "id": user_id,
                "first_name": first_name,
                "last_name": last_name,
                "username": username,
                "email": email,
                "mobile": mobile,
                "api_token": token,
                "avatar": null,
                "login_type": login_type,
            },
            "message": "Registration successful.",
        }))
        .into_response()),
    }
}

pub async fn login(request: Request) -> laravel::Result<Response> {
    let input: LoginInput = request.parse()?;
    let Some(email) = input
        .email
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty() && value.len() <= 191 && value.contains('@'))
    else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email field is required and must be valid.",
        ));
    };
    let Some(password) = input
        .password
        .as_deref()
        .filter(|value| !value.is_empty() && value.len() <= 1024)
    else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The password field is required.",
        ));
    };
    if !writes_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer authentication write database is not configured.",
        ));
    }

    let user: Option<LoginUser> = db::table("users")
        .select([
            "id",
            "first_name",
            "last_name",
            "email",
            "mobile",
            "login_type",
            "gender",
            "date_of_birth",
            "email_verified_at",
            "is_banned",
            "is_subscribe",
            "is_parental_lock_enable",
            "status",
            "last_notification_seen",
            "created_at",
            "updated_at",
            "deleted_at",
            "file_url",
            "country_code",
            "address",
            "user_type",
            "password as password_hash",
        ])
        .filter(col("email").eq(email))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(user) = user else {
        return Ok(error(StatusCode::BAD_REQUEST, "Please register before login."));
    };

    let demo_enabled = db::table("settings")
        .select(["val"])
        .filter(col("name").eq("demo_login"))
        .first::<SettingValue>()
        .await?
        .and_then(|setting| setting.val)
        .is_some_and(|value| matches!(value.as_str(), "1" | "true" | "on"));
    if !demo_enabled
        && (email.eq_ignore_ascii_case("demo@swann.com") || user.user_type.as_deref() == Some("demo_admin"))
    {
        return Ok(error(StatusCode::FORBIDDEN, "Demo login is disabled."));
    }

    if !user
        .password_hash
        .as_deref()
        .is_some_and(|hash| verify_password(password, hash))
    {
        // Match PHP's existing sendError response status for bad credentials.
        return Ok(Json(json!({
            "status": false,
            "message": "The provided credentials do not match our records.",
        }))
        .into_response());
    }
    if user.is_banned.unwrap_or(0) == 1 || user.status.unwrap_or(0) == 0 {
        return Ok(error(StatusCode::BAD_REQUEST, "Login failed."));
    }

    let subscription = active_subscription(user.id).await?;
    let device_count = db::table("devices").filter(col("user_id").eq(user.id)).count().await?;
    let limit = subscription
        .as_ref()
        .and_then(|record| record.plan_type.as_deref())
        .and_then(device_limit)
        .unwrap_or_else(configured_device_limit);
    if device_count >= u64::try_from(limit).unwrap_or(1) {
        return management_token_response(user.id).await;
    }

    let profile: Option<ProfileId> = db::table("user_multi_profiles")
        .select(["id"])
        .filter(col("user_id").eq(user.id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .first()
        .await?;
    let profile_id = profile.map(|record| record.id);
    let device_name = input
        .device_name
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "OTT device".to_owned());
    let platform = input
        .platform
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "unknown".to_owned());
    let now = laravel::now();
    let now_text = now.format("%Y-%m-%d %H:%M:%S").to_string();
    let token_name = std::env::var("APP_NAME").unwrap_or_else(|_| "OTT Platform".to_owned());
    let (plain_token, session_id) = db::transaction(async |_| {
        let (token_id, plain_token) = create_token(user.id, &token_name, "[\"*\"]", None, &now_text).await?;
        let session_id = Uuid::new_v4().to_string();
        let device_id = Uuid::new_v4().to_string();
        db::table("devices")
            .insert(db::values! {
                user_id: user.id,
                sanctum_token_id: token_id,
                device_id: device_id,
                device_name: device_name,
                platform: platform,
                active_profile: profile_id.map(|id| id.to_string()),
                session_id: session_id.clone(),
                last_activity: now_text.clone(),
                created_at: now_text.clone(),
                updated_at: now_text.clone(),
            })
            .await?;
        Ok((plain_token, session_id))
    })
    .await?;

    let plan_details = if user.is_subscribe.unwrap_or(0) == 1 {
        subscription.map(login_subscription_item)
    } else {
        None
    };
    let first_name = user.first_name.unwrap_or_default();
    let last_name = user.last_name.unwrap_or_default();
    let data = json!({
        "id": user.id,
        "first_name": first_name,
        "last_name": last_name,
        "email": user.email,
        "mobile": user.mobile,
        "login_type": user.login_type,
        "gender": user.gender,
        "date_of_birth": user.date_of_birth.map(|value| date_part(&value)),
        "email_verified_at": user.email_verified_at,
        "is_banned": user.is_banned.unwrap_or(0),
        "is_subscribe": user.is_subscribe.unwrap_or(0),
        "user_type": user.user_type.unwrap_or_else(|| "user".to_owned()),
        "is_parental_lock_enable": user.is_parental_lock_enable.unwrap_or(0),
        "status": user.status.unwrap_or(0),
        "last_notification_seen": user.last_notification_seen,
        "created_at": user.created_at,
        "updated_at": user.updated_at,
        "deleted_at": user.deleted_at,
        "short_drama_session_token": null,
        "api_token": plain_token,
        "full_name": format!("{first_name} {last_name}"),
        "is_user_exist": true,
        "profile_image": public_asset_url(user.file_url, "users", "image"),
        "country_code": user.country_code,
        "media": [],
        "plan_details": plan_details,
        "session_id": session_id,
        "address": user.address,
    });
    Ok(Json(json!({ "status": true, "data": data, "message": "User login successfully." })).into_response())
}

pub(super) async fn complete_tv_login(
    user_id: i64,
    session_id: &str,
    device_name: &str,
    platform: &str,
) -> laravel::Result<Response> {
    let user: Option<LoginUser> = db::table("users")
        .select([
            "id",
            "first_name",
            "last_name",
            "email",
            "mobile",
            "login_type",
            "gender",
            "date_of_birth",
            "email_verified_at",
            "is_banned",
            "is_subscribe",
            "is_parental_lock_enable",
            "status",
            "last_notification_seen",
            "created_at",
            "updated_at",
            "deleted_at",
            "file_url",
            "country_code",
            "address",
            "user_type",
            "password as password_hash",
        ])
        .filter(col("id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(user) = user else {
        return Ok(Json(json!({ "status": "user_not_found" })).into_response());
    };

    let subscription = active_subscription(user_id).await?;
    let device_count = db::table("devices").filter(col("user_id").eq(user_id)).count().await?;
    let device_limit = subscription
        .as_ref()
        .and_then(|record| record.plan_type.as_deref())
        .and_then(device_limit)
        .unwrap_or_else(configured_device_limit);
    if device_count >= u64::try_from(device_limit).unwrap_or(1) {
        let devices: Vec<TvDeviceRecord> = db::table("devices")
            .select([
                "id",
                "user_id",
                "device_id",
                "device_name",
                "active_profile",
                "platform",
                "created_at",
                "updated_at",
                "deleted_at",
            ])
            .filter(col("user_id").eq(user_id))
            .order_by(col("id").asc())
            .get()
            .await?;
        let other_devices: Vec<Value> = devices
            .into_iter()
            .map(|device| {
                json!({
                    "id": device.id,
                    "user_id": device.user_id,
                    "device_id": device.device_id,
                    "device_name": device.device_name,
                    "active_profile": device.active_profile,
                    "platform": device.platform,
                    "created_at": device.created_at,
                    "updated_at": device.updated_at,
                    "deleted_at": device.deleted_at,
                })
            })
            .collect();
        return Ok((
            StatusCode::NOT_ACCEPTABLE,
            Json(json!({
                "status": true,
                "status_code": 406,
                "message": "Your device limit has been reached.",
                "other_device": other_devices,
            })),
        )
            .into_response());
    }
    if user.is_banned.unwrap_or(0) == 1 || user.status.unwrap_or(0) == 0 {
        return Ok(Json(json!({ "status": false, "message": "Login failed." })).into_response());
    }
    if !writes_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer authentication write database is not configured.",
        ));
    }

    let profile: Option<ProfileId> = db::table("user_multi_profiles")
        .select(["id"])
        .filter(col("user_id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .first()
        .await?;
    let now_text = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let token_name = std::env::var("APP_NAME").unwrap_or_else(|_| "OTT Platform".to_owned());
    let token = db::transaction(async |_| {
        let (token_id, plain_token) = create_token(user_id, &token_name, "[\"*\"]", None, &now_text).await?;
        let device_id = Uuid::new_v4().to_string();
        db::table("devices")
            .insert(db::values! {
                user_id: user_id,
                sanctum_token_id: token_id,
                device_id: device_id.as_str(),
                device_name: device_name,
                platform: platform,
                active_profile: profile.map(|row| row.id.to_string()),
                session_id: session_id,
                last_activity: now_text.as_str(),
                created_at: now_text.as_str(),
                updated_at: now_text.as_str(),
            })
            .await?;
        Ok(plain_token)
    })
    .await?;

    let plan_details = if user.is_subscribe.unwrap_or(0) == 1 {
        subscription.map(login_subscription_item)
    } else {
        None
    };
    let first_name = user.first_name.unwrap_or_default();
    let last_name = user.last_name.unwrap_or_default();
    let data = json!({
        "id": user.id,
        "first_name": first_name,
        "last_name": last_name,
        "email": user.email,
        "mobile": user.mobile,
        "login_type": user.login_type,
        "gender": user.gender,
        "date_of_birth": user.date_of_birth.map(|value| date_part(&value)),
        "email_verified_at": user.email_verified_at,
        "is_banned": user.is_banned.unwrap_or(0),
        "is_subscribe": user.is_subscribe.unwrap_or(0),
        "user_type": user.user_type.unwrap_or_else(|| "user".to_owned()),
        "is_parental_lock_enable": user.is_parental_lock_enable.unwrap_or(0),
        "status": user.status.unwrap_or(0),
        "last_notification_seen": user.last_notification_seen,
        "created_at": user.created_at,
        "updated_at": user.updated_at,
        "deleted_at": user.deleted_at,
        "short_drama_session_token": null,
        "api_token": token,
        "full_name": format!("{first_name} {last_name}"),
        "is_user_exist": true,
        "profile_image": public_asset_url(user.file_url, "users", "image"),
        "country_code": user.country_code,
        "media": [],
        "plan_details": plan_details,
        "session_id": session_id,
        "address": user.address,
    });
    Ok(Json(json!({ "status": true, "data": data, "message": "User login successfully." })).into_response())
}

async fn active_subscription(user_id: i64) -> laravel::Result<Option<LoginSubscription>> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("subscriptions")
        .select([
            "id",
            "plan_id",
            "user_id",
            "start_date",
            "end_date",
            "status",
            "amount",
            "discount_percentage",
            "tax_amount",
            "total_amount",
            "name",
            "identifier",
            "type",
            "duration",
            "level",
            "plan_type",
            "payment_id",
            "device_id",
            "coupon_discount",
            "is_trial",
            "is_manual",
            "cancel_at_period_end",
            "cancelled_at",
            "cancellation_reason",
            "created_at",
            "updated_at",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("status").eq("active"))
        .filter(col("deleted_at").is_null())
        .filter(col("end_date").is_null() | col("end_date").ge(now))
        .order_by(col("id").desc())
        .first()
        .await
}

fn login_subscription_item(row: LoginSubscription) -> Value {
    let plan_type = row
        .plan_type
        .as_deref()
        .and_then(|value| serde_json::from_str::<Value>(value).ok());
    json!({
        "id": row.id,
        "plan_id": row.plan_id,
        "user_id": row.user_id,
        "start_date": row.start_date,
        "end_date": row.end_date,
        "status": row.status,
        "amount": row.amount,
        "discount_percentage": row.discount_percentage,
        "tax_amount": row.tax_amount,
        "total_amount": row.total_amount,
        "name": row.name,
        "identifier": row.identifier,
        "type": row.r#type,
        "duration": row.duration,
        "level": row.level,
        "plan_type": plan_type,
        "payment_id": row.payment_id,
        "device_id": row.device_id,
        "coupon_discount": row.coupon_discount,
        "is_trial": row.is_trial,
        "is_manual": row.is_manual,
        "cancel_at_period_end": row.cancel_at_period_end,
        "cancelled_at": row.cancelled_at,
        "cancellation_reason": row.cancellation_reason,
        "created_at": row.created_at,
        "updated_at": row.updated_at,
    })
}

async fn management_token_response(user_id: i64) -> laravel::Result<Response> {
    let devices: Vec<DeviceRecord> = db::table("devices")
        .select([
            "id",
            "user_id",
            "device_id",
            "device_name",
            "active_profile",
            "platform",
            "created_at",
            "updated_at",
        ])
        .filter(col("user_id").eq(user_id))
        .order_by(col("id").asc())
        .get()
        .await?;
    let now = laravel::now();
    let now_text = now.format("%Y-%m-%d %H:%M:%S").to_string();
    let expires_at = now
        .checked_add(5.minutes())
        .map_err(|_| laravel::Error::msg("Unable to calculate token expiry"))?
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    let (token_id, plain_token) = create_token(
        user_id,
        "device-management",
        "[\"device-sessions:manage\"]",
        Some(expires_at),
        &now_text,
    )
    .await?;
    let _ = token_id;
    let other_devices: Vec<Value> = devices
        .into_iter()
        .map(|device| {
            json!({
                "id": device.id,
                "user_id": device.user_id,
                "device_id": device.device_id,
                "device_name": device.device_name,
                "active_profile": device.active_profile,
                "platform": device.platform,
                "created_at": device.created_at,
                "updated_at": device.updated_at,
                "session_id": Uuid::new_v4().to_string(),
                "last_activity": now_text,
            })
        })
        .collect();
    Ok((
        StatusCode::NOT_ACCEPTABLE,
        Json(json!({
            "error": "Device limit reached.",
            "other_device": other_devices,
            "device_management_token": plain_token,
        })),
    )
        .into_response())
}

async fn create_token(
    user_id: i64,
    name: &str,
    abilities: &str,
    expires_at: Option<String>,
    now: &str,
) -> laravel::Result<(i64, String)> {
    let secret = format!("{}{}", Uuid::new_v4().simple(), Uuid::new_v4().simple());
    let token_hash = hex::encode(Sha256::digest(secret.as_bytes()));
    let token_id = db::table("personal_access_tokens")
        .insert_get_id(
            db::values! {
                tokenable_type: "App\\Models\\User",
                tokenable_id: user_id,
                name: name,
                token: token_hash,
                abilities: abilities,
                last_used_at: Option::<String>::None,
                expires_at: expires_at,
                created_at: now,
                updated_at: now,
            },
            "id",
        )
        .await?;
    Ok((token_id, format!("{token_id}|{secret}")))
}

fn verify_password(password: &str, hash: &str) -> bool {
    if hash.starts_with("$2") {
        return bcrypt::verify(password, hash).unwrap_or(false);
    }
    let Ok(parsed) = PasswordHash::new(hash) else {
        return false;
    };
    Argon2::default().verify_password(password.as_bytes(), &parsed).is_ok()
}

fn device_limit(plan_type: &str) -> Option<i64> {
    fn find(value: &Value) -> Option<i64> {
        match value {
            Value::Object(object) => {
                if object.get("slug").and_then(Value::as_str) == Some("device-limit")
                    && object
                        .get("limitation_value")
                        .or_else(|| object.get("enabled"))
                        .is_some_and(truthy)
                {
                    let raw = object.get("limit")?;
                    let raw = raw.get("value").unwrap_or(raw);
                    return raw
                        .as_i64()
                        .or_else(|| raw.as_str()?.parse().ok())
                        .map(|limit: i64| limit.max(1));
                }
                object.values().find_map(find)
            }
            Value::Array(values) => values.iter().find_map(find),
            _ => None,
        }
    }
    find(&serde_json::from_str::<Value>(plan_type).ok()?)
}

fn truthy(value: &Value) -> bool {
    match value {
        Value::Bool(value) => *value,
        Value::Number(value) => value.as_i64().unwrap_or(0) != 0,
        Value::String(value) => matches!(value.as_str(), "1" | "true" | "on"),
        _ => false,
    }
}

fn configured_device_limit() -> i64 {
    std::env::var("CUSTOMER_API_DEVICE_LIMIT")
        .ok()
        .and_then(|value| value.parse::<i64>().ok())
        .filter(|limit| *limit > 0)
        .unwrap_or(1)
}

fn required_text(value: Option<&str>, maximum_length: usize) -> Option<&str> {
    value
        .map(str::trim)
        .filter(|value| !value.is_empty() && value.chars().count() <= maximum_length)
}

fn valid_email(value: &str) -> bool {
    let Some((local, domain)) = value.split_once('@') else {
        return false;
    };
    !local.is_empty()
        && !domain.is_empty()
        && !value.chars().any(char::is_whitespace)
        && domain.contains('.')
        && !domain.starts_with('.')
        && !domain.ends_with('.')
}

fn valid_registration_password(value: &str) -> bool {
    value.chars().count() >= 8
        && value.len() <= 72
        && value.chars().any(char::is_alphabetic)
        && value.chars().any(char::is_numeric)
}

fn is_ajax(value: &Option<Value>) -> bool {
    match value {
        Some(Value::Bool(value)) => *value,
        Some(Value::Number(value)) => value.as_i64() == Some(1),
        Some(Value::String(value)) => value == "1",
        _ => false,
    }
}

fn date_part(value: &str) -> String {
    value.split_once(' ').map_or(value, |(date, _)| date).to_owned()
}

fn writes_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn error(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{device_limit, is_ajax, required_text, valid_email, valid_registration_password, verify_password};
    use serde_json::json;

    #[test]
    fn device_limit_reads_nested_subscription_snapshots() {
        let snapshot =
            json!([{ "group": [{ "slug": "device-limit", "limitation_value": true, "limit": { "value": 4 } }] }]);
        assert_eq!(device_limit(&snapshot.to_string()), Some(4));
        assert_eq!(
            device_limit("[{\"slug\":\"device-limit\",\"limitation_value\":false,\"limit\":3}]"),
            None
        );
    }

    #[test]
    fn registration_validation_requires_names_mobile_and_valid_email() {
        assert_eq!(required_text(Some("  Amina "), 191), Some("Amina"));
        assert_eq!(required_text(Some("   "), 191), None);
        assert!(valid_email("amina@example.org"));
        assert!(!valid_email("amina@localhost"));
        assert!(!valid_email("amina example.org"));
        assert!(valid_registration_password("ramadan2026"));
        assert!(!valid_registration_password("justletters"));
    }

    #[test]
    fn ajax_flag_matches_laravel_truth_for_registration_mobile_formatting() {
        assert!(is_ajax(&Some(json!(1))));
        assert!(is_ajax(&Some(json!("1"))));
        assert!(is_ajax(&Some(json!(true))));
        assert!(!is_ajax(&Some(json!(0))));
    }

    #[test]
    fn password_verification_handles_php_bcrypt_and_rejects_malformed_hashes() {
        let bcrypt_hash = bcrypt::hash("secret", 4).expect("test bcrypt hash is generated");
        let php_bcrypt_hash = format!("$2y${}", &bcrypt_hash[4..]);
        assert!(verify_password("secret", &php_bcrypt_hash));
        assert!(!verify_password("wrong", &php_bcrypt_hash));
        assert!(!verify_password("secret", "not-a-password-hash"));
    }
}
