use argon2::password_hash::PasswordVerifier;
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::mail::{self, Message};
use laravel::prelude::*;
use laravel::validation::ValidRequest;
use rand::Rng;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::resolve_customer_viewer;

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
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    #[derive(db::FromRow)]
    struct OtpRecipient {
        email: Option<String>,
        first_name: Option<String>,
        last_name: Option<String>,
    }

    let recipient: Option<OtpRecipient> = db::table("users")
        .select(["email", "first_name", "last_name"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(recipient) =
        recipient.filter(|recipient| recipient.email.as_deref().is_some_and(|email| !email.trim().is_empty()))
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Something went wrong please try again.!",
        ));
    };

    let otp = rand::rng().random_range(1000..=9999).to_string();
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let updated = db::table("users")
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .update(db::values! { otp: otp.as_str(), updated_at: now })
        .await?;
    if updated == 0 {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Something went wrong please try again.!",
        ));
    }

    let recipient_name = [recipient.first_name.as_deref(), recipient.last_name.as_deref()]
        .into_iter()
        .flatten()
        .filter(|part| !part.trim().is_empty())
        .collect::<Vec<_>>()
        .join(" ");
    let body = format!(
        "Hello {recipient_name},\n\nChange Your Pin OTP is : {otp}\n\nIf you did not request this code, you can ignore this email."
    );
    mail::to(recipient.email.as_deref().unwrap_or_default())
        .send(Message::new().subject("Change Your Pin OTP").text(body))
        .await?;

    Ok(Json(json!({
        "status": true,
        "data": null,
        "message": "OTP sent successfully",
    }))
    .into_response())
}

#[derive(db::FromRow)]
struct PinRecord {
    pin_hash: Option<String>,
    pin: Option<String>,
    otp: Option<String>,
    is_parental_lock_enable: Option<i64>,
}

/// Verify the authenticated customer's parental PIN and upgrade legacy plaintext storage.
pub async fn verify_pin(input: ValidRequest<VerifyPinInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let Some(pin) = form.pin.as_ref().and_then(parse_pin) else {
        return Ok(validation_error("pin", "The PIN must contain exactly four digits."));
    };
    let account: Option<PinRecord> = db::table("users")
        .select(["pin_hash", "pin", "otp", "is_parental_lock_enable"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(account) = account else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Something went wrong please try again.",
        ));
    };
    let stored_pin = account.pin_hash.as_deref().or(account.pin.as_deref()).unwrap_or("");
    if stored_pin.is_empty() || !pin_matches(&pin, stored_pin) {
        return Ok(error_response(StatusCode::BAD_REQUEST, "Invalid Pin"));
    }

    if account.pin_hash.as_deref().unwrap_or("").is_empty() {
        if !write_connection_configured() {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "Customer API write database is not configured.",
            ));
        }
        let mut hash = bcrypt::hash(&pin, bcrypt::DEFAULT_COST)
            .map_err(|error| laravel::Error::msg(format!("Could not hash the verified parental PIN: {error}")))?;
        if let Some(rest) = hash.strip_prefix("$2b$") {
            hash = format!("$2y${rest}");
        }
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let upgraded = db::table("users")
            .filter(col("id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .filter(col("pin_hash").is_null() | col("pin_hash").eq(""))
            .filter(col("pin").eq(stored_pin))
            .update(db::values! { pin_hash: hash.as_str(), pin: Option::<String>::None, updated_at: now })
            .await?;
        if upgraded == 0 {
            return Ok(error_response(StatusCode::BAD_REQUEST, "Invalid Pin"));
        }
    }

    Ok(Json(json!({ "status": true, "message": "Pin verified successfully" })).into_response())
}

/// Verify and consume the authenticated customer's parental-control OTP.
pub async fn verify_otp(input: ValidRequest<VerifyOtpInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let Some(otp) = form.otp.as_ref().and_then(parse_pin) else {
        return Ok(validation_error("otp", "The OTP must contain exactly four digits."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let consumed = db::table("users")
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .filter(col("otp").eq(otp.as_str()))
        .update(db::values! { otp: Option::<String>::None, updated_at: now })
        .await?;
    if consumed == 0 {
        return Ok(Json(json!({ "status": false, "message": "Invalid OTP" })).into_response());
    }

    Ok(Json(json!({ "status": true, "message": "OTP verified successfully" })).into_response())
}

/// Set the authenticated customer's four-digit parental control PIN.
pub async fn change_pin(input: ValidRequest<ChangePinInput>) -> laravel::Result<Response> {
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
    let Some(pin) = form.pin.as_ref().and_then(parse_pin) else {
        return Ok(validation_error("pin", "The PIN must contain exactly four digits."));
    };
    let Some(confirm_pin) = form.confirm_pin.as_ref().and_then(parse_pin) else {
        return Ok(validation_error(
            "confirm_pin",
            "The confirmation PIN must contain exactly four digits.",
        ));
    };
    if pin != confirm_pin {
        return Ok(validation_error("confirm_pin", "The confirmation PIN does not match."));
    }

    let account: Option<PinRecord> = db::table("users")
        .select(["pin_hash", "pin", "otp", "is_parental_lock_enable"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(account) = account else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let stored_pin = account.pin_hash.as_deref().or(account.pin.as_deref()).unwrap_or("");
    if !stored_pin.is_empty() && pin_matches(&pin, stored_pin) {
        return Ok(error_response(
            StatusCode::BAD_REQUEST,
            "The new PIN must be different from the current PIN.",
        ));
    }
    let mut hash = match bcrypt::hash(&pin, bcrypt::DEFAULT_COST) {
        Ok(hash) => hash,
        Err(_) => {
            return Ok(error_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "The PIN could not be saved.",
            ));
        }
    };
    // PHP's configured bcrypt hasher emits the 2y prefix. Preserve that
    // portable representation so PHP and Rust can both verify the PIN.
    if let Some(rest) = hash.strip_prefix("$2b$") {
        hash = format!("$2y${rest}");
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let is_new_pin =
        account.pin_hash.as_deref().unwrap_or("").is_empty() && account.pin.as_deref().unwrap_or("").is_empty();
    db::table("users")
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .update(db::values! {
            pin_hash: hash.as_str(),
            pin: Option::<String>::None,
            is_parental_lock_enable: if is_new_pin { Some(1_i64) } else { account.is_parental_lock_enable },
            updated_at: now,
        })
        .await?;

    let message = if account.otp.as_deref().is_some_and(|otp| !otp.is_empty()) {
        "PIN changed successfully."
    } else {
        "PIN set successfully."
    };
    Ok(Json(json!({
        "status": true,
        "data": null,
        "message": message,
        "is_parental_lock_enable": if is_new_pin { 1 } else { account.is_parental_lock_enable.unwrap_or(0) },
    }))
    .into_response())
}

/// Enable or disable parental restrictions for the authenticated account.
pub async fn update_parental_lock(input: ValidRequest<ParentalLockInput>) -> laravel::Result<Response> {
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
    let Some(enabled) = form.is_parental_lock_enable.as_ref().and_then(parse_binary_flag) else {
        return Ok(validation_error(
            "is_parental_lock_enable",
            "The parental lock value must be 0 or 1.",
        ));
    };
    let account_exists = db::table("users")
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if account_exists == 0 {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("users")
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .update(db::values! {
            is_parental_lock_enable: enabled,
            updated_at: now,
        })
        .await?;
    let message = if enabled == 1 {
        "Parental lock enabled successfully."
    } else {
        "Parental lock disabled successfully."
    };
    Ok(Json(json!({ "status": true, "data": null, "message": message })).into_response())
}

fn parse_pin(value: &Value) -> Option<String> {
    let pin = match value {
        Value::String(value) => value.clone(),
        Value::Array(values) => values
            .iter()
            .map(|value| match value {
                Value::String(digit) if digit.len() == 1 && digit.as_bytes()[0].is_ascii_digit() => Some(digit.clone()),
                Value::Number(digit) if (0..=9).contains(&digit.as_i64().unwrap_or(-1)) => Some(digit.to_string()),
                _ => None,
            })
            .collect::<Option<Vec<_>>>()?
            .concat(),
        _ => return None,
    };
    (pin.len() == 4 && pin.bytes().all(|byte| byte.is_ascii_digit())).then_some(pin)
}

fn parse_binary_flag(value: &Value) -> Option<i64> {
    match value {
        Value::Bool(false) => Some(0),
        Value::Bool(true) => Some(1),
        Value::Number(number) => match number.as_i64() {
            Some(0) => Some(0),
            Some(1) => Some(1),
            _ => None,
        },
        Value::String(value) => match value.trim() {
            "0" | "false" => Some(0),
            "1" | "true" => Some(1),
            _ => None,
        },
        _ => None,
    }
}

fn pin_matches(pin: &str, stored: &str) -> bool {
    if let Some(hash) = stored.strip_prefix("$2y$") {
        return bcrypt::verify(pin, &format!("$2b${hash}")).unwrap_or(false);
    }
    if stored.starts_with("$2a$") || stored.starts_with("$2b$") {
        return bcrypt::verify(pin, stored).unwrap_or(false);
    }
    if stored.starts_with("$argon2") {
        let Ok(hash) = argon2::password_hash::PasswordHash::new(stored) else {
            return false;
        };
        let algorithm = match hash.algorithm.as_str() {
            "argon2i" => argon2::Algorithm::Argon2i,
            "argon2id" => argon2::Algorithm::Argon2id,
            _ => return false,
        };
        let Ok(params) = argon2::Params::try_from(&hash) else {
            return false;
        };
        return argon2::Argon2::new(algorithm, argon2::Version::V0x13, params)
            .verify_password(pin.as_bytes(), &hash)
            .is_ok();
    }
    constant_time_equal(pin.as_bytes(), stored.as_bytes())
}

fn constant_time_equal(left: &[u8], right: &[u8]) -> bool {
    left.len() == right.len()
        && left
            .iter()
            .zip(right)
            .fold(0_u8, |diff, (left, right)| diff | (left ^ right))
            == 0
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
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

#[cfg(test)]
mod tests {
    use super::{parse_binary_flag, parse_pin, pin_matches};
    use serde_json::json;

    #[test]
    fn pin_accepts_mobile_string_and_digit_array_shapes() {
        assert_eq!(parse_pin(&json!("0042")).as_deref(), Some("0042"));
        assert_eq!(parse_pin(&json!([0, 0, 4, 2])).as_deref(), Some("0042"));
        assert_eq!(parse_pin(&json!(["0", "0", "4", "2"])).as_deref(), Some("0042"));
        assert!(parse_pin(&json!("42")).is_none());
        assert!(parse_pin(&json!("12a4")).is_none());
    }

    #[test]
    fn parental_lock_accepts_only_binary_values() {
        assert_eq!(parse_binary_flag(&json!(false)), Some(0));
        assert_eq!(parse_binary_flag(&json!("1")), Some(1));
        assert_eq!(parse_binary_flag(&json!(2)), None);
    }

    #[test]
    fn pin_verification_supports_plain_php_and_bcrypt_values() {
        assert!(pin_matches("1234", "1234"));
        let hash = bcrypt::hash("1234", bcrypt::DEFAULT_COST).unwrap();
        let php_hash = hash.replacen("$2b$", "$2y$", 1);
        assert!(pin_matches("1234", &php_hash));
        assert!(!pin_matches("1235", &php_hash));
    }
}
