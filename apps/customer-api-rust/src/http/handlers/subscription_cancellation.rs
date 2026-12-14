use laravel::config::Section;
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use laravel::validation::ValidRequest;
use serde_json::{Value, json};

use crate::config::payment_providers::PaymentProviders;
use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[laravel::input]
#[validate(anyone)]
pub struct CancelSubscriptionInput {
    #[validate(required)]
    id: i64,
}

#[derive(db::FromRow)]
struct SubscriptionRow {
    id: i64,
}

/// Cancel one of the authenticated customer's subscriptions using the legacy
/// Flutter endpoint contract. A caller-supplied user_id is deliberately ignored.
pub async fn cancel(input: ValidRequest<CancelSubscriptionInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if form.id <= 0 {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The id field must be a positive integer.",
        ));
    }
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let user_id = viewer.user_id;
    let subscription_id = form.id;
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let cancelled = db::transaction(async |_| {
        let subscription: Option<SubscriptionRow> = db::table("subscriptions")
            .select(["id"])
            .filter(col("id").eq(subscription_id))
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(subscription) = subscription else {
            return Ok(false);
        };

        db::table("subscriptions")
            .filter(col("id").eq(subscription.id))
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("active"))
            .update(db::values! { status: "cancel", updated_at: now.clone() })
            .await?;

        let other_active = db::table("subscriptions")
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .exists()
            .await?;
        if !other_active {
            db::table("users")
                .filter(col("id").eq(user_id))
                .update(db::values! { is_subscribe: 0, updated_at: now })
                .await?;
        }
        Ok(true)
    })
    .await?;

    if !cancelled {
        return Ok(error_response(StatusCode::NOT_FOUND, "Subscription not found."));
    }

    Ok(Json(json!({
        "status": true,
        "data": subscription_id,
        "message": "messages.subscribe_cancel"
    }))
    .into_response())
}

#[derive(db::FromRow)]
struct CurrentSubscription {
    id: i64,
}

#[derive(db::FromRow)]
struct ProviderReference {
    gateway: Option<String>,
    reference: Option<String>,
}

/// Schedule cancellation of the authenticated customer's current subscription.
/// Provider confirmation happens before the database row is changed.
pub async fn cancel_current(providers: Section<PaymentProviders>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let subscription: Option<CurrentSubscription> = db::table("subscriptions")
        .select(["id"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("status").eq("active"))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .first()
        .await?;
    let Some(subscription) = subscription else {
        return Ok(error_response(
            StatusCode::NOT_FOUND,
            "No active subscription found to cancel.",
        ));
    };

    let provider = subscription_provider(subscription.id, viewer.user_id).await?;
    let provider_sync = match provider {
        Some((gateway, reference)) => sync_provider_cancellation(&providers, &gateway, &reference).await?,
        None => json!({"mode":"local_only","provider":null,"external_id":null}),
    };
    if let Some(message) = provider_sync.get("error").and_then(Value::as_str) {
        let status = provider_sync.get("status").and_then(Value::as_u64).unwrap_or(502) as u16;
        let status = StatusCode::from_u16(status).unwrap_or(StatusCode::BAD_GATEWAY);
        return Ok(error_response(status, message));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let updated = db::transaction(async |_| {
        let locked: Option<CurrentSubscription> = db::table("subscriptions")
            .select(["id"])
            .filter(col("id").eq(subscription.id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(locked) = locked else {
            return Ok(false);
        };
        db::table("subscriptions")
            .filter(col("id").eq(locked.id))
            .filter(col("user_id").eq(viewer.user_id))
            .update(db::values! {
                cancel_at_period_end: 1,
                cancelled_at: now.clone(),
                updated_at: now.clone(),
            })
            .await?;
        Ok(true)
    })
    .await?;
    if !updated {
        return Ok(error_response(
            StatusCode::CONFLICT,
            "Subscription state changed; refresh and try again.",
        ));
    }

    Ok(Json(json!({
        "status": true,
        "data": {"provider_sync": provider_sync},
        "message": "Subscription cancellation scheduled for period end.",
    }))
    .into_response())
}

async fn subscription_provider(subscription_id: i64, user_id: i64) -> laravel::Result<Option<(String, String)>> {
    let verified: Option<ProviderReference> = db::table("verified_payments")
        .select(["gateway", "provider_reference as reference"])
        .filter(col("fulfillment_type").eq("subscription"))
        .filter(col("fulfillment_id").eq(subscription_id))
        .filter(col("user_id").eq(user_id))
        .filter(col("purchase_type").eq("subscription"))
        .order_by(col("id").desc())
        .first()
        .await?;
    if let Some(provider) = verified
        && let Some(gateway) = provider.gateway.filter(|value| !value.trim().is_empty())
        && let Some(reference) = provider.reference.filter(|value| !value.trim().is_empty())
    {
        return Ok(Some((gateway.to_ascii_lowercase(), reference)));
    }

    let legacy: Option<ProviderReference> = db::table("subscriptions_transactions")
        .select(["payment_type as gateway", "transaction_id as reference"])
        .filter(col("subscriptions_id").eq(subscription_id))
        .filter(col("user_id").eq(user_id))
        .order_by(col("id").desc())
        .first()
        .await?;
    Ok(legacy.and_then(|provider| {
        Some((
            provider.gateway?.trim().to_ascii_lowercase(),
            provider.reference?.trim().to_owned(),
        ))
        .filter(|(gateway, reference)| !gateway.is_empty() && !reference.is_empty())
    }))
}

async fn sync_provider_cancellation(
    providers: &PaymentProviders,
    gateway: &str,
    reference: &str,
) -> laravel::Result<Value> {
    if matches!(gateway, "revenuecat" | "in_app_purchase" | "apple_iap" | "google_play") {
        return Ok(json!({
            "error":"In-app purchase subscriptions must be cancelled in the customer Apple App Store or Google Play account.",
            "status":422,
        }));
    }
    let local = || json!({"mode":"local_only","provider":gateway,"external_id":reference});
    let client = reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(10))
        .build()
        .map_err(|error| laravel::Error::msg(format!("Cancellation client could not be configured: {error}")))?;

    match gateway {
        "stripe" if reference.starts_with("sub_") => {
            let Some(secret) = providers
                .stripe_secret
                .as_deref()
                .filter(|value| !value.trim().is_empty())
            else {
                return Ok(
                    json!({"error":"Stripe credentials are not configured to confirm subscription cancellation.","status":422}),
                );
            };
            let response = client
                .post(format!("https://api.stripe.com/v1/subscriptions/{reference}"))
                .basic_auth(secret, Some(""))
                .form(&[("cancel_at_period_end", "true")])
                .send()
                .await;
            provider_response(
                response,
                "Stripe failed to confirm cancel-at-period-end.",
                "stripe",
                reference,
            )
            .await
        }
        "razorpay" if reference.starts_with("sub_") => {
            let (Some(key), Some(secret)) = (
                providers
                    .razorpay_key
                    .as_deref()
                    .filter(|value| !value.trim().is_empty()),
                providers
                    .razorpay_secret
                    .as_deref()
                    .filter(|value| !value.trim().is_empty()),
            ) else {
                return Ok(
                    json!({"error":"Razorpay credentials are not configured to confirm subscription cancellation.","status":422}),
                );
            };
            let response = client
                .post(format!("https://api.razorpay.com/v1/subscriptions/{reference}/cancel"))
                .basic_auth(key, Some(secret))
                .form(&[("cancel_at_cycle_end", "1")])
                .send()
                .await;
            provider_response(
                response,
                "Razorpay failed to confirm cancel-at-period-end.",
                "razorpay",
                reference,
            )
            .await
        }
        "paystack" if reference.to_ascii_uppercase().starts_with("SUB_") => {
            let Some(secret) = providers
                .paystack_secret_key
                .as_deref()
                .filter(|value| !value.trim().is_empty())
            else {
                return Ok(
                    json!({"error":"Paystack credentials are not configured to confirm subscription cancellation.","status":422}),
                );
            };
            let token_response = client
                .get(format!(
                    "https://api.paystack.co/subscription/{}",
                    url_path_segment(reference)
                ))
                .bearer_auth(secret)
                .send()
                .await;
            let email_token = match token_response {
                Ok(response) if response.status().is_success() => {
                    response.json::<Value>().await.ok().and_then(|body| {
                        body.pointer("/data/email_token")
                            .and_then(Value::as_str)
                            .map(str::to_owned)
                    })
                }
                _ => None,
            };
            let Some(email_token) = email_token.filter(|value| !value.is_empty()) else {
                return Ok(
                    json!({"error":"Paystack email_token is unavailable; cannot confirm subscription disable.","status":422}),
                );
            };
            let response = client
                .post("https://api.paystack.co/subscription/disable")
                .bearer_auth(secret)
                .json(&json!({"code":reference,"token":email_token}))
                .send()
                .await;
            provider_response(
                response,
                "Paystack failed to confirm subscription disable.",
                "paystack",
                reference,
            )
            .await
        }
        "stripe" | "razorpay" | "paystack" => Ok(local()),
        _ => Ok(local()),
    }
}

async fn provider_response(
    response: Result<reqwest::Response, reqwest::Error>,
    message: &str,
    provider: &str,
    reference: &str,
) -> laravel::Result<Value> {
    match response {
        Ok(response) if response.status().is_success() => {
            Ok(json!({"mode":"provider_synced","provider":provider,"external_id":reference}))
        }
        _ => Ok(json!({"error":message,"status":502})),
    }
}

fn url_path_segment(value: &str) -> String {
    value.bytes().fold(String::new(), |mut output, byte| {
        if byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_' | b'.' | b'~') {
            output.push(byte as char);
        } else {
            output.push_str(&format!("%{byte:02X}"));
        }
        output
    })
}

fn writes_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}
