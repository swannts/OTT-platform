use laravel::http::StatusCode;
use laravel::prelude::*;
use laravel::validation::ValidRequest;
use serde_json::{Value, json};

use crate::modules::authentication::resolve_customer_viewer;
use crate::modules::customer::security_service::{SecurityError, SecurityService};

#[laravel::input]
#[validate(anyone)]
pub struct ChangePinInput {
    pin: Option<Value>,
    confirm_pin: Option<Value>,
}

#[laravel::input]
#[validate(anyone)]
pub struct ParentalLockInput {
    is_parental_lock_enable: Option<Value>,
}

#[laravel::input]
#[validate(anyone)]
pub struct VerifyPinInput {
    pin: Option<Value>,
}

#[laravel::input]
#[validate(anyone)]
pub struct VerifyOtpInput {
    otp: Option<Value>,
}

/// Send a four-digit parental-control OTP to the authenticated account email.
/// The legacy mobile client still sends `user_id`; identity is always derived
/// from its Sanctum token instead.
pub async fn send_otp(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    match SecurityService::send_otp(viewer.user_id).await? {
        Ok(()) => Ok(Json(json!({
            "status": true,
            "data": null,
            "message": "OTP sent successfully",
        }))
        .into_response()),
        Err(error) => Ok(map_security_error(error)),
    }
}

/// Verify the authenticated customer's parental PIN and upgrade legacy plaintext storage.
pub async fn verify_pin(input: ValidRequest<VerifyPinInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    match SecurityService::verify_pin(viewer.user_id, form.pin.as_ref()).await? {
        Ok(()) => Ok(Json(json!({ "status": true, "message": "Pin verified successfully" })).into_response()),
        Err(error) => Ok(map_security_error(error)),
    }
}

/// Verify and consume the authenticated customer's parental-control OTP.
pub async fn verify_otp(input: ValidRequest<VerifyOtpInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    match SecurityService::verify_otp(viewer.user_id, form.otp.as_ref()).await? {
        Ok(()) => Ok(Json(json!({ "status": true, "message": "OTP verified successfully" })).into_response()),
        Err(error) => Ok(map_security_error(error)),
    }
}

/// Set the authenticated customer's four-digit parental control PIN.
pub async fn change_pin(input: ValidRequest<ChangePinInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    match SecurityService::change_pin(viewer.user_id, form.pin.as_ref(), form.confirm_pin.as_ref()).await? {
        Ok(outcome) => Ok(Json(json!({
            "status": true,
            "data": null,
            "message": outcome.message,
            "is_parental_lock_enable": outcome.is_parental_lock_enable,
        }))
        .into_response()),
        Err(error) => Ok(map_security_error(error)),
    }
}

/// Enable or disable parental restrictions for the authenticated account.
pub async fn update_parental_lock(input: ValidRequest<ParentalLockInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    match SecurityService::update_parental_lock(viewer.user_id, form.is_parental_lock_enable.as_ref()).await? {
        Ok(enabled) => {
            let message = if enabled {
                "Parental lock enabled successfully."
            } else {
                "Parental lock disabled successfully."
            };
            Ok(Json(json!({ "status": true, "data": null, "message": message })).into_response())
        }
        Err(error) => Ok(map_security_error(error)),
    }
}

fn map_security_error(error: SecurityError) -> Response {
    match error {
        SecurityError::WriteDbUnavailable => error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ),
        SecurityError::Unauthenticated => error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."),
        SecurityError::Validation { field, message } => validation_error(field, message),
        SecurityError::Unprocessable(message) => error_response(StatusCode::UNPROCESSABLE_ENTITY, message),
        SecurityError::BadRequest(message) => error_response(StatusCode::BAD_REQUEST, message),
        SecurityError::InvalidOtp => Json(json!({ "status": false, "message": "Invalid OTP" })).into_response(),
        SecurityError::Internal(message) => error_response(StatusCode::INTERNAL_SERVER_ERROR, message),
    }
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}
