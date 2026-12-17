use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use uuid::Uuid;

use crate::http::assets::public_asset_url;

use super::{
    models::{
        LoginDeviceRecord, LoginOutcome, LoginSubscription, LoginUser, PasswordChangeOutcome, RegistrationOutcome,
        TvDeviceRecord, TvLoginOutcome,
    },
    requests::ValidationError,
};

pub(super) fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

pub(super) fn validation_error_response(error: ValidationError) -> Response {
    error_response(error.status, error.message)
}

pub(super) fn mobile_required_response() -> Response {
    Json(json!({ "status": false, "message": "Mobile number is required" })).into_response()
}

pub(super) fn mobile_exists_response(exists: bool) -> Response {
    let (status, message) = if exists {
        (true, "Mobile is registered")
    } else {
        (false, "Mobile is not registered")
    };
    Json(json!({ "status": status, "message": message })).into_response()
}

pub(super) fn change_password_response(outcome: PasswordChangeOutcome) -> Response {
    match outcome {
        PasswordChangeOutcome::WritesNotConfigured => error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer authentication write database is not configured.",
        ),
        PasswordChangeOutcome::AccountMissing => {
            error_response(StatusCode::BAD_REQUEST, "Customer account was not found.")
        }
        PasswordChangeOutcome::OldPasswordMismatch => Json(json!({
            "status": false,
            "message": "The old password is incorrect.",
        }))
        .into_response(),
        PasswordChangeOutcome::Changed { token, name } => Json(json!({
            "status": true,
            "data": { "api_token": token, "name": name },
            "message": "Password updated successfully.",
        }))
        .into_response(),
    }
}

pub(super) fn register_response(outcome: RegistrationOutcome) -> Response {
    match outcome {
        RegistrationOutcome::WritesNotConfigured => error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer registration write database is not configured.",
        ),
        RegistrationOutcome::EmailTaken => {
            error_response(StatusCode::UNPROCESSABLE_ENTITY, "The email has already been taken.")
        }
        RegistrationOutcome::MobileTaken => {
            error_response(StatusCode::UNPROCESSABLE_ENTITY, "The mobile has already been taken.")
        }
        RegistrationOutcome::Created {
            user_id,
            first_name,
            last_name,
            username,
            email,
            mobile,
            token,
            login_type,
        } => Json(json!({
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
        .into_response(),
    }
}

pub(super) fn login_response(outcome: LoginOutcome) -> Response {
    match outcome {
        LoginOutcome::WritesNotConfigured => error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer authentication write database is not configured.",
        ),
        LoginOutcome::UserNotFound => error_response(StatusCode::BAD_REQUEST, "Please register before login."),
        LoginOutcome::DemoLoginDisabled => error_response(StatusCode::FORBIDDEN, "Demo login is disabled."),
        LoginOutcome::InvalidCredentials => {
            // Match PHP's existing sendError response status for bad credentials.
            Json(json!({
                "status": false,
                "message": "The provided credentials do not match our records.",
            }))
            .into_response()
        }
        LoginOutcome::AccountInactive => error_response(StatusCode::BAD_REQUEST, "Login failed."),
        LoginOutcome::DeviceLimitReached {
            devices,
            management_token,
            now_text,
        } => device_limit_management_response(devices, management_token, now_text),
        LoginOutcome::Authenticated {
            user,
            subscription,
            token,
            session_id,
        } => login_success_response(user, subscription, token, session_id),
    }
}

pub(super) fn tv_login_response(outcome: TvLoginOutcome) -> Response {
    match outcome {
        TvLoginOutcome::UserNotFound => Json(json!({ "status": "user_not_found" })).into_response(),
        TvLoginOutcome::DeviceLimitReached { devices } => tv_device_limit_response(devices),
        TvLoginOutcome::AccountInactive => Json(json!({ "status": false, "message": "Login failed." })).into_response(),
        TvLoginOutcome::WritesNotConfigured => error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The customer authentication write database is not configured.",
        ),
        TvLoginOutcome::Authenticated {
            user,
            subscription,
            token,
            session_id,
        } => login_success_response(user, subscription, token, session_id),
    }
}

fn login_success_response(
    user: LoginUser,
    subscription: Option<LoginSubscription>,
    token: String,
    session_id: String,
) -> Response {
    let data = login_user_payload(user, subscription, token, session_id);
    Json(json!({ "status": true, "data": data, "message": "User login successfully." })).into_response()
}

fn login_user_payload(
    user: LoginUser,
    subscription: Option<LoginSubscription>,
    token: String,
    session_id: String,
) -> Value {
    let plan_details = if user.is_subscribe.unwrap_or(0) == 1 {
        subscription.map(login_subscription_item)
    } else {
        None
    };
    let first_name = user.first_name.unwrap_or_default();
    let last_name = user.last_name.unwrap_or_default();
    json!({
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
    })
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

fn device_limit_management_response(
    devices: Vec<LoginDeviceRecord>,
    management_token: String,
    now_text: String,
) -> Response {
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
    (
        StatusCode::NOT_ACCEPTABLE,
        Json(json!({
            "error": "Device limit reached.",
            "other_device": other_devices,
            "device_management_token": management_token,
        })),
    )
        .into_response()
}

fn tv_device_limit_response(devices: Vec<TvDeviceRecord>) -> Response {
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
    (
        StatusCode::NOT_ACCEPTABLE,
        Json(json!({
            "status": true,
            "status_code": 406,
            "message": "Your device limit has been reached.",
            "other_device": other_devices,
        })),
    )
        .into_response()
}

fn date_part(value: &str) -> String {
    value.split_once(' ').map_or(value, |(date, _)| date).to_owned()
}

#[cfg(test)]
mod tests {
    use super::{date_part, login_user_payload};
    use crate::modules::authentication::models::{LoginSubscription, LoginUser};

    fn sample_user(is_subscribe: Option<i64>) -> LoginUser {
        LoginUser {
            id: 7,
            first_name: Some("Amina".into()),
            last_name: Some("Noor".into()),
            email: Some("amina@example.org".into()),
            mobile: Some("+8801711000000".into()),
            login_type: Some("email".into()),
            gender: Some("female".into()),
            date_of_birth: Some("1995-04-12 00:00:00".into()),
            email_verified_at: None,
            is_banned: Some(0),
            is_subscribe,
            is_parental_lock_enable: Some(0),
            status: Some(1),
            last_notification_seen: None,
            created_at: None,
            updated_at: None,
            deleted_at: None,
            file_url: None,
            country_code: Some("880".into()),
            address: None,
            user_type: None,
            password_hash: None,
        }
    }

    fn sample_subscription() -> LoginSubscription {
        LoginSubscription {
            id: 99,
            plan_id: Some(3),
            user_id: Some(7),
            start_date: None,
            end_date: None,
            status: Some("active".into()),
            amount: Some(9.99),
            discount_percentage: None,
            tax_amount: None,
            total_amount: Some(9.99),
            name: Some("Premium".into()),
            identifier: Some("premium".into()),
            r#type: Some("monthly".into()),
            duration: Some(1),
            level: Some(2),
            plan_type: Some(r#"[{"slug":"device-limit","limit":4}]"#.into()),
            payment_id: Some(5),
            device_id: None,
            coupon_discount: None,
            is_trial: Some(0),
            is_manual: Some(0),
            cancel_at_period_end: Some(0),
            cancelled_at: None,
            cancellation_reason: None,
            created_at: None,
            updated_at: None,
        }
    }

    #[test]
    fn login_user_payload_formats_dob_and_includes_plan_details_only_when_subscribed() {
        assert_eq!(date_part("1995-04-12 00:00:00"), "1995-04-12");

        let subscribed = login_user_payload(
            sample_user(Some(1)),
            Some(sample_subscription()),
            "1|secret".into(),
            "sess-1".into(),
        );
        assert_eq!(subscribed["date_of_birth"], "1995-04-12");
        assert_eq!(subscribed["full_name"], "Amina Noor");
        assert_eq!(subscribed["user_type"], "user");
        assert_eq!(subscribed["api_token"], "1|secret");
        assert_eq!(subscribed["session_id"], "sess-1");
        assert_eq!(subscribed["plan_details"]["id"], 99);
        assert_eq!(subscribed["plan_details"]["plan_type"][0]["slug"], "device-limit");

        let unsubscribed = login_user_payload(
            sample_user(Some(0)),
            Some(sample_subscription()),
            "1|secret".into(),
            "sess-2".into(),
        );
        assert!(unsubscribed["plan_details"].is_null());
    }
}
