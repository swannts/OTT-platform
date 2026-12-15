use super::{
    payment_policy::{PaymentState, decimal_amount, payment_state},
    payment_repository::{
        VerifiedPaymentRecord, decode_metadata, fetch_content_terms, load_fulfilled_purchase, lock_payment,
    },
    sslcommerz::ProviderValidation,
    subscription_service::fulfill_subscription,
};
use laravel::db::{self, col};
use laravel::prelude::*;
use serde_json::{Value, json};

pub(super) enum FulfillmentOutcome {
    Paid(Value),
    Held,
    Failed,
    Refused,
    MissingContent,
    MissingPlan,
}

/// Recheck the receipt inside the transaction after the provider round trip.
pub(super) async fn fulfill(
    payment: &VerifiedPaymentRecord,
    validation: ProviderValidation,
    tran_id: &str,
    store_id: &str,
    sandbox: bool,
) -> laravel::Result<FulfillmentOutcome> {
    let user_id = payment.user_id;
    let purchase_type = payment.purchase_type.as_str();
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let next_state = if validation.risk_level >= 1 {
        "risk_held"
    } else {
        "verified"
    };
    db::transaction(async |_| {
        let Some(locked) = lock_payment(payment.id, user_id).await? else {
            return Ok(FulfillmentOutcome::Refused);
        };
        if locked.purchase_type != purchase_type
            || locked.user_id != payment.user_id
            || locked.purchase_id != payment.purchase_id
            || locked.amount_minor != payment.amount_minor
            || !locked.currency.eq_ignore_ascii_case(&payment.currency)
        {
            return Ok(FulfillmentOutcome::Refused);
        }
        let latest_metadata = decode_metadata(locked.gateway_metadata.as_deref());
        let state = payment_state(&latest_metadata, locked.fulfilled_at.is_some());
        if matches!(state, PaymentState::Revoked | PaymentState::Rejected) {
            return Ok(FulfillmentOutcome::Refused);
        }
        if state == PaymentState::Held {
            return Ok(FulfillmentOutcome::Held);
        }
        if state == PaymentState::Fulfilled {
            return match load_fulfilled_purchase(purchase_type, locked.fulfillment_id, user_id).await? {
                Some(fulfillment) => Ok(FulfillmentOutcome::Paid(fulfillment)),
                None => Ok(FulfillmentOutcome::Refused),
            };
        }
        if state == PaymentState::Failed {
            return Ok(FulfillmentOutcome::Failed);
        }
        if latest_metadata.get("store_id").and_then(Value::as_str) != Some(store_id)
            || latest_metadata.get("sandbox").and_then(Value::as_bool) != Some(sandbox)
        {
            return Ok(FulfillmentOutcome::Refused);
        }
        let mut transaction_metadata = latest_metadata;
        transaction_metadata.insert("status".into(), json!(next_state));
        transaction_metadata.insert("validated_status".into(), json!(validation.status));
        transaction_metadata.insert("risk_title".into(), json!(validation.risk_title));
        transaction_metadata.insert("tran_date".into(), json!(validation.tran_date));
        db::table("verified_payments")
            .filter(col("id").eq(payment.id))
            .update(db::values! {
                val_id: if validation.validation_id.is_empty() { locked.val_id.clone() } else { Some(validation.validation_id.clone()) },
                bank_tran_id: if validation.bank_tran_id.is_empty() { locked.bank_tran_id.clone() } else { Some(validation.bank_tran_id.clone()) },
                risk_level: validation.risk_level,
                card_type: validation.card_type.clone(),
                gateway_metadata: Value::Object(transaction_metadata.clone()),
                updated_at: now.clone(),
            })
            .await?;
        if validation.risk_level >= 1 {
            return Ok(FulfillmentOutcome::Held);
        }

        if purchase_type == "subscription" {
            let Some(subscription) = fulfill_subscription(&locked, &transaction_metadata, tran_id, "sslcommerz", &now).await? else {
                return Ok(FulfillmentOutcome::MissingPlan);
            };
            transaction_metadata.insert("status".into(), json!("fulfilled"));
            db::table("verified_payments")
                .filter(col("id").eq(payment.id))
                .update(db::values! {
                    fulfillment_type: "subscription",
                    fulfillment_id: subscription.get("id").and_then(Value::as_i64),
                    fulfilled_at: now.clone(),
                    gateway_metadata: Value::Object(transaction_metadata),
                    updated_at: now.clone(),
                })
                .await?;
            return Ok(FulfillmentOutcome::Paid(subscription));
        }

        let content_type = transaction_metadata.get("content_type").and_then(Value::as_str).unwrap_or("").to_owned();
        let Some((content_price, available_for, access_duration)) = fetch_content_terms(&locked.purchase_id, &content_type).await? else {
            return Ok(FulfillmentOutcome::MissingContent);
        };
        let availability_days = available_for.max(1);
        let rental_access = access_duration.filter(|days| *days > 0).unwrap_or(availability_days).max(1);
        let expiry = laravel::now()
            .checked_add(laravel::time::SignedDuration::from_secs(availability_days.saturating_mul(86_400)))
            .map_err(|error| laravel::Error::msg(format!("Rental expiration could not be calculated: {error}")))?
            .format("%Y-%m-%d %H:%M:%S")
            .to_string();
        let rental_id = db::table("pay_per_views")
            .insert_get_id(db::values! {
                user_id: user_id,
                movie_id: locked.purchase_id.clone(),
                r#type: content_type.clone(),
                content_price: content_price,
                price: decimal_amount(locked.amount_minor),
                discount_percentage: 0.0_f64,
                view_expiry_date: expiry.clone(),
                access_duration: rental_access,
                available_for: availability_days.to_string(),
                created_at: now.clone(),
                updated_at: now.clone(),
            }, "id")
            .await?;
        db::table("payperviewstransactions")
            .insert(db::values! {
                user_id: user_id,
                amount: decimal_amount(locked.amount_minor),
                payment_type: "sslcommerz",
                payment_status: "paid",
                transaction_id: tran_id,
                pay_per_view_id: rental_id,
                created_at: now.clone(),
                updated_at: now.clone(),
            })
            .await?;
        transaction_metadata.insert("status".into(), json!("fulfilled"));
        db::table("verified_payments")
            .filter(col("id").eq(payment.id))
            .update(db::values! {
                fulfillment_type: "pay_per_view",
                fulfillment_id: rental_id,
                fulfilled_at: now.clone(),
                gateway_metadata: Value::Object(transaction_metadata),
                updated_at: now.clone(),
            })
            .await?;
        Ok(FulfillmentOutcome::Paid(json!({
            "id": rental_id,
            "user_id": user_id,
            "movie_id": locked.purchase_id,
            "type": content_type,
            "content_price": content_price,
            "price": (locked.amount_minor as f64) / 100.0,
            "discount_percentage": 0,
            "first_play_date": null,
            "view_expiry_date": expiry,
            "access_duration": rental_access,
            "available_for": availability_days,
            "created_at": now,
            "updated_at": now,
        })))
    })
    .await
}
