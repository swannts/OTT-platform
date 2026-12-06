use chrono::{DateTime, Utc};
use hmac::{Hmac, Mac};
use reqwest::Client;
use serde_json::{json, Value};
use sha2::{Digest, Sha256, Sha512};
use sqlx::MySqlPool;

use crate::{
    domains::billing::payments::{
        fulfill_verified_payment, release_coupon_reservation, sync_revenuecat_subscription,
        verify_hmac_sha256_hex,
    },
    shared::get_setting,
};

use super::{
    models::{BeginEventResult, WebhookError, WebhookOutcome},
    repository,
};

type HmacSha512 = Hmac<Sha512>;

fn verify_timestamped_v1_signature(header: &str, payload: &str, secret: &str) -> bool {
    let mut timestamp = "";
    let mut signatures: Vec<&str> = Vec::new();
    for part in header.split(',') {
        if let Some((k, v)) = part.split_once('=') {
            let k = k.trim();
            let v = v.trim();
            if k == "t" {
                timestamp = v;
            } else if k == "v1" {
                signatures.push(v);
            }
        }
    }
    let Ok(ts) = timestamp.parse::<i64>() else {
        return false;
    };
    if (Utc::now().timestamp() - ts).abs() > 300 || signatures.is_empty() {
        return false;
    }
    let signed_payload = format!("{timestamp}.{payload}");
    signatures
        .into_iter()
        .any(|sig| verify_hmac_sha256_hex(secret, &signed_payload, sig))
}

fn verify_hmac_sha512_hex(secret: &str, payload: &str, expected_hex: &str) -> bool {
    let Ok(expected_bytes) = hex::decode(expected_hex.trim()) else {
        return false;
    };
    let Ok(mut mac) = HmacSha512::new_from_slice(secret.as_bytes()) else {
        return false;
    };
    mac.update(payload.as_bytes());
    mac.verify_slice(&expected_bytes).is_ok()
}

fn constant_time_eq(a: &str, b: &str) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff = 0u8;
    for (x, y) in a.bytes().zip(b.bytes()) {
        diff |= x ^ y;
    }
    diff == 0
}

fn map_refund_status(status: &str) -> &'static str {
    match status.to_ascii_lowercase().as_str() {
        "succeeded" | "processed" | "success" => "succeeded",
        "failed" | "canceled" | "cancelled" | "rejected" | "needs-attention" => "failed",
        _ => "processing",
    }
}

pub(crate) async fn handle_stripe_webhook(
    pool: &MySqlPool,
    sig: &str,
    body: &str,
) -> Result<WebhookOutcome, WebhookError> {
    let secret = std::env::var("STRIPE_WEBHOOK_SECRET").unwrap_or_default();
    if secret.is_empty() {
        return Err(WebhookError::ServiceUnavailable(
            "Stripe webhook is not configured.".to_string(),
        ));
    }

    if sig.is_empty() || !verify_timestamped_v1_signature(sig, body, &secret) {
        return Err(WebhookError::BadRequest(
            "Invalid Stripe webhook signature or payload.".to_string(),
        ));
    }

    let event: Value = serde_json::from_str(body).map_err(|_| {
        WebhookError::BadRequest("Invalid Stripe webhook signature or payload.".to_string())
    })?;

    let event_id = event.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let event_type = event.get("type").and_then(|v| v.as_str()).unwrap_or("");
    let obj = event.pointer("/data/object").unwrap_or(&Value::Null);
    let provider_ref = obj
        .get("payment_intent")
        .and_then(|v| v.as_str())
        .or_else(|| obj.get("id").and_then(|v| v.as_str()))
        .unwrap_or("");

    if event_id.is_empty() {
        return Err(WebhookError::BadRequest(
            "Stripe event ID is required.".to_string(),
        ));
    }

    match repository::begin_event(pool, "stripe", event_id, event_type, provider_ref, body).await {
        Ok(BeginEventResult::Duplicate) => return Ok(WebhookOutcome::Duplicate),
        Ok(BeginEventResult::InProgress) => {
            return Err(WebhookError::Conflict(
                "This provider event is already being processed.".to_string(),
            ));
        }
        Ok(BeginEventResult::Process) => {}
        Err(_) => {
            return Err(WebhookError::ServiceUnavailable(
                "Database error.".to_string(),
            ));
        }
    }

    let result: Result<(), String> = async {
        match event_type {
            "payment_intent.succeeded" => {
                let amount_minor = obj
                    .get("amount_received")
                    .or_else(|| obj.get("amount"))
                    .and_then(|v| v.as_i64())
                    .unwrap_or(0);
                let payment_id = obj.get("id").and_then(|v| v.as_str()).unwrap_or("");
                fulfill_stripe_object(pool, obj, payment_id, amount_minor).await?;
            }
            "checkout.session.expired" | "payment_intent.canceled" => {
                let tok = obj
                    .pointer("/metadata/coupon_reservation")
                    .and_then(|v| v.as_str());
                release_coupon_reservation(pool, tok).await;
            }
            "checkout.session.completed" | "checkout.session.async_payment_succeeded" => {
                let payment_status = obj
                    .get("payment_status")
                    .and_then(|v| v.as_str())
                    .unwrap_or("");
                let mode = obj.get("mode").and_then(|v| v.as_str()).unwrap_or("");
                if payment_status == "paid" && mode == "payment" {
                    let payment_ref = obj
                        .get("payment_intent")
                        .and_then(|v| v.as_str().or_else(|| v.get("id").and_then(|x| x.as_str())))
                        .or_else(|| obj.get("id").and_then(|v| v.as_str()))
                        .unwrap_or("");
                    if payment_ref.is_empty() {
                        return Err("Stripe checkout session has no payment reference.".to_string());
                    }
                    let mut meta = obj.get("metadata").cloned().unwrap_or_else(|| json!({}));
                    if meta.get("is_ppv").and_then(|v| v.as_str()) == Some("1") {
                        meta["purchase_type"] = json!("pay_per_view");
                        meta["purchase_id"] = meta.get("movie_id").cloned().unwrap_or(json!(0));
                        meta["content_type"] = meta.get("type").cloned().unwrap_or(json!(""));
                    } else {
                        meta["purchase_type"] = json!("subscription");
                        meta["purchase_id"] = meta.get("plan_id").cloned().unwrap_or(json!(0));
                    }
                    let synth = json!({
                        "metadata": meta,
                        "currency": obj.get("currency").and_then(|v| v.as_str()).unwrap_or(""),
                    });
                    let amount_total = obj
                        .get("amount_total")
                        .and_then(|v| v.as_i64())
                        .unwrap_or(0);
                    fulfill_stripe_object(pool, &synth, payment_ref, amount_total).await?;
                }
            }
            "refund.created" | "refund.updated" | "refund.failed" => {
                sync_stripe_refund(pool, event_type, obj).await;
            }
            "charge.dispute.created" | "charge.dispute.updated" | "charge.dispute.closed" => {
                sync_stripe_dispute(pool, event_type, obj).await;
            }
            _ => {}
        }
        Ok(())
    }
    .await;

    match result {
        Ok(()) => {
            repository::finish_event(pool, "stripe", event_id, "processed", None).await;
            Ok(WebhookOutcome::Received)
        }
        Err(err) => {
            repository::finish_event(pool, "stripe", event_id, "failed", Some(&err)).await;
            Err(WebhookError::Internal(
                "Stripe webhook processing failed.".to_string(),
            ))
        }
    }
}

async fn fulfill_stripe_object(
    pool: &MySqlPool,
    obj: &Value,
    provider_ref: &str,
    amount_minor: i64,
) -> Result<(), String> {
    let meta = obj.get("metadata").unwrap_or(&Value::Null);
    let user_id = meta
        .get("user_id")
        .and_then(|v| {
            v.as_str()
                .and_then(|s| s.parse::<i64>().ok())
                .or_else(|| v.as_i64())
        })
        .unwrap_or(0);
    let purchase_type = meta
        .get("purchase_type")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let purchase_id = meta
        .get("purchase_id")
        .and_then(|v| {
            v.as_str()
                .and_then(|s| s.parse::<i64>().ok())
                .or_else(|| v.as_i64())
        })
        .unwrap_or(0);
    let currency = obj
        .get("currency")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_uppercase();

    if user_id <= 0
        || purchase_id <= 0
        || amount_minor <= 0
        || currency.is_empty()
        || !matches!(purchase_type, "subscription" | "pay_per_view")
    {
        return Err("Stripe payment metadata is incomplete.".to_string());
    }

    let promotion_id = meta
        .get("promotion_id")
        .and_then(|v| v.as_str())
        .and_then(|s| s.parse::<i64>().ok());
    let content_type = meta.get("content_type").and_then(|v| v.as_str());
    let reservation = meta.get("coupon_reservation").and_then(|v| v.as_str());

    fulfill_verified_payment(
        pool,
        "stripe",
        provider_ref,
        user_id,
        purchase_type,
        purchase_id,
        amount_minor,
        &currency,
        promotion_id,
        content_type,
        reservation,
    )
    .await?;
    Ok(())
}

async fn sync_stripe_refund(pool: &MySqlPool, event_type: &str, refund: &Value) {
    let refund_id = refund.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let req_id = refund
        .pointer("/metadata/refund_request_id")
        .and_then(|v| v.as_str())
        .and_then(|s| s.parse::<i64>().ok());
    let status = map_refund_status(
        refund
            .get("status")
            .and_then(|v| v.as_str())
            .unwrap_or(event_type),
    );
    let failure_code = refund.get("failure_reason").and_then(|v| v.as_str());

    if let Some(id) = req_id {
        let rid_opt = if refund_id.is_empty() {
            None
        } else {
            Some(refund_id)
        };
        repository::update_refund_request_by_id(pool, id, status, rid_opt, failure_code).await;
    } else if !refund_id.is_empty() {
        repository::update_refund_request_by_provider_id(pool, refund_id, status, failure_code)
            .await;
    }
}

async fn sync_stripe_dispute(pool: &MySqlPool, event_type: &str, dispute: &Value) {
    let dispute_id = dispute.get("id").and_then(|v| v.as_str()).unwrap_or("");
    if dispute_id.is_empty() {
        return;
    }
    let payment_intent = dispute
        .get("payment_intent")
        .and_then(|v| v.as_str().or_else(|| v.get("id").and_then(|x| x.as_str())));
    let verified_id = if let Some(pi) = payment_intent {
        repository::find_verified_payment_id(pool, "stripe", pi).await
    } else {
        None
    };

    let status = dispute
        .get("status")
        .and_then(|v| v.as_str())
        .unwrap_or_else(|| {
            event_type
                .strip_prefix("charge.dispute.")
                .unwrap_or(event_type)
        });
    let amount = dispute.get("amount").and_then(|v| v.as_i64());
    let currency = dispute
        .get("currency")
        .and_then(|v| v.as_str())
        .map(|s| s.to_ascii_uppercase());
    let reason = dispute.get("reason").and_then(|v| v.as_str());
    let due_at = dispute
        .pointer("/evidence_details/due_by")
        .and_then(|v| v.as_i64())
        .and_then(|ts| DateTime::from_timestamp(ts, 0))
        .map(|dt| dt.naive_utc());
    let resolved = matches!(status, "won" | "lost");

    repository::upsert_stripe_dispute(
        pool,
        dispute_id,
        payment_intent,
        verified_id,
        amount,
        currency.as_deref(),
        status,
        reason,
        due_at,
        resolved,
    )
    .await;
}

pub(crate) async fn handle_razorpay_webhook(
    pool: &MySqlPool,
    sig: &str,
    event_id_header: Option<&str>,
    body: &str,
) -> Result<WebhookOutcome, WebhookError> {
    let secret = std::env::var("RAZORPAY_WEBHOOK_SECRET").unwrap_or_default();
    if secret.is_empty() || sig.is_empty() || !verify_hmac_sha256_hex(&secret, body, sig) {
        return Err(WebhookError::BadRequest(
            "Invalid Razorpay webhook signature.".to_string(),
        ));
    }

    let event: Value = serde_json::from_str(body)
        .map_err(|_| WebhookError::BadRequest("Invalid Razorpay webhook payload.".to_string()))?;

    let event_type = event
        .get("event")
        .and_then(|v| v.as_str())
        .unwrap_or("unknown");
    let entity = event
        .pointer("/payload/payment/entity")
        .or_else(|| event.pointer("/payload/refund/entity"))
        .or_else(|| event.pointer("/payload/dispute/entity"))
        .unwrap_or(&Value::Null);
    let provider_ref = entity.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let fallback_id = hex::encode(Sha256::digest(body.as_bytes()));
    let event_id = event_id_header
        .filter(|s| !s.is_empty())
        .unwrap_or(&fallback_id);

    match repository::begin_event(pool, "razorpay", event_id, event_type, provider_ref, body).await
    {
        Ok(BeginEventResult::Duplicate) => return Ok(WebhookOutcome::Duplicate),
        Ok(BeginEventResult::InProgress) => {
            return Err(WebhookError::Conflict(
                "This provider event is already being processed.".to_string(),
            ));
        }
        Ok(BeginEventResult::Process) => {}
        Err(_) => {
            return Err(WebhookError::ServiceUnavailable(
                "Database error.".to_string(),
            ));
        }
    }

    let key_id = get_setting(pool, "razorpay_publickey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();
    let api_secret = get_setting(pool, "razorpay_secretkey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();
    let client = Client::new();

    let result: Result<(), String> = async {
        if event_type == "payment.failed" {
            let order_id = entity
                .get("order_id")
                .and_then(|v| v.as_str())
                .unwrap_or("");
            if !order_id.is_empty() && !key_id.is_empty() && !api_secret.is_empty() {
                if let Ok(resp) = client
                    .get(format!("https://api.razorpay.com/v1/orders/{order_id}"))
                    .basic_auth(&key_id, Some(&api_secret))
                    .send()
                    .await
                {
                    if let Ok(order) = resp.json::<Value>().await {
                        let tok = order
                            .pointer("/notes/coupon_reservation")
                            .and_then(|v| v.as_str());
                        release_coupon_reservation(pool, tok).await;
                    }
                }
            }
            return Ok(());
        }

        if event_type != "payment.captured" {
            if event_type.starts_with("refund.") {
                let refund = event
                    .pointer("/payload/refund/entity")
                    .unwrap_or(&Value::Null);
                let req_id = refund
                    .pointer("/notes/refund_request_id")
                    .and_then(|v| v.as_str())
                    .and_then(|s| s.parse::<i64>().ok());
                let rid = refund.get("id").and_then(|v| v.as_str()).unwrap_or("");
                let st = map_refund_status(
                    refund
                        .get("status")
                        .and_then(|v| v.as_str())
                        .unwrap_or(event_type),
                );
                if let Some(id) = req_id {
                    let rid_opt = if rid.is_empty() { None } else { Some(rid) };
                    repository::update_razorpay_refund_request(pool, id, st, rid_opt).await;
                }
            }
            return Ok(());
        }

        let payment_id = entity.get("id").and_then(|v| v.as_str()).unwrap_or("");
        let order_id = entity
            .get("order_id")
            .and_then(|v| v.as_str())
            .unwrap_or("");
        if payment_id.is_empty() || order_id.is_empty() {
            return Err("Razorpay capture event is missing its payment or order ID.".to_string());
        }

        let payment: Value = client
            .get(format!("https://api.razorpay.com/v1/payments/{payment_id}"))
            .basic_auth(&key_id, Some(&api_secret))
            .send()
            .await
            .map_err(|e| e.to_string())?
            .json()
            .await
            .map_err(|e| e.to_string())?;
        let order: Value = client
            .get(format!("https://api.razorpay.com/v1/orders/{order_id}"))
            .basic_auth(&key_id, Some(&api_secret))
            .send()
            .await
            .map_err(|e| e.to_string())?
            .json()
            .await
            .map_err(|e| e.to_string())?;

        let p_amount = payment.get("amount").and_then(|v| v.as_i64()).unwrap_or(-1);
        let o_amount = order.get("amount").and_then(|v| v.as_i64()).unwrap_or(-2);
        let p_curr = payment
            .get("currency")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_ascii_uppercase();
        let o_curr = order
            .get("currency")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_ascii_uppercase();
        let notes = order.get("notes").unwrap_or(&Value::Null);
        let user_id = notes
            .get("user_id")
            .and_then(|v| v.as_str())
            .and_then(|s| s.parse::<i64>().ok())
            .unwrap_or(0);

        if payment.get("status").and_then(|v| v.as_str()) != Some("captured")
            || payment.get("order_id").and_then(|v| v.as_str()) != Some(order_id)
            || p_amount != o_amount
            || p_curr != o_curr
            || user_id <= 0
        {
            return Err("Razorpay payment does not match its captured order.".to_string());
        }

        let purchase_type = notes
            .get("purchase_type")
            .and_then(|v| v.as_str())
            .unwrap_or("");
        let (purchase_id, promotion_id, content_type) = match purchase_type {
            "subscription" => (
                notes
                    .get("plan_id")
                    .and_then(|v| v.as_str())
                    .and_then(|s| s.parse::<i64>().ok())
                    .unwrap_or(0),
                notes
                    .get("promotion_id")
                    .and_then(|v| v.as_str())
                    .and_then(|s| s.parse::<i64>().ok()),
                None,
            ),
            "pay_per_view" => (
                notes
                    .get("content_id")
                    .and_then(|v| v.as_str())
                    .and_then(|s| s.parse::<i64>().ok())
                    .unwrap_or(0),
                None,
                notes.get("content_type").and_then(|v| v.as_str()),
            ),
            _ => return Err("Razorpay order has an unsupported purchase type.".to_string()),
        };
        if purchase_id <= 0 {
            return Err("Razorpay order has no valid purchase ID.".to_string());
        }
        let tok = notes.get("coupon_reservation").and_then(|v| v.as_str());

        fulfill_verified_payment(
            pool,
            "razorpay",
            payment_id,
            user_id,
            purchase_type,
            purchase_id,
            p_amount,
            &p_curr,
            promotion_id,
            content_type,
            tok,
        )
        .await?;
        Ok(())
    }
    .await;

    match result {
        Ok(()) => {
            repository::finish_event(pool, "razorpay", event_id, "processed", None).await;
            Ok(WebhookOutcome::Received)
        }
        Err(err) => {
            repository::finish_event(pool, "razorpay", event_id, "failed", Some(&err)).await;
            Err(WebhookError::Internal(
                "Razorpay webhook processing failed.".to_string(),
            ))
        }
    }
}

pub(crate) async fn handle_paystack_webhook(
    pool: &MySqlPool,
    sig: &str,
    body: &str,
) -> Result<WebhookOutcome, WebhookError> {
    let secret = get_setting(pool, "paystack_secretkey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();
    if secret.is_empty() || sig.is_empty() || !verify_hmac_sha512_hex(&secret, body, sig) {
        return Err(WebhookError::BadRequest(
            "Invalid Paystack webhook signature.".to_string(),
        ));
    }

    let event: Value = serde_json::from_str(body)
        .map_err(|_| WebhookError::BadRequest("Invalid Paystack webhook payload.".to_string()))?;
    let event_type = event
        .get("event")
        .and_then(|v| v.as_str())
        .unwrap_or("unknown");
    let data = event.get("data").unwrap_or(&Value::Null);
    let reference = data
        .get("reference")
        .and_then(|v| v.as_str())
        .or_else(|| {
            data.pointer("/transaction/reference")
                .and_then(|v| v.as_str())
        })
        .unwrap_or("");
    let data_id = data.get("id").map(|v| v.to_string()).unwrap_or_default();
    let suffix = if !data_id.is_empty() && data_id != "null" {
        data_id
    } else if !reference.is_empty() {
        reference.to_string()
    } else {
        hex::encode(Sha256::digest(body.as_bytes()))
    };
    let event_id = format!("{event_type}:{suffix}");

    match repository::begin_event(pool, "paystack", &event_id, event_type, reference, body).await {
        Ok(BeginEventResult::Duplicate) => return Ok(WebhookOutcome::Duplicate),
        Ok(BeginEventResult::InProgress) => {
            return Err(WebhookError::Conflict(
                "This provider event is already being processed.".to_string(),
            ));
        }
        Ok(BeginEventResult::Process) => {}
        Err(_) => {
            return Err(WebhookError::ServiceUnavailable(
                "Database error.".to_string(),
            ));
        }
    }

    let result: Result<(), String> = async {
        if event_type == "charge.success" {
            let meta = data.get("metadata").unwrap_or(&Value::Null);
            let user_id = meta
                .get("user_id")
                .and_then(|v| {
                    v.as_str()
                        .and_then(|s| s.parse::<i64>().ok())
                        .or_else(|| v.as_i64())
                })
                .unwrap_or(0);
            let plan_id = meta
                .get("plan_id")
                .and_then(|v| {
                    v.as_str()
                        .and_then(|s| s.parse::<i64>().ok())
                        .or_else(|| v.as_i64())
                })
                .unwrap_or(0);
            if reference.is_empty() || user_id <= 0 || plan_id <= 0 {
                return Err("Paystack subscription metadata is incomplete.".to_string());
            }

            let resp: Value = Client::new()
                .get(format!(
                    "https://api.paystack.co/transaction/verify/{reference}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
                .map_err(|e| e.to_string())?
                .json()
                .await
                .map_err(|e| e.to_string())?;
            let verified = resp.get("data").unwrap_or(&Value::Null);
            let v_amount = verified.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
            let v_curr = verified
                .get("currency")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_ascii_uppercase();
            if !resp
                .get("status")
                .and_then(|v| v.as_bool())
                .unwrap_or(false)
                || verified.get("status").and_then(|v| v.as_str()) != Some("success")
                || verified.get("reference").and_then(|v| v.as_str()) != Some(reference)
                || v_amount != data.get("amount").and_then(|v| v.as_i64()).unwrap_or(-1)
            {
                return Err("Paystack transaction could not be independently verified.".to_string());
            }

            let promotion_id = meta
                .get("promotion_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok());
            let tok = meta.get("coupon_reservation").and_then(|v| v.as_str());
            fulfill_verified_payment(
                pool,
                "paystack",
                reference,
                user_id,
                "subscription",
                plan_id,
                v_amount,
                &v_curr,
                promotion_id,
                None,
                tok,
            )
            .await?;
        }
        Ok(())
    }
    .await;

    match result {
        Ok(()) => {
            repository::finish_event(pool, "paystack", &event_id, "processed", None).await;
            Ok(WebhookOutcome::Received)
        }
        Err(err) => {
            repository::finish_event(pool, "paystack", &event_id, "failed", Some(&err)).await;
            Err(WebhookError::Internal(
                "Paystack webhook processing failed.".to_string(),
            ))
        }
    }
}

pub(crate) async fn handle_revenuecat_webhook(
    pool: &MySqlPool,
    sig_header: &str,
    auth_header: &str,
    body: &str,
) -> Result<WebhookOutcome, WebhookError> {
    let secret = std::env::var("REVENUECAT_WEBHOOK_SECRET").unwrap_or_default();
    if secret.is_empty() {
        return Err(WebhookError::Unauthorized(
            "Invalid RevenueCat webhook signature.".to_string(),
        ));
    }

    let auth_token = auth_header.strip_prefix("Bearer ").unwrap_or(auth_header);
    let sig_ok =
        !sig_header.is_empty() && verify_timestamped_v1_signature(sig_header, body, &secret);
    let auth_ok = !auth_token.is_empty() && constant_time_eq(auth_token.trim(), secret.trim());
    if !sig_ok && !auth_ok {
        return Err(WebhookError::Unauthorized(
            "Invalid RevenueCat webhook signature.".to_string(),
        ));
    }

    let payload: Value = serde_json::from_str(body)
        .map_err(|_| WebhookError::BadRequest("Invalid RevenueCat webhook payload.".to_string()))?;
    let event = payload.get("event").unwrap_or(&Value::Null);
    let event_id = event.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let event_type = event.get("type").and_then(|v| v.as_str()).unwrap_or("");
    if event_id.is_empty() {
        return Err(WebhookError::BadRequest(
            "RevenueCat webhook event ID is required.".to_string(),
        ));
    }
    let provider_ref = event
        .get("transaction_id")
        .or_else(|| event.get("original_transaction_id"))
        .and_then(|v| v.as_str())
        .unwrap_or("");

    match repository::begin_event(
        pool,
        "revenuecat",
        event_id,
        if event_type.is_empty() {
            "unknown"
        } else {
            event_type
        },
        provider_ref,
        body,
    )
    .await
    {
        Ok(BeginEventResult::Duplicate) => return Ok(WebhookOutcome::Duplicate),
        Ok(BeginEventResult::InProgress) => {
            return Err(WebhookError::Conflict(
                "This provider event is already being processed.".to_string(),
            ));
        }
        Ok(BeginEventResult::Process) => {}
        Err(_) => {
            return Err(WebhookError::ServiceUnavailable(
                "Database error.".to_string(),
            ));
        }
    }

    let handled = matches!(
        event_type,
        "INITIAL_PURCHASE"
            | "RENEWAL"
            | "UNCANCELLATION"
            | "PRODUCT_CHANGE"
            | "CANCELLATION"
            | "EXPIRATION"
            | "REFUND"
            | "REFUND_REVERSED"
            | "SUBSCRIPTION_EXTENDED"
            | "TRANSFER"
    );

    if !handled {
        repository::finish_event(pool, "revenuecat", event_id, "processed", None).await;
        return Ok(WebhookOutcome::Received);
    }

    let mut candidates: Vec<String> = Vec::new();
    if let Some(s) = event.get("app_user_id").and_then(|v| v.as_str()) {
        if !s.is_empty() {
            candidates.push(s.to_string());
        }
    }
    for key in ["aliases", "transferred_from", "transferred_to"] {
        if let Some(arr) = event.get(key).and_then(|v| v.as_array()) {
            for item in arr {
                if let Some(s) = item.as_str().filter(|s| !s.is_empty()) {
                    candidates.push(s.to_string());
                }
            }
        }
    }

    let result: Result<(), String> = async {
        let mut synced_ids: Vec<i64> = Vec::new();
        for cand in candidates {
            let uid_opt = if let Ok(id_num) = cand.parse::<i64>() {
                repository::find_user_id_by_id(pool, id_num).await
            } else {
                repository::find_user_id_by_email(pool, &cand).await
            };
            if let Some(uid) = uid_opt {
                if !synced_ids.contains(&uid) {
                    synced_ids.push(uid);
                    sync_revenuecat_subscription(pool, uid).await?;
                }
            }
        }
        Ok(())
    }
    .await;

    match result {
        Ok(()) => {
            repository::finish_event(pool, "revenuecat", event_id, "processed", None).await;
            Ok(WebhookOutcome::Received)
        }
        Err(err) => {
            repository::finish_event(pool, "revenuecat", event_id, "failed", Some(&err)).await;
            Err(WebhookError::Internal(
                "RevenueCat webhook processing failed.".to_string(),
            ))
        }
    }
}
