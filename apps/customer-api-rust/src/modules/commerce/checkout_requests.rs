use serde_json::Value;

use crate::modules::commerce::handlers::{commercial, subscription_pricing};

#[derive(Debug, Clone, PartialEq, Eq)]
pub(super) struct CheckoutValidationError {
    pub(super) field: &'static str,
    pub(super) message: &'static str,
}

impl CheckoutValidationError {
    pub(super) const fn new(field: &'static str, message: &'static str) -> Self {
        Self { field, message }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum CheckoutPaymentMethod {
    Sslcommerz,
    Free,
}

impl CheckoutPaymentMethod {
    pub(super) fn parse(raw: &str) -> Option<Self> {
        match raw.trim().to_ascii_lowercase().as_str() {
            "sslcommerz" => Some(Self::Sslcommerz),
            "free" => Some(Self::Free),
            _ => None,
        }
    }
}

#[laravel::input]
#[derive(Default)]
pub(super) struct SubscriptionCheckoutInput {
    pub(super) plan_id: Option<Value>,
    pub(super) payment_method: Option<String>,
    pub(super) coupon_code: Option<String>,
    pub(super) coupon_id: Option<Value>,
    pub(super) use_trial: Option<bool>,
    pub(super) enroll_trial_only: Option<bool>,
    pub(super) cus_phone: Option<String>,
}

#[derive(Debug, Clone)]
pub(super) struct ValidatedSubscriptionCheckout {
    pub(super) plan_id: String,
    pub(super) payment_method: String,
    pub(super) coupon_code: Option<String>,
    pub(super) coupon_id: Option<i64>,
    pub(super) use_trial: bool,
    pub(super) enroll_trial_only: bool,
    pub(super) cus_phone: Option<String>,
}

impl SubscriptionCheckoutInput {
    pub(super) fn validate(self) -> Result<ValidatedSubscriptionCheckout, CheckoutValidationError> {
        let raw_plan_id = self
            .plan_id
            .as_ref()
            .ok_or_else(|| CheckoutValidationError::new("plan_id", "The plan id field is required."))?;
        let plan_id = subscription_pricing::parse_plan_identifier(raw_plan_id)
            .ok_or_else(|| CheckoutValidationError::new("plan_id", "The selected plan id is invalid."))?;
        let coupon_id = match self.coupon_id.as_ref() {
            None | Some(Value::Null) => None,
            Some(Value::String(value)) if value.trim().is_empty() => None,
            Some(value) => Some(
                positive_integer(value)
                    .ok_or_else(|| CheckoutValidationError::new("coupon_id", "The coupon id must be an integer."))?,
            ),
        };
        Ok(ValidatedSubscriptionCheckout {
            plan_id,
            payment_method: self.payment_method.as_deref().unwrap_or("").trim().to_ascii_lowercase(),
            coupon_code: self.coupon_code,
            coupon_id,
            use_trial: self.use_trial.unwrap_or(true),
            enroll_trial_only: self.enroll_trial_only.unwrap_or(false),
            cus_phone: self.cus_phone,
        })
    }
}

#[laravel::input]
#[derive(Default)]
pub(super) struct PayPerViewCheckoutInput {
    pub(super) movie_id: Option<Value>,
    pub(super) r#type: Option<String>,
    pub(super) payment_method: Option<String>,
    pub(super) cus_phone: Option<String>,
}

#[derive(Debug, Clone)]
pub(super) struct ValidatedPayPerViewCheckout {
    pub(super) content_id: String,
    pub(super) content_type: &'static str,
    pub(super) payment_method: String,
    pub(super) cus_phone: Option<String>,
}

impl PayPerViewCheckoutInput {
    pub(super) fn validate(self) -> Result<ValidatedPayPerViewCheckout, CheckoutValidationError> {
        let raw_id = self
            .movie_id
            .as_ref()
            .ok_or_else(|| CheckoutValidationError::new("movie_id", "The movie id field is required."))?;
        let content_type = match self.r#type.as_deref() {
            Some("movie") => "movie",
            Some("tvshow") => "tvshow",
            Some("video") => "video",
            Some("episode") => "episode",
            _ => {
                return Err(CheckoutValidationError::new("type", "The selected type is invalid."));
            }
        };
        let content_id = commercial::parse_content_id(raw_id, content_type)
            .ok_or_else(|| CheckoutValidationError::new("movie_id", "The movie id must be a valid content ID."))?;
        Ok(ValidatedPayPerViewCheckout {
            content_id,
            content_type,
            payment_method: self.payment_method.as_deref().unwrap_or("").trim().to_ascii_lowercase(),
            cus_phone: self.cus_phone,
        })
    }
}

pub(super) fn normalize_bangladesh_phone(phone: &str) -> Option<String> {
    let digits: String = phone.chars().filter(char::is_ascii_digit).collect();
    let local = if let Some(rest) = digits.strip_prefix("880") {
        format!("0{rest}")
    } else if digits.starts_with('1') && digits.len() == 10 {
        format!("0{digits}")
    } else {
        digits
    };
    (local.len() == 11 && local.starts_with("01") && matches!(local.as_bytes()[2], b'3'..=b'9')).then_some(local)
}

pub(super) fn decimal_to_minor(amount: f64) -> Option<i64> {
    (amount.is_finite() && amount >= 0.0 && amount <= (i64::MAX as f64 / 100.0))
        .then(|| (amount * 100.0).round() as i64)
}

fn positive_integer(value: &Value) -> Option<i64> {
    let value = value.as_i64().or_else(|| value.as_str()?.trim().parse().ok())?;
    (value > 0).then_some(value)
}

#[cfg(test)]
mod tests {
    use super::{
        CheckoutPaymentMethod, CheckoutValidationError, PayPerViewCheckoutInput, SubscriptionCheckoutInput,
        decimal_to_minor, normalize_bangladesh_phone,
    };
    use serde_json::json;

    #[test]
    fn accepts_only_normalized_bangladesh_mobile_numbers() {
        assert_eq!(
            normalize_bangladesh_phone("+8801712345678").as_deref(),
            Some("01712345678")
        );
        assert_eq!(normalize_bangladesh_phone("1712345678").as_deref(), Some("01712345678"));
        assert!(normalize_bangladesh_phone("02012345678").is_none());
    }

    #[test]
    fn enforces_sslcommerz_and_free_web_payment_policy() {
        assert_eq!(
            CheckoutPaymentMethod::parse("SSLCOMMERZ"),
            Some(CheckoutPaymentMethod::Sslcommerz)
        );
        assert_eq!(
            CheckoutPaymentMethod::parse(" free "),
            Some(CheckoutPaymentMethod::Free)
        );
        assert_eq!(CheckoutPaymentMethod::parse("stripe"), None);
        assert_eq!(CheckoutPaymentMethod::parse(""), None);
    }

    #[test]
    fn validates_subscription_checkout_input() {
        let missing_plan = SubscriptionCheckoutInput::default().validate();
        assert_eq!(
            missing_plan.unwrap_err(),
            CheckoutValidationError::new("plan_id", "The plan id field is required.")
        );

        let bad_coupon = SubscriptionCheckoutInput {
            plan_id: Some(json!(5)),
            coupon_id: Some(json!("abc")),
            ..Default::default()
        }
        .validate();
        assert_eq!(
            bad_coupon.unwrap_err(),
            CheckoutValidationError::new("coupon_id", "The coupon id must be an integer.")
        );

        let valid = SubscriptionCheckoutInput {
            plan_id: Some(json!(5)),
            coupon_id: Some(json!("12")),
            payment_method: Some(" SSLCommerz ".into()),
            ..Default::default()
        }
        .validate()
        .expect("valid subscription input");
        assert_eq!(valid.plan_id, "5");
        assert_eq!(valid.coupon_id, Some(12));
        assert_eq!(valid.payment_method, "sslcommerz");
        assert!(valid.use_trial);
        assert!(!valid.enroll_trial_only);
    }

    #[test]
    fn validates_pay_per_view_checkout_input() {
        let missing_movie = PayPerViewCheckoutInput::default().validate();
        assert_eq!(
            missing_movie.unwrap_err(),
            CheckoutValidationError::new("movie_id", "The movie id field is required.")
        );

        let invalid_type = PayPerViewCheckoutInput {
            movie_id: Some(json!("123e4567-e89b-12d3-a456-426614174000")),
            r#type: Some("podcast".into()),
            ..Default::default()
        }
        .validate();
        assert_eq!(
            invalid_type.unwrap_err(),
            CheckoutValidationError::new("type", "The selected type is invalid.")
        );
    }

    #[test]
    fn converts_valid_decimal_amounts_to_minor_units() {
        assert_eq!(decimal_to_minor(199.99), Some(19999));
        assert_eq!(decimal_to_minor(0.0), Some(0));
        assert_eq!(decimal_to_minor(-1.0), None);
        assert_eq!(decimal_to_minor(f64::NAN), None);
    }
}
