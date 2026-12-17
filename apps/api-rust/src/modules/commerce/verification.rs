use super::{
    fulfillment::{FulfillmentOutcome, fulfill},
    payment_policy::{PaymentState, payment_state},
    payment_repository::{decode_metadata, find_payment, load_fulfilled_purchase, record_provider_state},
    sslcommerz::{fetch_provider_validation, normalize_provider_validation, resolve_transaction_credentials},
};
use serde_json::Value;

pub(super) enum Verification {
    Outcome(FulfillmentOutcome),
    ProviderFailure(&'static str),
    NotFound,
    Revoked,
    Review,
    MissingPurchase,
    Held,
    ProviderUnavailable,
    Changed,
    Unattempted,
    InvalidEvidence,
}

pub(super) async fn verify_payment(
    user_id: i64,
    purchase_type: &str,
    tran_id: &str,
    validation_id: Option<&str>,
) -> laravel::Result<Verification> {
    let payment = find_payment(user_id, purchase_type, tran_id).await?;
    let Some(payment) = payment else {
        return Ok(Verification::NotFound);
    };

    let metadata = decode_metadata(payment.gateway_metadata.as_deref());
    let state = payment_state(&metadata, payment.fulfilled_at.is_some());
    if state == PaymentState::Revoked {
        return Ok(Verification::Revoked);
    }
    if matches!(state, PaymentState::Rejected | PaymentState::Held) {
        return Ok(Verification::Review);
    }
    if state == PaymentState::Fulfilled {
        let Some(fulfillment) = load_fulfilled_purchase(purchase_type, payment.fulfillment_id, user_id).await? else {
            return Ok(Verification::MissingPurchase);
        };
        return Ok(Verification::Outcome(FulfillmentOutcome::Paid(fulfillment)));
    }
    if payment.risk_level.is_some_and(|level| level >= 1) {
        return Ok(Verification::Held);
    }

    let Some(sandbox) = metadata.get("sandbox").and_then(Value::as_bool) else {
        return Ok(Verification::ProviderUnavailable);
    };
    let Some(store_id) = metadata
        .get("store_id")
        .and_then(Value::as_str)
        .filter(|value| !value.trim().is_empty())
    else {
        return Ok(Verification::ProviderUnavailable);
    };
    let credentials = match resolve_transaction_credentials(sandbox, store_id).await {
        Ok(Some(credentials)) => credentials,
        Ok(None) | Err(_) => {
            return Ok(Verification::ProviderUnavailable);
        }
    };
    let effective_val_id = validation_id
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .or_else(|| {
            payment
                .val_id
                .as_deref()
                .map(str::trim)
                .filter(|value| !value.is_empty())
        });
    let validation_result = match fetch_provider_validation(tran_id, effective_val_id, sandbox, &credentials).await {
        Ok(result) => result,
        Err(_) => {
            return Ok(Verification::ProviderUnavailable);
        }
    };
    let Some(validation) = normalize_provider_validation(validation_result, tran_id, effective_val_id) else {
        return Ok(Verification::ProviderUnavailable);
    };

    if validation.status == "UNATTEMPTED" {
        if !record_provider_state(
            payment.id,
            user_id,
            "pending",
            Some("SSLCOMMERZ checkout has not been attempted yet."),
            None,
        )
        .await?
        {
            return Ok(Verification::Changed);
        }
        return Ok(Verification::Unattempted);
    }
    if matches!(validation.status.as_str(), "FAILED" | "CANCELLED" | "EXPIRED") {
        let state = if validation.status == "CANCELLED" {
            "cancelled"
        } else {
            "failed"
        };
        if !record_provider_state(
            payment.id,
            user_id,
            state,
            validation.error.as_deref(),
            Some("failure_reason"),
        )
        .await?
        {
            return Ok(Verification::Changed);
        }
        return Ok(Verification::ProviderFailure(state));
    }
    if !matches!(validation.status.as_str(), "VALID" | "VALIDATED")
        || validation
            .currency
            .as_deref()
            .is_none_or(|currency| !currency.eq_ignore_ascii_case(&payment.currency))
        || validation.amount_minor != Some(payment.amount_minor)
    {
        return Ok(Verification::InvalidEvidence);
    }

    let outcome = fulfill(&payment, validation, tran_id, store_id, sandbox).await?;
    Ok(Verification::Outcome(outcome))
}
