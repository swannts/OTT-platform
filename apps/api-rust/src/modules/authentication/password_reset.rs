use bcrypt::{DEFAULT_COST, hash};
use laravel::config::Section;
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::mail::{self, Message};
use laravel::prelude::*;
use laravel::str;
use serde_json::json;

use crate::config::password_reset::PasswordReset as PasswordResetConfig;

#[laravel::input]
#[derive(Default)]
struct ForgotPasswordInput {
    email: Option<String>,
}

#[derive(db::FromRow)]
struct ResetUser {
    email: String,
    login_type: Option<String>,
}

/// Send a PHP-compatible password reset link to an eligible customer.
pub async fn send_link(config: Section<PasswordResetConfig>, request: Request) -> laravel::Result<Response> {
    let input: ForgotPasswordInput = request.parse()?;
    let Some(email) = input
        .email
        .as_deref()
        .map(str::trim)
        .filter(|value| value.len() <= 191 && valid_email(value))
    else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email field is required and must be a valid email address.",
        ));
    };
    if !writes_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let user: Option<ResetUser> = db::table("users")
        .select(["email", "login_type"])
        .filter(col("email").eq(email))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(user) = user else {
        return Ok(error(
            StatusCode::NOT_FOUND,
            "This email is not registered. Please check your email address.",
        ));
    };
    if matches!(user.login_type.as_deref(), Some("otp" | "google")) {
        return Ok(error(
            StatusCode::NOT_FOUND,
            "This user does not have permission to change the password.",
        ));
    }

    let now = laravel::now();
    let now_text = now.format("%Y-%m-%d %H:%M:%S").to_string();
    let throttle_before = now
        .checked_sub(laravel::time::SignedDuration::from_secs(60))
        .map_err(|error| {
            laravel::Error::msg(format!(
                "Password reset throttle window could not be calculated: {error}"
            ))
        })?
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    let recently_created = db::table("password_resets")
        .filter(col("email").eq(&user.email))
        .filter(col("created_at").ge(&throttle_before))
        .exists()
        .await?;
    if recently_created {
        return Ok(error(StatusCode::BAD_REQUEST, "Please wait before retrying."));
    }

    let plain_token = str::random(64);
    let token_hash = hash(&plain_token, DEFAULT_COST)
        .map_err(|error| laravel::Error::msg(format!("Password reset token could not be hashed: {error}")))?
        .replacen("$2b$", "$2y$", 1);
    db::transaction(async |_| {
        db::table("password_resets")
            .filter(col("email").eq(&user.email))
            .delete()
            .await?;
        db::table("password_resets")
            .insert(db::values! {
                email: user.email.clone(),
                token: token_hash,
                created_at: now_text.clone(),
            })
            .await?;
        Ok(())
    })
    .await?;

    let base_url = config
        .base_url
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .map(str::to_owned)
        .or_else(|| {
            ["APP_URL", "FRONTEND_URL"].into_iter().find_map(|name| {
                std::env::var(name)
                    .ok()
                    .map(|value| value.trim().to_owned())
                    .filter(|value| !value.is_empty())
            })
        })
        .unwrap_or_default();
    let base_url = base_url.trim_end_matches('/');
    let url = format!(
        "{base_url}/admin/reset-password/{}?email={}",
        plain_token,
        encode_query_value(&user.email)
    );
    let body = format!(
        "You are receiving this email because we received a password reset request for your account.\n\nReset your password: {url}\n\nThis password reset link will expire in 60 minutes.\n\nIf you did not request a password reset, no further action is required."
    );
    mail::to(user.email.as_str())
        .send(Message::new().subject("Reset Password Notification Email").text(body))
        .await?;

    Ok(Json(json!({
        "status": true,
        "data": null,
        "message": "We have emailed your password reset link!",
    }))
    .into_response())
}

fn valid_email(email: &str) -> bool {
    let Some((local, domain)) = email.split_once('@') else {
        return false;
    };
    !local.is_empty()
        && !domain.is_empty()
        && !email.chars().any(char::is_whitespace)
        && domain.contains('.')
        && !domain.starts_with('.')
        && !domain.ends_with('.')
}

fn encode_query_value(value: &str) -> String {
    let mut encoded = String::with_capacity(value.len());
    for byte in value.bytes() {
        if byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_' | b'.' | b'~') {
            encoded.push(byte as char);
        } else {
            encoded.push_str(&format!("%{byte:02X}"));
        }
    }
    encoded
}

fn writes_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

fn error(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({"status":false,"message":message,"code":status.as_u16()})),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{encode_query_value, valid_email};

    #[test]
    fn accepts_common_email_addresses_and_rejects_malformed_values() {
        assert!(valid_email("user+tag@example.com"));
        assert!(!valid_email("userexample.com"));
        assert!(!valid_email("user@localhost"));
        assert!(!valid_email("user @example.com"));
    }

    #[test]
    fn reset_link_query_encodes_reserved_email_characters() {
        assert_eq!(encode_query_value("user+tag@example.com"), "user%2Btag%40example.com");
    }
}
