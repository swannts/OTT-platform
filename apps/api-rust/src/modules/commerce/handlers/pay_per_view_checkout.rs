use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::modules::authentication::resolve_authenticated_customer;
use crate::modules::commerce::{
    checkout_requests::PayPerViewCheckoutInput,
    checkout_service::{
        CheckoutError, PayPerViewCheckoutOutcome, process_pay_per_view_checkout, write_database_configured,
    },
    handlers::commercial,
};

/// Create the Laravel-compatible PPV rental or initialize an SSLCOMMERZ session.
/// The amount is recalculated from catalog and tax data and is never accepted from clients.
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

    let input: PayPerViewCheckoutInput = request.parse()?;
    let validated = match input.validate() {
        Ok(validated) => validated,
        Err(err) => return Ok(validation(err.field, err.message)),
    };

    let Some(quote) = commercial::pay_per_view_quote(&validated.content_id, validated.content_type, &request).await?
    else {
        return Ok(error(StatusCode::NOT_FOUND, "Content not found."));
    };

    match process_pay_per_view_checkout(user_id, validated, quote).await? {
        Ok(PayPerViewCheckoutOutcome::FreeActivated { ppv }) => Ok(Json(json!({
            "status": true,
            "message": "Content rented successfully.",
            "data": {"success": true, "ppv": ppv}
        }))
        .into_response()),
        Ok(PayPerViewCheckoutOutcome::SslcommerzInitiated(session)) => Ok(Json(json!({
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
        Json(json!({"status":false,"message":message,"errors":{field:[message]}})),
    )
        .into_response()
}

fn error(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({"status":false,"message":message,"code":status.as_u16()})),
    )
        .into_response()
}
