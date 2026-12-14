use laravel::axum::extract::Path;
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::modules::authentication::resolve_authenticated_customer;
use crate::modules::commerce::handlers::pay_per_view_verification;

#[derive(db::FromRow)]
struct PaymentStatusRecord {
    provider_reference: String,
    purchase_type: String,
    purchase_id: i64,
    amount_minor: i64,
    currency: String,
    fulfilled_at: Option<String>,
    risk_level: Option<i64>,
    bank_tran_id: Option<String>,
    gateway_metadata: Option<String>,
}

/// Read the authenticated customer's SSLCOMMERZ transaction state.
///
/// Provider verification and fulfillment are driven by the server callback/IPN
/// and the explicit payment-verification routes; this endpoint never trusts
/// provider state supplied by the browser.
pub async fn show(Path(tran_id): Path<String>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let tran_id = tran_id.trim();
    if tran_id.is_empty() || tran_id.chars().count() > 191 {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The transaction id is invalid.",
        ));
    }
    let payment: Option<PaymentStatusRecord> = db::table("verified_payments")
        .select([
            "provider_reference",
            "purchase_type",
            "purchase_id",
            "amount_minor",
            "currency",
            "fulfilled_at",
            "risk_level",
            "bank_tran_id",
            "gateway_metadata",
        ])
        .filter(col("gateway").eq("sslcommerz"))
        .filter(col("provider_reference").eq(tran_id))
        .filter(col("user_id").eq(user_id))
        .first()
        .await?;
    let Some(mut payment) = payment else {
        return Ok(error(
            StatusCode::NOT_FOUND,
            "SSLCOMMERZ transaction record not found for this account.",
        ));
    };
    let metadata = payment
        .gateway_metadata
        .as_deref()
        .and_then(|raw| serde_json::from_str::<Value>(raw).ok())
        .unwrap_or_else(|| json!({}));
    let stored_status = metadata.get("status").and_then(Value::as_str).unwrap_or("pending");
    if payment.fulfilled_at.is_none()
        && matches!(stored_status, "initiated" | "pending" | "pending_verification")
    {
        // Match PHP's status endpoint behavior: revalidate a pending transaction
        // with SSLCOMMERZ, but still return the last saved state if the provider
        // is temporarily unavailable.
        let _ = pay_per_view_verification::reconcile_for_status(request, tran_id).await;
        payment = db::table("verified_payments")
            .select([
                "provider_reference",
                "purchase_type",
                "purchase_id",
                "amount_minor",
                "currency",
                "fulfilled_at",
                "risk_level",
                "bank_tran_id",
                "gateway_metadata",
            ])
            .filter(col("gateway").eq("sslcommerz"))
            .filter(col("provider_reference").eq(tran_id))
            .filter(col("user_id").eq(user_id))
            .first()
            .await?
            .unwrap_or(payment);
    }
    let metadata = payment
        .gateway_metadata
        .as_deref()
        .and_then(|raw| serde_json::from_str::<Value>(raw).ok())
        .unwrap_or_else(|| json!({}));
    let stored_status = metadata.get("status").and_then(Value::as_str).unwrap_or("pending");
    let fulfilled = payment.fulfilled_at.is_some();
    Ok(Json(json!({
        "data": {
            "tran_id": payment.provider_reference,
            "purchase_type": payment.purchase_type,
            "purchase_id": payment.purchase_id,
            "amount_minor": payment.amount_minor,
            "currency": payment.currency.to_ascii_uppercase(),
            "fulfilled": fulfilled,
            "fulfilled_at": payment.fulfilled_at,
            "risk_level": payment.risk_level,
            "bank_tran_id": payment.bank_tran_id,
            "status": if fulfilled { "paid" } else { stored_status },
        }
    }))
    .into_response())
}

fn error(status: StatusCode, message: &str) -> Response {
    let mut response = Json(json!({ "message": message })).into_response();
    *response.status_mut() = status;
    response
}
