use argon2::password_hash::PasswordVerifier;
use argon2::{Algorithm, Argon2, Params as ArgonParams, Version};
use laravel::db::{self, col};
use laravel::mail::{self, Message};
use laravel::prelude::Dates;
use rand::Rng;
use serde_json::Value;

#[derive(Debug)]
pub(crate) enum SecurityError {
    WriteDbUnavailable,
    Unauthenticated,
    Validation { field: &'static str, message: &'static str },
    Unprocessable(&'static str),
    BadRequest(&'static str),
    InvalidOtp,
    Internal(&'static str),
}

pub(crate) struct ChangePinOutcome {
    pub(crate) message: &'static str,
    pub(crate) is_parental_lock_enable: i64,
}

#[derive(db::FromRow)]
struct OtpRecipient {
    email: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
}

#[derive(db::FromRow)]
struct PinRecord {
    pin_hash: Option<String>,
    pin: Option<String>,
    otp: Option<String>,
    is_parental_lock_enable: Option<i64>,
}

#[derive(Default)]
pub(crate) struct SecurityService;

impl SecurityService {
    /// Generate and email a four-digit parental-control OTP for the authenticated customer.
    pub(crate) async fn send_otp(user_id: i64) -> laravel::Result<Result<(), SecurityError>> {
        if !write_connection_configured() {
            return Ok(Err(SecurityError::WriteDbUnavailable));
        }

        let recipient: Option<OtpRecipient> = db::table("users")
            .select(["email", "first_name", "last_name"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        let Some(recipient) =
            recipient.filter(|recipient| recipient.email.as_deref().is_some_and(|email| !email.trim().is_empty()))
        else {
            return Ok(Err(SecurityError::Unprocessable(
                "Something went wrong please try again.!",
            )));
        };

        let otp = rand::rng().random_range(1000..=9999).to_string();
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let updated = db::table("users")
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! { otp: otp.as_str(), updated_at: now })
            .await?;
        if updated == 0 {
            return Ok(Err(SecurityError::Unprocessable(
                "Something went wrong please try again.!",
            )));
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

        Ok(Ok(()))
    }

    /// Verify the customer's parental PIN and transparently upgrade legacy plaintext storage.
    pub(crate) async fn verify_pin(
        user_id: i64,
        raw_pin: Option<&Value>,
    ) -> laravel::Result<Result<(), SecurityError>> {
        let Some(pin) = raw_pin.and_then(parse_pin) else {
            return Ok(Err(SecurityError::Validation {
                field: "pin",
                message: "The PIN must contain exactly four digits.",
            }));
        };

        let account: Option<PinRecord> = db::table("users")
            .select(["pin_hash", "pin", "otp", "is_parental_lock_enable"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        let Some(account) = account else {
            return Ok(Err(SecurityError::Unprocessable(
                "Something went wrong please try again.",
            )));
        };

        let stored_pin = account.pin_hash.as_deref().or(account.pin.as_deref()).unwrap_or("");
        if stored_pin.is_empty() || !verify_pin_value(&pin, stored_pin) {
            return Ok(Err(SecurityError::BadRequest("Invalid Pin")));
        }

        if account.pin_hash.as_deref().unwrap_or("").is_empty() {
            if !write_connection_configured() {
                return Ok(Err(SecurityError::WriteDbUnavailable));
            }
            let hash = hash_pin_portable(&pin)
                .map_err(|error| laravel::Error::msg(format!("Could not hash the verified parental PIN: {error}")))?;
            let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
            let upgraded = db::table("users")
                .filter(col("id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .filter(col("pin_hash").is_null() | col("pin_hash").eq(""))
                .filter(col("pin").eq(stored_pin))
                .update(db::values! { pin_hash: hash.as_str(), pin: Option::<String>::None, updated_at: now })
                .await?;
            if upgraded == 0 {
                return Ok(Err(SecurityError::BadRequest("Invalid Pin")));
            }
        }

        Ok(Ok(()))
    }

    /// Atomically verify and consume the customer's parental-control OTP.
    pub(crate) async fn verify_otp(
        user_id: i64,
        raw_otp: Option<&Value>,
    ) -> laravel::Result<Result<(), SecurityError>> {
        let Some(otp) = raw_otp.and_then(parse_pin) else {
            return Ok(Err(SecurityError::Validation {
                field: "otp",
                message: "The OTP must contain exactly four digits.",
            }));
        };
        if !write_connection_configured() {
            return Ok(Err(SecurityError::WriteDbUnavailable));
        }

        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let consumed = db::table("users")
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .filter(col("otp").eq(otp.as_str()))
            .update(db::values! { otp: Option::<String>::None, updated_at: now })
            .await?;
        if consumed == 0 {
            return Ok(Err(SecurityError::InvalidOtp));
        }

        Ok(Ok(()))
    }

    /// Set or change the customer's four-digit parental control PIN.
    pub(crate) async fn change_pin(
        user_id: i64,
        raw_pin: Option<&Value>,
        raw_confirm_pin: Option<&Value>,
    ) -> laravel::Result<Result<ChangePinOutcome, SecurityError>> {
        if !write_connection_configured() {
            return Ok(Err(SecurityError::WriteDbUnavailable));
        }
        let Some(pin) = raw_pin.and_then(parse_pin) else {
            return Ok(Err(SecurityError::Validation {
                field: "pin",
                message: "The PIN must contain exactly four digits.",
            }));
        };
        let Some(confirm_pin) = raw_confirm_pin.and_then(parse_pin) else {
            return Ok(Err(SecurityError::Validation {
                field: "confirm_pin",
                message: "The confirmation PIN must contain exactly four digits.",
            }));
        };
        if pin != confirm_pin {
            return Ok(Err(SecurityError::Validation {
                field: "confirm_pin",
                message: "The confirmation PIN does not match.",
            }));
        }

        let account: Option<PinRecord> = db::table("users")
            .select(["pin_hash", "pin", "otp", "is_parental_lock_enable"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        let Some(account) = account else {
            return Ok(Err(SecurityError::Unauthenticated));
        };

        let stored_pin = account.pin_hash.as_deref().or(account.pin.as_deref()).unwrap_or("");
        if !stored_pin.is_empty() && verify_pin_value(&pin, stored_pin) {
            return Ok(Err(SecurityError::BadRequest(
                "The new PIN must be different from the current PIN.",
            )));
        }

        let Ok(hash) = hash_pin_portable(&pin) else {
            return Ok(Err(SecurityError::Internal("The PIN could not be saved.")));
        };

        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let is_new_pin =
            account.pin_hash.as_deref().unwrap_or("").is_empty() && account.pin.as_deref().unwrap_or("").is_empty();
        db::table("users")
            .filter(col("id").eq(user_id))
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
        let is_parental_lock_enable = if is_new_pin {
            1
        } else {
            account.is_parental_lock_enable.unwrap_or(0)
        };

        Ok(Ok(ChangePinOutcome {
            message,
            is_parental_lock_enable,
        }))
    }

    /// Enable or disable parental restrictions for the authenticated account.
    pub(crate) async fn update_parental_lock(
        user_id: i64,
        raw_enabled: Option<&Value>,
    ) -> laravel::Result<Result<bool, SecurityError>> {
        if !write_connection_configured() {
            return Ok(Err(SecurityError::WriteDbUnavailable));
        }
        let Some(enabled) = raw_enabled.and_then(parse_binary_flag) else {
            return Ok(Err(SecurityError::Validation {
                field: "is_parental_lock_enable",
                message: "The parental lock value must be 0 or 1.",
            }));
        };

        let account_exists = db::table("users")
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .count()
            .await?;
        if account_exists == 0 {
            return Ok(Err(SecurityError::Unauthenticated));
        }

        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        db::table("users")
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! {
                is_parental_lock_enable: enabled,
                updated_at: now,
            })
            .await?;

        Ok(Ok(enabled == 1))
    }
}

/// Hash a PIN using bcrypt with PHP's portable `$2y$` prefix so both PHP and Rust can verify it.
pub(crate) fn hash_pin_portable(pin: &str) -> Result<String, bcrypt::BcryptError> {
    let hash = bcrypt::hash(pin, bcrypt::DEFAULT_COST)?;
    if let Some(rest) = hash.strip_prefix("$2b$") {
        Ok(format!("$2y${rest}"))
    } else {
        Ok(hash)
    }
}

/// Verify a plaintext PIN against bcrypt (`$2a$`, `$2b$`, `$2x$`, `$2y$`), Argon2i/Argon2id,
/// or legacy plaintext storage using constant-time comparison.
pub(crate) fn verify_pin_value(pin: &str, stored: &str) -> bool {
    if pin.is_empty() || stored.is_empty() {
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

pub(crate) fn parse_pin(value: &Value) -> Option<String> {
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

pub(crate) fn parse_binary_flag(value: &Value) -> Option<i64> {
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

#[cfg(test)]
mod tests {
    use super::{hash_pin_portable, parse_binary_flag, parse_pin, verify_pin_value};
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
        assert!(verify_pin_value("1234", "1234"));
        assert!(!verify_pin_value("", ""));
        let hash = bcrypt::hash("1234", bcrypt::DEFAULT_COST).unwrap();
        let php_hash = hash.replacen("$2b$", "$2y$", 1);
        assert!(verify_pin_value("1234", &php_hash));
        assert!(!verify_pin_value("1235", &php_hash));
    }

    #[test]
    fn pin_verification_supports_argon2i_and_argon2id_hashes() {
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
            assert!(verify_pin_value("1234", &hash));
            assert!(!verify_pin_value("1235", &hash));
        }
    }

    #[test]
    fn portable_pin_hash_uses_php_compatible_prefix_and_verifies() {
        let hash = hash_pin_portable("4321").expect("hash succeeds");
        assert!(hash.starts_with("$2y$"));
        assert!(verify_pin_value("4321", &hash));
        assert!(!verify_pin_value("0000", &hash));
    }
}
