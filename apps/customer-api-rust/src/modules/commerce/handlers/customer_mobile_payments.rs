use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::modules::authentication::resolve_authenticated_customer;

#[laravel::input]
#[derive(Default)]
struct CreatePaymentIntentInput {
    purchase_type: Option<Value>,
    plan_id: Option<Value>,
    movie_id: Option<Value>,
    r#type: Option<Value>,
    coupon_code: Option<Value>,
    coupon_id: Option<Value>,
}

#[laravel::input]
#[derive(Default)]
struct VerifyPaymentIntentInput {
    payment_intent_id: Option<Value>,
}

/// Preserve the PHP policy that native card payment intents are disabled;
/// customer purchases must use the configured Bangladesh SSLCOMMERZ checkout.
pub async fn create_intent(request: Request) -> laravel::Result<Response> {
    if resolve_authenticated_customer(&request).await?.is_none() {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    }
    let input: CreatePaymentIntentInput = request.parse()?;
    let Some(purchase_type) = input.purchase_type.as_ref().and_then(Value::as_str) else {
        return Ok(validation_error(
            "purchase_type",
            "The purchase type field is required.",
        ));
    };
    if !matches!(purchase_type, "subscription" | "pay_per_view") {
        return Ok(validation_error(
            "purchase_type",
            "The selected purchase type is invalid.",
        ));
    }
    if purchase_type == "subscription" && !valid_optional_positive_integer(input.plan_id.as_ref()) {
        return Ok(validation_error(
            "plan_id",
            "The plan id field is required and must be an integer.",
        ));
    }
    if purchase_type == "pay_per_view" {
        if !valid_optional_positive_integer(input.movie_id.as_ref()) {
            return Ok(validation_error(
                "movie_id",
                "The movie id field is required and must be an integer.",
            ));
        }
        let Some(kind) = input.r#type.as_ref().and_then(Value::as_str) else {
            return Ok(validation_error(
                "type",
                "The type field is required for a pay-per-view purchase.",
            ));
        };
        if !matches!(kind, "movie" | "tvshow" | "video" | "episode" | "season") {
            return Ok(validation_error("type", "The selected type is invalid."));
        }
    }
    if input
        .coupon_code
        .as_ref()
        .is_some_and(|value| !value.is_null() && !value.is_string())
    {
        return Ok(validation_error("coupon_code", "The coupon code must be a string."));
    }
    if input
        .coupon_id
        .as_ref()
        .is_some_and(|value| !value.is_null() && !valid_integer(value))
    {
        return Ok(validation_error("coupon_id", "The coupon id must be an integer."));
    }
    Ok(error_response(
        StatusCode::GONE,
        "Mobile payment checkout is unavailable. Complete purchases through the Bangladesh SSLCOMMERZ checkout.",
    ))
}

/// Preserve the PHP 410 response for Stripe PaymentIntent verification.
pub async fn verify_intent(request: Request) -> laravel::Result<Response> {
    if resolve_authenticated_customer(&request).await?.is_none() {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    }
    let input: VerifyPaymentIntentInput = request.parse()?;
    let Some(payment_intent_id) = input.payment_intent_id.as_ref().and_then(Value::as_str) else {
        return Ok(validation_error(
            "payment_intent_id",
            "The payment intent id field is required and must be a string.",
        ));
    };
    if payment_intent_id.chars().count() > 191 {
        return Ok(validation_error(
            "payment_intent_id",
            "The payment intent id may not be greater than 191 characters.",
        ));
    }
    Ok(error_response(
        StatusCode::GONE,
        "Mobile payment verification is disabled. Use the Bangladesh SSLCOMMERZ checkout for new purchases.",
    ))
}

fn valid_optional_positive_integer(value: Option<&Value>) -> bool {
    value
        .and_then(|value| value.as_i64().or_else(|| value.as_str()?.parse::<i64>().ok()))
        .is_some_and(|id| id > 0)
}

fn valid_integer(value: &Value) -> bool {
    value.as_i64().is_some() || value.as_str().is_some_and(|raw| raw.parse::<i64>().is_ok())
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] } })),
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
    use super::{valid_integer, valid_optional_positive_integer};
    use serde_json::json;

    #[test]
    fn payment_identifiers_must_be_positive_integers() {
        assert!(valid_optional_positive_integer(Some(&json!(7))));
        assert!(valid_optional_positive_integer(Some(&json!("7"))));
        assert!(!valid_optional_positive_integer(Some(&json!(0))));
        assert!(!valid_optional_positive_integer(Some(&json!("abc"))));
        assert!(!valid_optional_positive_integer(None));
        assert!(valid_integer(&json!(0)));
        assert!(valid_integer(&json!(-3)));
    }
}
