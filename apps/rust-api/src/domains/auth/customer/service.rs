use chrono::{NaiveDate, NaiveDateTime, Utc};
use rand::{distributions::Alphanumeric, Rng};
use serde_json::{json, Value};
use sqlx::MySqlPool;
use uuid::Uuid;

use crate::{
    shared::{get_setting, hash_laravel_bcrypt, storage_url, verify_laravel_bcrypt, AuthUser},
    ApiError,
};

use super::{
    models::{
        ChangePasswordPayload, CheckMobilePayload, ForgotPasswordPayload, LoginPayload,
        ParentalLockPayload, PinPayload, RegisterPayload, ServiceReply, SocialLoginPayload,
        SubscriptionRecord, UpdateProfilePayload, UserRecord, VerifyOtpPayload,
    },
    repository,
};

fn api_error_reply(status: u16, message: &str, extra: Option<Value>) -> ServiceReply {
    let mut body = json!({
        "status": false,
        "message": message,
    });
    if let (Some(obj), Some(Value::Object(ext))) = (body.as_object_mut(), extra) {
        for (k, v) in ext {
            obj.insert(k, v);
        }
    }
    ServiceReply::Json { status, body }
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

async fn check_device_limit_for_login(
    pool: &MySqlPool,
    user: &UserRecord,
    subscription: Option<&SubscriptionRecord>,
) -> Result<Option<ServiceReply>, ApiError> {
    repository::prune_stale_web_devices(pool, user.id).await?;
    let devices = repository::fetch_user_devices(pool, user.id).await?;

    let limit = subscription
        .and_then(|s| plan_entitlement_integer_limit(s.plan_type.as_deref(), "device-limit"))
        .unwrap_or(1);

    if (devices.len() as i64) < limit {
        return Ok(None);
    }

    let mgmt_token = repository::issue_short_lived_device_mgmt_token(pool, user.id).await?;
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

    Ok(Some(ServiceReply::Json {
        status: 406,
        body: json!({
            "error": "Device limit reached.",
            "other_device": other_device,
            "device_management_token": mgmt_token,
        }),
    }))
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

pub async fn register(
    pool: &MySqlPool,
    payload: RegisterPayload,
) -> Result<ServiceReply, ApiError> {
    let first_name = payload.first_name.as_deref().unwrap_or("").trim();
    let last_name = payload.last_name.as_deref().unwrap_or("").trim();
    let email = payload.email.as_deref().unwrap_or("").trim();
    let password = payload.password.as_deref().unwrap_or("");
    let raw_mobile = payload.mobile.as_deref().unwrap_or("").trim();

    if first_name.is_empty() || first_name.len() > 191 {
        return Ok(api_error_reply(
            422,
            "The first name field is required.",
            None,
        ));
    }
    if last_name.is_empty() || last_name.len() > 191 {
        return Ok(api_error_reply(
            422,
            "The last name field is required.",
            None,
        ));
    }
    if !is_valid_email(email) {
        return Ok(api_error_reply(
            422,
            "The email field must be a valid email address.",
            None,
        ));
    }
    if password.len() < 8 {
        return Ok(api_error_reply(
            422,
            "The password field must be at least 8 characters.",
            None,
        ));
    }
    if raw_mobile.is_empty() {
        return Ok(api_error_reply(422, "The mobile field is required.", None));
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
    let app_name = get_setting(pool, "app_name")
        .await?
        .unwrap_or_else(|| "OTT".to_owned());

    let mut tx = pool.begin().await?;

    if repository::count_users_by_email_in_tx(&mut tx, email).await? > 0 {
        tx.rollback().await?;
        return Ok(api_error_reply(
            422,
            "The email has already been taken.",
            None,
        ));
    }

    if repository::count_users_by_mobile_in_tx(&mut tx, &mobile).await? > 0 {
        tx.rollback().await?;
        return Ok(api_error_reply(
            422,
            "The mobile has already been taken.",
            None,
        ));
    }

    let user_id = repository::insert_registered_user_in_tx(
        &mut tx,
        first_name,
        last_name,
        payload.username.as_deref(),
        email,
        &mobile,
        payload.address.as_deref(),
        dob,
        &password_hash,
        payload.login_type.as_deref(),
        payload.gender.as_deref(),
        payload.country_code.as_deref(),
    )
    .await?;

    repository::assign_role_by_name_in_tx(&mut tx, user_id, "user").await?;

    let default_avatar = "/storage/avatars/image/icon2.png";
    let profile_name: String = first_name.chars().take(12).collect();
    let profile_id =
        repository::insert_default_profile_in_tx(&mut tx, user_id, &profile_name, default_avatar)
            .await?;

    let (token_id, api_token) =
        repository::issue_token_in_tx(&mut tx, user_id, &app_name, "[\"*\"]", None).await?;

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

    let profile_id_str = profile_id.to_string();
    repository::insert_device_in_tx(
        &mut tx,
        user_id,
        token_id,
        &Uuid::new_v4().to_string(),
        device_name,
        platform,
        Some(&profile_id_str),
    )
    .await?;

    tx.commit().await?;

    Ok(ServiceReply::Ok {
        message: "User registered successfully.",
        data: json!({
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
    })
}

pub async fn login(pool: &MySqlPool, payload: LoginPayload) -> Result<ServiceReply, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim();
    let password = payload.password.as_deref().unwrap_or("");

    if email.is_empty() || password.is_empty() {
        return Ok(api_error_reply(
            422,
            "Email and password are required.",
            None,
        ));
    }

    let Some(user) = repository::fetch_user_by_email(pool, email).await? else {
        return Ok(api_error_reply(400, "Please register before login.", None));
    };

    let demo_enabled = get_setting(pool, "demo_login").await?.as_deref() == Some("1");
    if !demo_enabled
        && (email == "demo@swann.com" || user.user_type.as_deref() == Some("demo_admin"))
    {
        return Ok(api_error_reply(403, "Demo login is disabled.", None));
    }

    if !verify_laravel_bcrypt(password, &user.password) {
        return Ok(api_error_reply(
            200,
            "These credentials do not match our records.",
            Some(json!({ "errors": { "error": "Unauthorised" } })),
        ));
    }

    if user.is_banned == 1 || user.status == 0 {
        return Ok(api_error_reply(
            400,
            "Login failed. Your account is inactive or banned.",
            None,
        ));
    }

    let subscription = if user.is_subscribe == 1 {
        repository::fetch_active_subscription(pool, user.id).await?
    } else {
        None
    };

    if let Some(limit_response) =
        check_device_limit_for_login(pool, &user, subscription.as_ref()).await?
    {
        return Ok(limit_response);
    }

    let app_name = get_setting(pool, "app_name")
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

    let mut tx = pool.begin().await?;
    let (token_id, api_token) =
        repository::issue_token_in_tx(&mut tx, user.id, &app_name, "[\"*\"]", None).await?;
    let active_profile = repository::fetch_first_profile_id_in_tx(&mut tx, user.id)
        .await?
        .map(|p| p.to_string());

    repository::insert_device_in_tx(
        &mut tx,
        user.id,
        token_id,
        &Uuid::new_v4().to_string(),
        device_name,
        platform,
        active_profile.as_deref(),
    )
    .await?;
    tx.commit().await?;

    let body = serialize_login_resource(&user, &api_token, subscription.as_ref());
    Ok(ServiceReply::Ok {
        message: "User login successfully.",
        data: body,
    })
}

pub async fn social_login(
    pool: &MySqlPool,
    payload: SocialLoginPayload,
) -> Result<ServiceReply, ApiError> {
    let login_type = payload.login_type.as_deref().unwrap_or("").trim();
    if login_type.is_empty() {
        return Ok(api_error_reply(
            422,
            "The login_type field is required.",
            None,
        ));
    }

    let existing = if login_type == "otp" {
        let mobile = payload.mobile.as_deref().unwrap_or("").trim();
        repository::fetch_user_by_mobile(pool, mobile).await?
    } else {
        let email = payload.email.as_deref().unwrap_or("").trim();
        repository::fetch_user_by_email(pool, email).await?
    };

    let (user, message) = if let Some(user_data) = existing {
        let subscription = if user_data.is_subscribe == 1 {
            repository::fetch_active_subscription(pool, user_data.id).await?
        } else {
            None
        };
        if let Some(limit_response) =
            check_device_limit_for_login(pool, &user_data, subscription.as_ref()).await?
        {
            return Ok(limit_response);
        }
        if user_data.login_type.as_deref().unwrap_or("").is_empty() && login_type == "google" {
            return Ok(api_error_reply(
                400,
                "The email has already been taken.",
                None,
            ));
        }
        (user_data, "Login successful.".to_owned())
    } else {
        let (by_email, key_val) = if login_type == "google" || login_type == "apple" {
            (true, payload.email.as_deref().unwrap_or("").trim())
        } else {
            (false, payload.mobile.as_deref().unwrap_or("").trim())
        };

        let trashed_count = repository::count_trashed_social_user(pool, by_email, key_val).await?;
        if trashed_count > 0 {
            let msg = if login_type == "google" {
                "The email has already been taken."
            } else {
                "The username has already been taken."
            };
            return Ok(api_error_reply(400, msg, None));
        }

        if login_type == "otp" {
            return Ok(ServiceReply::Json {
                status: 400,
                body: json!({
                    "status": false,
                    "message": {
                        "status": true,
                        "is_user_exist": false,
                    }
                }),
            });
        }

        let email = payload.email.as_deref().unwrap_or("").trim();
        if !is_valid_email(email) {
            return Ok(api_error_reply(
                422,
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

        let mut tx = pool.begin().await?;
        let new_user_id = repository::insert_social_user_in_tx(
            &mut tx,
            first_name,
            last_name,
            email,
            payload.mobile.as_deref(),
            &password_hash,
            user_type,
            login_type,
        )
        .await?;

        repository::assign_role_by_name_in_tx(&mut tx, new_user_id, user_type).await?;

        let profile_name: String = if first_name.is_empty() {
            "User".to_owned()
        } else {
            first_name.chars().take(12).collect()
        };
        repository::insert_default_profile_in_tx(
            &mut tx,
            new_user_id,
            &profile_name,
            "/storage/avatars/image/icon2.png",
        )
        .await?;
        tx.commit().await?;

        let created = repository::fetch_user_by_id(pool, new_user_id)
            .await?
            .ok_or(ApiError::NotFound)?;
        (created, format!("{user_type} saved successfully."))
    };

    let app_name = get_setting(pool, "app_name")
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

    let mut tx = pool.begin().await?;
    let (token_id, api_token) =
        repository::issue_token_in_tx(&mut tx, user.id, &app_name, "[\"*\"]", None).await?;
    let active_profile = repository::fetch_first_profile_id_in_tx(&mut tx, user.id)
        .await?
        .map(|p| p.to_string());

    repository::insert_device_in_tx(
        &mut tx,
        user.id,
        token_id,
        &Uuid::new_v4().to_string(),
        device_name,
        platform,
        active_profile.as_deref(),
    )
    .await?;
    tx.commit().await?;

    let subscription = if user.is_subscribe == 1 {
        repository::fetch_active_subscription(pool, user.id).await?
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

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "data": body,
            "message": message,
        }),
    })
}

pub async fn forgot_password(
    pool: &MySqlPool,
    payload: ForgotPasswordPayload,
) -> Result<ServiceReply, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim();
    if !is_valid_email(email) {
        return Ok(api_error_reply(
            422,
            "The email field must be a valid email address.",
            None,
        ));
    }

    let Some((_, login_type)) = repository::find_user_login_type_by_email(pool, email).await?
    else {
        return Ok(api_error_reply(
            404,
            "This email is not registered. Please check your email address.",
            None,
        ));
    };

    if matches!(login_type.as_deref(), Some("otp") | Some("google")) {
        return Ok(api_error_reply(
            404,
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

    repository::upsert_password_reset_token(pool, email, &token_hash).await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "We have emailed your password reset link.",
        }),
    })
}

pub fn csrf_token() -> Value {
    json!({
        "csrf_token": Value::Null,
        "message": "CSRF token not available for this request type",
    })
}

pub async fn check_mobile_exists(
    pool: &MySqlPool,
    payload: CheckMobilePayload,
) -> Result<Value, ApiError> {
    let mobile = payload.mobile.as_deref().unwrap_or("").trim();
    if mobile.is_empty() {
        return Ok(json!({
            "status": false,
            "message": "Mobile number is required.",
        }));
    }

    let count = repository::count_users_by_mobile(pool, mobile).await?;

    if count > 0 {
        Ok(json!({
            "status": true,
            "message": "Mobile is registered.",
        }))
    } else {
        Ok(json!({
            "status": false,
            "message": "Mobile is not registered.",
        }))
    }
}

pub async fn logout(pool: &MySqlPool, auth: &AuthUser) -> Result<ServiceReply, ApiError> {
    let mut tx = pool.begin().await?;
    repository::delete_tv_sessions_by_user_in_tx(&mut tx, auth.id).await?;
    repository::end_playback_sessions_for_token_in_tx(&mut tx, auth.id, auth.token_id).await?;
    repository::delete_device_for_token_in_tx(&mut tx, auth.id, auth.token_id).await?;
    repository::delete_token_by_id_in_tx(&mut tx, auth.token_id).await?;
    tx.commit().await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "User logout successfully.",
        }),
    })
}

pub async fn current_user(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let user = repository::fetch_user_by_id(pool, user_id)
        .await?
        .ok_or(ApiError::Unauthorized)?;

    Ok(json!({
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
    }))
}

pub async fn user_detail(pool: &MySqlPool, user_id: u64) -> Result<ServiceReply, ApiError> {
    let user = repository::fetch_user_by_id(pool, user_id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    let profile = repository::fetch_user_profile_links(pool, user_id).await?;

    Ok(ServiceReply::Ok {
        message: "User details retrieved successfully.",
        data: json!({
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
    })
}

pub async fn update_profile(
    pool: &MySqlPool,
    user_id: u64,
    payload: UpdateProfilePayload,
) -> Result<ServiceReply, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim();
    let mobile = payload.mobile.as_deref().unwrap_or("").trim();
    let dob_raw = payload.date_of_birth.as_deref().unwrap_or("").trim();

    if !is_valid_email(email) {
        return Ok(api_error_reply(
            422,
            "The email field must be a valid email address.",
            None,
        ));
    }
    if mobile.is_empty() {
        return Ok(api_error_reply(422, "The mobile field is required.", None));
    }
    let Some(dob) = NaiveDate::parse_from_str(dob_raw, "%Y-%m-%d").ok() else {
        return Ok(api_error_reply(
            422,
            "The date_of_birth field must be a valid date (YYYY-MM-DD).",
            None,
        ));
    };
    if dob > Utc::now().date_naive() {
        return Ok(api_error_reply(
            422,
            "The date_of_birth must be a date before or equal to today.",
            None,
        ));
    }

    let mut tx = pool.begin().await?;
    if repository::count_other_users_by_email_in_tx(&mut tx, email, user_id).await? > 0 {
        tx.rollback().await?;
        return Ok(api_error_reply(
            422,
            "The email has already been taken.",
            None,
        ));
    }

    if repository::count_other_users_by_mobile_in_tx(&mut tx, mobile, user_id).await? > 0 {
        tx.rollback().await?;
        return Ok(api_error_reply(
            422,
            "The mobile has already been taken.",
            None,
        ));
    }

    repository::update_user_profile_in_tx(
        &mut tx,
        user_id,
        email,
        mobile,
        dob,
        payload.first_name.as_deref(),
        payload.last_name.as_deref(),
        payload.gender.as_deref(),
        payload.address.as_deref(),
        payload.country_code.as_deref(),
        payload.username.as_deref(),
    )
    .await?;
    tx.commit().await?;

    let updated = repository::fetch_user_by_id(pool, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    let roles = repository::fetch_user_role_names(pool, user_id).await?;

    Ok(ServiceReply::Ok {
        message: "Profile updated successfully.",
        data: json!({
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
    })
}

pub async fn change_password(
    pool: &MySqlPool,
    auth: &AuthUser,
    payload: ChangePasswordPayload,
) -> Result<ServiceReply, ApiError> {
    let old_pw = payload.old_password.as_deref().unwrap_or("");
    let new_pw = payload.new_password.as_deref().unwrap_or("");

    if old_pw.is_empty() {
        return Ok(api_error_reply(
            422,
            "The old_password field is required.",
            None,
        ));
    }
    if new_pw.len() < 8 {
        return Ok(api_error_reply(
            422,
            "The new_password field must be at least 8 characters.",
            None,
        ));
    }
    if new_pw == old_pw {
        return Ok(api_error_reply(
            400,
            "New password cannot be the same as old password.",
            None,
        ));
    }

    let user = repository::fetch_user_by_id(pool, auth.id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    if !verify_laravel_bcrypt(old_pw, &user.password) {
        return Ok(api_error_reply(200, "Old password does not match.", None));
    }

    let new_hash = hash_laravel_bcrypt(new_pw)?;
    let app_name = get_setting(pool, "app_name")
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

    let mut tx = pool.begin().await?;
    repository::end_playback_sessions_for_token_in_tx(&mut tx, auth.id, auth.token_id).await?;
    repository::delete_device_for_token_in_tx(&mut tx, auth.id, auth.token_id).await?;
    repository::delete_token_by_id_in_tx(&mut tx, auth.token_id).await?;
    repository::update_user_password_in_tx(&mut tx, auth.id, &new_hash).await?;

    let (token_id, api_token) =
        repository::issue_token_in_tx(&mut tx, auth.id, &app_name, "[\"*\"]", None).await?;
    let active_profile = repository::fetch_first_profile_id_in_tx(&mut tx, auth.id)
        .await?
        .map(|p| p.to_string());
    repository::insert_device_in_tx(
        &mut tx,
        auth.id,
        token_id,
        &Uuid::new_v4().to_string(),
        device_name,
        platform,
        active_profile.as_deref(),
    )
    .await?;
    tx.commit().await?;

    Ok(ServiceReply::Ok {
        message: "Password changed successfully.",
        data: json!({
            "api_token": api_token,
            "name": user.full_name(),
        }),
    })
}

pub(crate) async fn delete_account_data(pool: &MySqlPool, user_id: u64) -> Result<(), ApiError> {
    let mut tx = pool.begin().await?;
    repository::delete_account_in_tx(&mut tx, user_id).await?;
    tx.commit().await?;
    Ok(())
}

pub async fn delete_account(pool: &MySqlPool, user_id: u64) -> Result<ServiceReply, ApiError> {
    delete_account_data(pool, user_id).await?;
    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "Account deleted successfully.",
        }),
    })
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

pub async fn change_pin(
    pool: &MySqlPool,
    user_id: u64,
    payload: PinPayload,
) -> Result<ServiceReply, ApiError> {
    let Some(pin) = payload.pin.as_ref().and_then(extract_pin_string) else {
        return Ok(api_error_reply(422, "The pin field is required.", None));
    };
    if pin.len() != 4 || !pin.chars().all(|c| c.is_ascii_digit()) {
        return Ok(api_error_reply(422, "The pin must be 4 digits.", None));
    }

    let user = repository::fetch_user_by_id(pool, user_id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    let stored_pin = user
        .pin_hash
        .as_deref()
        .filter(|s| !s.is_empty())
        .or_else(|| user.pin.as_deref().filter(|s| !s.is_empty()))
        .unwrap_or("");
    if !stored_pin.is_empty() && pin_matches(stored_pin, &pin) {
        return Ok(api_error_reply(400, "New PIN must be different.", None));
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

    repository::update_user_pin_and_lock(pool, user_id, &pin_hashed, new_lock_state).await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": msg,
            "is_parental_lock_enable": new_lock_state,
        }),
    })
}

pub async fn send_otp(pool: &MySqlPool, user_id: u64) -> Result<ServiceReply, ApiError> {
    let otp = rand::thread_rng().gen_range(1000..=9999).to_string();
    repository::update_user_otp(pool, user_id, &otp).await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "OTP sent successfully",
        }),
    })
}

pub async fn verify_otp(
    pool: &MySqlPool,
    user_id: u64,
    payload: VerifyOtpPayload,
) -> Result<ServiceReply, ApiError> {
    let otp = payload.otp.as_deref().unwrap_or("").trim();
    if otp.is_empty() {
        return Ok(api_error_reply(422, "The otp field is required.", None));
    }

    let matched = repository::find_user_id_matching_otp(pool, user_id, otp).await?;
    if matched.is_none() {
        return Ok(api_error_reply(200, "Invalid OTP.", None));
    }

    repository::clear_user_otp(pool, user_id).await?;

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "OTP verified successfully.",
        }),
    })
}

pub async fn verify_pin(
    pool: &MySqlPool,
    user_id: u64,
    payload: PinPayload,
) -> Result<ServiceReply, ApiError> {
    let Some(pin) = payload.pin.as_ref().and_then(extract_pin_string) else {
        return Ok(api_error_reply(422, "The pin field is required.", None));
    };

    let user = repository::fetch_user_by_id(pool, user_id)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    let stored = user
        .pin_hash
        .as_deref()
        .filter(|s| !s.is_empty())
        .or_else(|| user.pin.as_deref().filter(|s| !s.is_empty()))
        .unwrap_or("");

    if !pin_matches(stored, &pin) {
        return Ok(api_error_reply(400, "Invalid Pin", None));
    }

    if user.pin_hash.as_deref().unwrap_or("").is_empty() {
        let hashed = hash_laravel_bcrypt(&pin)?;
        repository::migrate_user_pin_hash(pool, user_id, &hashed).await?;
    }

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": "Pin verified successfully",
        }),
    })
}

pub async fn update_parental_lock(
    pool: &MySqlPool,
    user_id: u64,
    payload: ParentalLockPayload,
) -> Result<ServiceReply, ApiError> {
    let enabled = match payload.is_parental_lock_enable {
        Some(Value::Bool(b)) => i8::from(b),
        Some(Value::Number(n)) if n.as_i64() == Some(1) => 1,
        Some(Value::Number(n)) if n.as_i64() == Some(0) => 0,
        Some(Value::String(ref s)) if s == "1" || s.eq_ignore_ascii_case("true") => 1,
        Some(Value::String(ref s)) if s == "0" || s.eq_ignore_ascii_case("false") => 0,
        _ => {
            return Ok(api_error_reply(
                422,
                "The is_parental_lock_enable field must be 0 or 1.",
                None,
            ))
        }
    };

    repository::update_parental_lock(pool, user_id, enabled).await?;

    let msg = if enabled == 1 {
        "Parental lock activated successfully."
    } else {
        "Parental lock deactivated successfully."
    };

    Ok(ServiceReply::Json {
        status: 200,
        body: json!({
            "status": true,
            "message": msg,
        }),
    })
}
