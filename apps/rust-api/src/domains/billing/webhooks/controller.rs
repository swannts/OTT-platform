use axum::{
    extract::State,
    http::{header::AUTHORIZATION, HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::post,
    Json, Router,
};
use serde_json::json;

use crate::AppState;

use super::{
    models::{WebhookError, WebhookOutcome},
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/webhooks/stripe", post(stripe_webhook))
        .route("/api/webhooks/razorpay", post(razorpay_webhook))
        .route("/api/webhooks/paystack", post(paystack_webhook))
        .route("/api/webhooks/revenuecat", post(revenuecat_webhook))
}

fn outcome_response(result: Result<WebhookOutcome, WebhookError>) -> Response {
    match result {
        Ok(WebhookOutcome::Received) => {
            (StatusCode::OK, Json(json!({ "received": true }))).into_response()
        }
        Ok(WebhookOutcome::Duplicate) => (
            StatusCode::OK,
            Json(json!({ "received": true, "duplicate": true })),
        )
            .into_response(),
        Err(err) => {
            let (status, message) = match err {
                WebhookError::BadRequest(m) => (StatusCode::BAD_REQUEST, m),
                WebhookError::Unauthorized(m) => (StatusCode::UNAUTHORIZED, m),
                WebhookError::Conflict(m) => (StatusCode::CONFLICT, m),
                WebhookError::ServiceUnavailable(m) => (StatusCode::SERVICE_UNAVAILABLE, m),
                WebhookError::Internal(m) => (StatusCode::INTERNAL_SERVER_ERROR, m),
            };
            (
                status,
                Json(json!({
                    "status": false,
                    "message": message,
                })),
            )
                .into_response()
        }
    }
}

async fn stripe_webhook(
    State(state): State<AppState>,
    headers: HeaderMap,
    body: String,
) -> Response {
    let sig = headers
        .get("Stripe-Signature")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    outcome_response(service::handle_stripe_webhook(&state.pool, sig, &body).await)
}

async fn razorpay_webhook(
    State(state): State<AppState>,
    headers: HeaderMap,
    body: String,
) -> Response {
    let sig = headers
        .get("X-Razorpay-Signature")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    let event_id_header = headers
        .get("X-Razorpay-Event-Id")
        .and_then(|v| v.to_str().ok());
    outcome_response(
        service::handle_razorpay_webhook(&state.pool, sig, event_id_header, &body).await,
    )
}

async fn paystack_webhook(
    State(state): State<AppState>,
    headers: HeaderMap,
    body: String,
) -> Response {
    let sig = headers
        .get("x-paystack-signature")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    outcome_response(service::handle_paystack_webhook(&state.pool, sig, &body).await)
}

async fn revenuecat_webhook(
    State(state): State<AppState>,
    headers: HeaderMap,
    body: String,
) -> Response {
    let sig_header = headers
        .get("X-RevenueCat-Webhook-Signature")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    let auth_header = headers
        .get(AUTHORIZATION)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    outcome_response(
        service::handle_revenuecat_webhook(&state.pool, sig_header, auth_header, &body).await,
    )
}
