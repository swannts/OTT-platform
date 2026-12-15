use laravel::http::StatusCode;
use serde_json::Value;

#[laravel::input]
#[derive(Default)]
pub(super) struct LoginInput {
    pub email: Option<String>,
    pub password: Option<String>,
    pub device_name: Option<String>,
    pub platform: Option<String>,
    #[allow(dead_code)]
    pub is_ajax: Option<Value>,
}

#[laravel::input]
#[derive(Default)]
pub(super) struct RegisterInput {
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub username: Option<String>,
    #[allow(dead_code)]
    pub name: Option<String>,
    pub email: Option<String>,
    pub mobile: Option<String>,
    pub password: Option<String>,
    pub country_code: Option<String>,
    pub address: Option<String>,
    pub date_of_birth: Option<String>,
    pub login_type: Option<String>,
    pub gender: Option<String>,
    pub is_ajax: Option<Value>,
    pub device_name: Option<String>,
    pub platform: Option<String>,
}

#[laravel::input]
#[derive(Default)]
pub(super) struct CheckMobileInput {
    pub mobile: Option<String>,
}

#[laravel::input]
#[derive(Default)]
pub(super) struct ChangePasswordInput {
    pub old_password: Option<String>,
    pub new_password: Option<String>,
    pub device_name: Option<String>,
    pub platform: Option<String>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) struct ValidationError {
    pub status: StatusCode,
    pub message: &'static str,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub(super) struct ValidatedLogin {
    pub email: String,
    pub password: String,
    pub device_name: String,
    pub platform: String,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub(super) struct ValidatedRegister {
    pub first_name: String,
    pub last_name: String,
    pub full_name: String,
    pub username: Option<String>,
    pub email: String,
    pub mobile: String,
    pub password: String,
    pub country_code: Option<String>,
    pub address: Option<String>,
    pub date_of_birth: Option<String>,
    pub login_type: Option<String>,
    pub gender: Option<String>,
    pub device_name: String,
    pub platform: String,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub(super) struct ValidatedChangePassword {
    pub old_password: String,
    pub new_password: String,
    pub device_name: String,
    pub platform: String,
}

impl CheckMobileInput {
    pub(super) fn validate(self) -> Option<String> {
        self.mobile
            .as_deref()
            .map(str::trim)
            .filter(|value| !value.is_empty())
            .map(str::to_owned)
    }
}

impl LoginInput {
    pub(super) fn validate(self) -> Result<ValidatedLogin, ValidationError> {
        let Some(email) = self
            .email
            .as_deref()
            .map(str::trim)
            .filter(|value| !value.is_empty() && value.len() <= 191 && value.contains('@'))
            .map(str::to_owned)
        else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The email field is required and must be valid.",
            });
        };
        let Some(password) = self
            .password
            .as_deref()
            .filter(|value| !value.is_empty() && value.len() <= 1024)
            .map(str::to_owned)
        else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The password field is required.",
            });
        };

        Ok(ValidatedLogin {
            email,
            password,
            device_name: normalize_device_name(self.device_name),
            platform: normalize_platform(self.platform),
        })
    }
}

impl RegisterInput {
    pub(super) fn validate(self) -> Result<ValidatedRegister, ValidationError> {
        let Some(first_name) = required_text(self.first_name.as_deref(), 191).map(str::to_owned) else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The first name field is required.",
            });
        };
        let Some(last_name) = required_text(self.last_name.as_deref(), 191).map(str::to_owned) else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The last name field is required.",
            });
        };
        let Some(email) = self
            .email
            .as_deref()
            .map(str::trim)
            .filter(|email| email.len() <= 191 && valid_email(email))
            .map(str::to_owned)
        else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The email field must be a valid email address.",
            });
        };
        let Some(mut mobile) = required_text(self.mobile.as_deref(), 255).map(str::to_owned) else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The mobile field is required.",
            });
        };
        let Some(password) = self
            .password
            .as_deref()
            .filter(|password| valid_registration_password(password))
            .map(str::to_owned)
        else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The password must be at least 8 characters and contain letters and numbers.",
            });
        };

        if is_ajax(&self.is_ajax)
            && let Some(country_code) = self.country_code.as_deref().filter(|value| !value.trim().is_empty())
        {
            mobile = format!("+{}{}", country_code.trim(), mobile);
        }

        let full_name = format!("{first_name} {last_name}");
        let username = self
            .username
            .as_deref()
            .map(str::trim)
            .filter(|value| !value.is_empty())
            .map(str::to_owned);

        Ok(ValidatedRegister {
            first_name,
            last_name,
            full_name,
            username,
            email,
            mobile,
            password,
            country_code: optional_non_empty(self.country_code),
            address: optional_non_empty(self.address),
            date_of_birth: optional_non_empty(self.date_of_birth),
            login_type: optional_non_empty(self.login_type),
            gender: optional_non_empty(self.gender),
            device_name: normalize_device_name(self.device_name),
            platform: normalize_platform(self.platform),
        })
    }
}

impl ChangePasswordInput {
    pub(super) fn validate(self) -> Result<ValidatedChangePassword, ValidationError> {
        let Some(old_password) = self
            .old_password
            .as_deref()
            .filter(|value| !value.is_empty())
            .map(str::to_owned)
        else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The old password field is required.",
            });
        };
        let Some(new_password) = self
            .new_password
            .as_deref()
            .filter(|value| value.chars().count() >= 8 && value.len() <= 72)
            .map(str::to_owned)
        else {
            return Err(ValidationError {
                status: StatusCode::UNPROCESSABLE_ENTITY,
                message: "The new password must be at least 8 characters.",
            });
        };
        if old_password == new_password {
            return Err(ValidationError {
                status: StatusCode::BAD_REQUEST,
                message: "The new password must be different from the current password.",
            });
        }

        Ok(ValidatedChangePassword {
            old_password,
            new_password,
            device_name: normalize_device_name(self.device_name),
            platform: normalize_platform(self.platform),
        })
    }
}

fn normalize_device_name(value: Option<String>) -> String {
    value
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "OTT device".to_owned())
}

fn normalize_platform(value: Option<String>) -> String {
    value
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "unknown".to_owned())
}

fn optional_non_empty(value: Option<String>) -> Option<String> {
    value.filter(|value| !value.trim().is_empty())
}

pub(super) fn required_text(value: Option<&str>, maximum_length: usize) -> Option<&str> {
    value
        .map(str::trim)
        .filter(|value| !value.is_empty() && value.chars().count() <= maximum_length)
}

pub(super) fn valid_email(value: &str) -> bool {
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

pub(super) fn valid_registration_password(value: &str) -> bool {
    value.chars().count() >= 8
        && value.len() <= 72
        && value.chars().any(char::is_alphabetic)
        && value.chars().any(char::is_numeric)
}

pub(super) fn is_ajax(value: &Option<Value>) -> bool {
    match value {
        Some(Value::Bool(value)) => *value,
        Some(Value::Number(value)) => value.as_i64() == Some(1),
        Some(Value::String(value)) => value == "1",
        _ => false,
    }
}

#[cfg(test)]
mod tests {
    use laravel::http::StatusCode;
    use serde_json::json;

    use super::{
        ChangePasswordInput, CheckMobileInput, LoginInput, RegisterInput, is_ajax, required_text, valid_email,
        valid_registration_password,
    };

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
    fn register_input_prefixes_mobile_with_country_code_when_ajax() {
        let validated = RegisterInput {
            first_name: Some(" Amina ".into()),
            last_name: Some(" Noor ".into()),
            email: Some(" amina@example.org ".into()),
            mobile: Some("1711000000".into()),
            password: Some("ramadan2026".into()),
            country_code: Some(" 880 ".into()),
            is_ajax: Some(json!(1)),
            ..Default::default()
        }
        .validate()
        .expect("registration input should validate");

        assert_eq!(validated.first_name, "Amina");
        assert_eq!(validated.last_name, "Noor");
        assert_eq!(validated.full_name, "Amina Noor");
        assert_eq!(validated.email, "amina@example.org");
        assert_eq!(validated.mobile, "+8801711000000");
        assert_eq!(validated.device_name, "OTT device");
        assert_eq!(validated.platform, "unknown");
    }

    #[test]
    fn change_password_validation_rejects_matching_old_and_new_passwords() {
        let error = ChangePasswordInput {
            old_password: Some("password123".into()),
            new_password: Some("password123".into()),
            ..Default::default()
        }
        .validate()
        .expect_err("identical passwords must be rejected");

        assert_eq!(error.status, StatusCode::BAD_REQUEST);
    }

    #[test]
    fn login_and_mobile_check_validation_trim_and_reject_blank_values() {
        assert_eq!(
            CheckMobileInput {
                mobile: Some("   ".into()),
            }
            .validate(),
            None
        );
        assert_eq!(
            CheckMobileInput {
                mobile: Some(" +8801711000000 ".into()),
            }
            .validate(),
            Some("+8801711000000".into())
        );

        let err = LoginInput {
            email: Some("invalid-email".into()),
            password: Some("secret".into()),
            ..Default::default()
        }
        .validate()
        .expect_err("email without @ should fail");
        assert_eq!(err.status, StatusCode::UNPROCESSABLE_ENTITY);
    }
}
