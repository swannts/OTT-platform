use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::modules::authentication::resolve_authenticated_customer;

use crate::modules::commerce::{
    fulfillment::FulfillmentOutcome,
    payment_repository::purchase_kind,
    resources::verified_purchase,
    verification::{Verification, verify_payment},
};

// Preserve callers that import these operations through the existing module.
pub(super) use crate::modules::commerce::{
    payment_repository::VerifiedPaymentRecord, resources::add_subscription_resource_fields,
    subscription_service::fulfill_subscription,
};

#[laravel::input]
#[derive(Default)]
struct VerifyInput {
    gateway: Option<String>,
    tran_id: Option<String>,
    val_id: Option<String>,
}

/// Server-verify SSLCOMMERZ evidence and fulfill a PPV transaction atomically.
/// Provider-reported status and client-supplied amounts are never trusted.
pub async fn verify(request: Request) -> laravel::Result<Response> {
    verify_for_purchase(request, "pay_per_view", None, None).await
}

/// Verify and fulfill a subscription transaction using the same provider
/// evidence checks as PPV, while applying subscription-specific entitlement rules.
pub async fn verify_subscription(request: Request) -> laravel::Result<Response> {
    verify_for_purchase(request, "subscription", None, None).await
}

/// Reconcile a pending SSLCOMMERZ transaction for the authenticated status
/// endpoint. Provider/network failures are returned as a non-fatal result by
/// the caller so it can still report the last persisted transaction state.
pub async fn reconcile_for_status(request: Request, tran_id: &str) -> laravel::Result<()> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(());
    };
    let Some(kind) = purchase_kind(user_id, tran_id).await? else {
        return Ok(());
    };
    let purchase_type = kind.as_str();
    if !matches!(purchase_type, "subscription" | "pay_per_view") {
        return Ok(());
    }
    let input = VerifyInput {
        gateway: Some("sslcommerz".into()),
        tran_id: Some(tran_id.to_owned()),
        val_id: None,
    };
    let _ = verify_for_purchase(request, purchase_type, Some(input), Some(user_id)).await?;
    Ok(())
}

async fn verify_for_purchase(
    request: Request,
    purchase_type: &str,
    input_override: Option<VerifyInput>,
    authenticated_user: Option<i64>,
) -> laravel::Result<Response> {
    let user_id = if let Some(user_id) = authenticated_user {
        user_id
    } else if let Some(user_id) = resolve_authenticated_customer(&request).await? {
        user_id
    } else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: VerifyInput = match input_override {
        Some(input) => input,
        None => request.parse()?,
    };
    let Some(gateway) = input.gateway.as_deref() else {
        return Ok(validation("gateway", "The gateway field is required."));
    };
    if gateway != "sslcommerz" {
        return Ok(validation("gateway", "The selected gateway is invalid."));
    }
    let Some(tran_id) = input
        .tran_id
        .as_deref()
        .map(str::trim)
        .filter(|id| !id.is_empty() && id.chars().count() <= 191)
    else {
        return Ok(validation(
            "tran_id",
            "The transaction id is required and may not exceed 191 characters.",
        ));
    };
    if input.val_id.as_deref().is_some_and(|value| value.chars().count() > 191) {
        return Ok(validation("val_id", "The validation id may not exceed 191 characters."));
    }

    let decision = verify_payment(user_id, purchase_type, tran_id, input.val_id.as_deref()).await?;
    let outcome = match decision {
        Verification::Outcome(outcome) => outcome,
        Verification::ProviderFailure(state) => {
            return Ok(error(
                StatusCode::BAD_REQUEST,
                &format!("SSLCOMMERZ reported transaction {state}."),
            ));
        }
        Verification::NotFound => {
            return Ok(error(
                StatusCode::NOT_FOUND,
                "SSLCOMMERZ transaction record not found for this account.",
            ));
        }
        Verification::Revoked => return Ok(error(StatusCode::CONFLICT, "The payment has been refunded or revoked.")),
        Verification::Review => {
            return Ok(error(
                StatusCode::CONFLICT,
                "Payment requires authorized administrative resolution.",
            ));
        }
        Verification::MissingPurchase => {
            return Ok(error(
                StatusCode::NOT_FOUND,
                "The fulfilled purchase could not be found.",
            ));
        }
        Verification::Held => return Ok(error(StatusCode::CONFLICT, "Payment is held for risk verification.")),
        Verification::ProviderUnavailable => {
            return Ok(error(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Payment verification failed. Please contact support if you were charged.",
            ));
        }
        Verification::Changed => {
            return Ok(error(
                StatusCode::CONFLICT,
                "Payment transaction state changed during verification.",
            ));
        }
        Verification::Unattempted => {
            return Ok(error(
                StatusCode::BAD_REQUEST,
                "SSLCOMMERZ checkout has not been attempted yet.",
            ));
        }
        Verification::InvalidEvidence => {
            return Ok(error(
                StatusCode::BAD_REQUEST,
                "SSLCOMMERZ payment has not been validated.",
            ));
        }
    };
    match outcome {
        FulfillmentOutcome::Paid(fulfillment) => {
            Ok(Json(verified_purchase(purchase_type, fulfillment)).into_response())
        }
        FulfillmentOutcome::Held => Ok(error(StatusCode::CONFLICT, "Payment is held for risk verification.")),
        FulfillmentOutcome::Failed => Ok(error(
            StatusCode::BAD_REQUEST,
            "SSLCOMMERZ transaction is no longer eligible for fulfillment.",
        )),
        FulfillmentOutcome::Refused => Ok(error(
            StatusCode::CONFLICT,
            "Payment transaction state changed during verification.",
        )),
        FulfillmentOutcome::MissingContent => Ok(error(
            StatusCode::NOT_FOUND,
            "The content associated with the verified payment no longer exists.",
        )),
        FulfillmentOutcome::MissingPlan => Ok(error(
            StatusCode::NOT_FOUND,
            "The subscription plan associated with this payment is no longer active.",
        )),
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
