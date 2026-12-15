use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::modules::authentication::resolve_authenticated_customer;
use crate::modules::commerce::{
    checkout_requests::SubscriptionCheckoutInput,
    checkout_service::{
        CheckoutError, SubscriptionCheckoutOutcome, process_subscription_checkout, write_database_configured,
    },
};

use super::subscription_pricing;

/// Create a native SSLCOMMERZ subscription checkout session or activate a
/// no-card trial/free subscription. The quote is always recalculated from the
/// shared subscription pricing rules.
pub async fn process(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_database_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let input: SubscriptionCheckoutInput = request.parse()?;
    let validated = match input.validate() {
        Ok(validated) => validated,
        Err(err) => return Ok(validation(err.field, err.message)),
    };

    let quote = match subscription_pricing::quote_for_checkout(
        &validated.plan_id,
        validated.coupon_code.as_deref(),
        validated.coupon_id,
        Some(user_id),
        &request,
    )
    .await?
    {
        Ok(quote) => quote,
        Err(response) => return Ok(response),
    };

    match process_subscription_checkout(user_id, validated, quote, &request).await? {
        Ok(SubscriptionCheckoutOutcome::TrialActivated {
            trial_days,
            subscription,
        }) => Ok(Json(json!({
            "status": true,
            "message": "Free trial activated successfully.",
            "data": {"success": true, "is_trial": true, "trial_days": trial_days, "subscription": subscription}
        }))
        .into_response()),
        Ok(SubscriptionCheckoutOutcome::FreeActivated { subscription }) => Ok(Json(json!({
            "status": true,
            "message": "Subscription activated successfully.",
            "data": {"success": true, "is_free": true, "subscription": subscription}
        }))
        .into_response()),
        Ok(SubscriptionCheckoutOutcome::SslcommerzInitiated(session)) => Ok(Json(json!({
            "status": true,
            "message": "SSLCOMMERZ checkout session created.",
            "data": {
                "gateway": "sslcommerz",
                "tran_id": session.tran_id,
                "sessionkey": session.sessionkey,
                "redirect_url": session.redirect_url
            }
        }))
        .into_response()),
        Err(CheckoutError::Validation(err)) => Ok(validation(err.field, err.message)),
        Err(CheckoutError::Http(status, message)) => Ok(error(status, &message)),
    }
}

fn validation(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({"status":false,"message":message,"errors":{field:[message]},"code":422})),
    )
        .into_response()
}

fn error(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({"status":false,"message":message}))).into_response()
}
