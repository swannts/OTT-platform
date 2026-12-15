use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Map, Value, json};

use crate::http::handlers::commercial;
use crate::modules::authentication::resolve_authenticated_customer;

use super::subscription_checkout;

#[laravel::input]
#[derive(Default)]
struct VerifyInput {
    gateway: Option<String>,
    tran_id: Option<String>,
    val_id: Option<String>,
}

#[derive(db::FromRow, Clone)]
pub(super) struct VerifiedPaymentRecord {
    pub(super) id: i64,
    pub(super) user_id: i64,
    pub(super) purchase_type: String,
    pub(super) purchase_id: i64,
    pub(super) amount_minor: i64,
    pub(super) currency: String,
    pub(super) fulfillment_id: Option<i64>,
    pub(super) fulfilled_at: Option<String>,
    pub(super) val_id: Option<String>,
    pub(super) bank_tran_id: Option<String>,
    pub(super) risk_level: Option<i64>,
    pub(super) gateway_metadata: Option<String>,
}

#[derive(db::FromRow)]
struct PaymentSetting {
    name: String,
    val: Option<String>,
}

#[derive(Clone)]
struct ProviderValidation {
    status: String,
    validation_id: String,
    currency: Option<String>,
    amount_minor: Option<i64>,
    risk_level: i64,
    bank_tran_id: String,
    card_type: Option<String>,
    risk_title: Option<String>,
    tran_date: Option<String>,
    error: Option<String>,
}

enum FulfillmentOutcome {
    Paid(Value),
    Held,
    Failed,
    Refused,
    MissingContent,
    MissingPlan,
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
    let Some(payment) = db::table("verified_payments")
        .select(["purchase_type"])
        .filter(col("gateway").eq("sslcommerz"))
        .filter(col("provider_reference").eq(tran_id))
        .filter(col("user_id").eq(user_id))
        .first::<Value>()
        .await?
    else {
        return Ok(());
    };
    let purchase_type = payment.get("purchase_type").and_then(Value::as_str).unwrap_or("");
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

fn revoked(metadata: &Value) -> bool {
    metadata.get("status").and_then(Value::as_str) == Some("refunded")
        || metadata.get("entitlement_revoked_at").is_some_and(|v| !v.is_null())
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

    let payment: Option<VerifiedPaymentRecord> = db::table("verified_payments")
        .select([
            "id",
            "user_id",
            "purchase_type",
            "purchase_id",
            "amount_minor",
            "currency",
            "fulfillment_id",
            "fulfilled_at",
            "val_id",
            "bank_tran_id",
            "risk_level",
            "gateway_metadata",
        ])
        .filter(col("gateway").eq("sslcommerz"))
        .filter(col("provider_reference").eq(tran_id))
        .filter(col("user_id").eq(user_id))
        .filter(col("purchase_type").eq(purchase_type))
        .first()
        .await?;
    let Some(payment) = payment else {
        return Ok(error(
            StatusCode::NOT_FOUND,
            "SSLCOMMERZ transaction record not found for this account.",
        ));
    };

    let metadata = decode_metadata(payment.gateway_metadata.as_deref());
    let state = metadata.get("status").and_then(Value::as_str).unwrap_or("pending");
    if revoked(&metadata) {
        return Ok(error(StatusCode::CONFLICT, "The payment has been refunded or revoked."));
    }
    if matches!(state, "risk_rejected" | "risk_held") {
        return Ok(error(
            StatusCode::CONFLICT,
            "Payment requires authorized administrative resolution.",
        ));
    }
    if payment.fulfilled_at.is_some() || state == "fulfilled" {
        let Some(fulfillment) = load_fulfilled_purchase(purchase_type, payment.fulfillment_id, user_id).await? else {
            return Ok(error(
                StatusCode::NOT_FOUND,
                "The fulfilled purchase could not be found.",
            ));
        };
        let (message, key) = if purchase_type == "subscription" {
            ("Subscription activated successfully.", "subscription")
        } else {
            ("Pay-per-view rental unlocked successfully.", "ppv")
        };
        return Ok(Json(json!({
            "status": true,
            "message": message,
            "data": {key: fulfillment},
        }))
        .into_response());
    }
    if payment.risk_level.is_some_and(|level| level >= 1) {
        return Ok(error(StatusCode::CONFLICT, "Payment is held for risk verification."));
    }

    let Some(sandbox) = metadata.get("sandbox").and_then(Value::as_bool) else {
        return Ok(error(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Payment verification failed. Please contact support if you were charged.",
        ));
    };
    let Some(store_id) = metadata
        .get("store_id")
        .and_then(Value::as_str)
        .filter(|value| !value.trim().is_empty())
    else {
        return Ok(error(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Payment verification failed. Please contact support if you were charged.",
        ));
    };
    let credentials = match resolve_transaction_credentials(sandbox, store_id).await {
        Ok(Some(credentials)) => credentials,
        Ok(None) | Err(_) => {
            return Ok(error(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Payment verification failed. Please contact support if you were charged.",
            ));
        }
    };
    let effective_val_id = input
        .val_id
        .as_deref()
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
            return Ok(error(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Payment verification failed. Please contact support if you were charged.",
            ));
        }
    };
    let Some(validation) = normalize_provider_validation(validation_result, tran_id, effective_val_id) else {
        return Ok(error(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Payment verification failed. Please contact support if you were charged.",
        ));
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
            return Ok(error(
                StatusCode::CONFLICT,
                "Payment transaction state changed during verification.",
            ));
        }
        return Ok(error(
            StatusCode::BAD_REQUEST,
            "SSLCOMMERZ checkout has not been attempted yet.",
        ));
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
            return Ok(error(
                StatusCode::CONFLICT,
                "Payment transaction state changed during verification.",
            ));
        }
        return Ok(error(
            StatusCode::BAD_REQUEST,
            &format!("SSLCOMMERZ reported transaction {state}."),
        ));
    }
    if !matches!(validation.status.as_str(), "VALID" | "VALIDATED")
        || validation
            .currency
            .as_deref()
            .is_none_or(|currency| !currency.eq_ignore_ascii_case(&payment.currency))
        || validation.amount_minor != Some(payment.amount_minor)
    {
        return Ok(error(
            StatusCode::BAD_REQUEST,
            "SSLCOMMERZ payment has not been validated.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let next_state = if validation.risk_level >= 1 {
        "risk_held"
    } else {
        "verified"
    };
    let outcome = db::transaction(async |_| {
        let locked: Option<VerifiedPaymentRecord> = db::table("verified_payments")
            .select([
                "id", "user_id", "purchase_type", "purchase_id", "amount_minor", "currency",
                "fulfillment_id", "fulfilled_at", "val_id", "bank_tran_id", "risk_level", "gateway_metadata",
            ])
            .filter(col("id").eq(payment.id))
            .filter(col("user_id").eq(user_id))
            .lock_for_update()
            .first()
            .await?;
        let Some(locked) = locked else { return Ok(FulfillmentOutcome::Refused); };
        if locked.purchase_type != purchase_type
            || locked.user_id != payment.user_id
            || locked.purchase_id != payment.purchase_id
            || locked.amount_minor != payment.amount_minor
            || !locked.currency.eq_ignore_ascii_case(&payment.currency)
        {
            return Ok(FulfillmentOutcome::Refused);
        }
        let latest_metadata = decode_metadata(locked.gateway_metadata.as_deref());
        let latest_state = latest_metadata.get("status").and_then(Value::as_str).unwrap_or("pending");
        if revoked(&latest_metadata) || latest_state == "risk_rejected" {
            return Ok(FulfillmentOutcome::Refused);
        }
        if latest_state == "risk_held" {
            return Ok(FulfillmentOutcome::Held);
        }
        if locked.fulfilled_at.is_some() || latest_state == "fulfilled" {
            return match load_fulfilled_purchase(purchase_type, locked.fulfillment_id, user_id).await? {
                Some(fulfillment) => Ok(FulfillmentOutcome::Paid(fulfillment)),
                None => Ok(FulfillmentOutcome::Refused),
            };
        }
        if matches!(latest_state, "failed" | "cancelled") {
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
        let Some((content_price, available_for, access_duration)) = fetch_content_terms(locked.purchase_id, &content_type).await? else {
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
                movie_id: locked.purchase_id.to_string(),
                r#type: content_type.clone(),
                content_price: content_price,
                price: (locked.amount_minor as f64) / 100.0,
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
                amount: (locked.amount_minor as f64) / 100.0,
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
    .await?;

    match outcome {
        FulfillmentOutcome::Paid(fulfillment) => {
            let (message, key) = if purchase_type == "subscription" {
                ("Subscription activated successfully.", "subscription")
            } else {
                ("Pay-per-view rental unlocked successfully.", "ppv")
            };
            Ok(Json(json!({
            "status": true,
            "message": message,
            "data": {key: fulfillment},
        }))
        .into_response())
        },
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

async fn load_fulfilled_purchase(
    purchase_type: &str,
    id: Option<i64>,
    user_id: i64,
) -> laravel::Result<Option<Value>> {
    if purchase_type == "subscription" {
        let Some(id) = id else { return Ok(None); };
        let Some(mut subscription) = db::table("subscriptions")
            .select(["*"])
            .filter(col("id").eq(id))
            .filter(col("user_id").eq(user_id))
            .first::<Value>()
            .await? else {
                return Ok(None);
            };
        add_subscription_resource_fields(&mut subscription);
        return Ok(Some(subscription));
    }
    load_fulfilled_rental(id, user_id).await
}

#[derive(db::FromRow)]
struct CurrentSubscription {
    id: i64,
    plan_id: Option<i64>,
    end_date: Option<String>,
    is_trial: Option<i64>,
}

#[derive(db::FromRow)]
struct ActiveSubscription {
    id: i64,
    identifier: Option<String>,
}

#[derive(db::FromRow)]
struct GovernedPeriod {
    id: String,
    user_id: i64,
    subscription_id: Option<i64>,
    period_start_at: String,
    period_end_at: String,
}

pub(super) async fn fulfill_subscription(
    payment: &VerifiedPaymentRecord,
    metadata: &Map<String, Value>,
    transaction_id: &str,
    payment_type: &str,
    now: &str,
) -> laravel::Result<Option<Value>> {
    #[derive(db::FromRow)]
    struct CustomerLock { id: i64 }
    #[derive(db::FromRow)]
    struct ActivePlan { id: i64 }

    let user: Option<CustomerLock> = db::table("users")
        .select(["id"])
        .filter(col("id").eq(payment.user_id))
        .lock_for_update()
        .first()
        .await?;
    if user.as_ref().is_none_or(|user| user.id != payment.user_id) {
        return Ok(None);
    }
    let Some(plan_snapshot) = commercial::snapshot_for_plan(payment.purchase_id, "en").await? else {
        return Ok(None);
    };
    let active_plan: Option<ActivePlan> = db::table("plan")
        .select(["id"])
        .filter(col("id").eq(payment.purchase_id))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    if active_plan.as_ref().is_none_or(|plan| plan.id != payment.purchase_id) {
        return Ok(None);
    }
    let duration_value = plan_snapshot
        .get("duration_value")
        .and_then(Value::as_i64)
        .unwrap_or(1)
        .max(1);
    let duration = plan_snapshot.get("duration").and_then(Value::as_str).unwrap_or("day");
    let now_zoned = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", now)
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map_err(|error| laravel::Error::msg(format!("Subscription date could not be parsed: {error}")))?;
    let current: Option<CurrentSubscription> = db::table("subscriptions")
        .select(["id", "plan_id", "end_date", "is_trial"])
        .filter(col("user_id").eq(payment.user_id))
        .filter(col("status").eq("active"))
        .filter(col("end_date").gt(now))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .lock_for_update()
        .first()
        .await?;
    let has_paid_history = if let Some(current) = current.as_ref() {
        db::table("subscriptions_transactions")
            .filter(col("subscriptions_id").eq(current.id))
            .filter(col("payment_status").eq("paid"))
            .filter(col("deleted_at").is_null())
            .exists()
            .await?
    } else {
        false
    };
    let amount = payment.amount_minor as f64 / 100.0;
    let same_plan_renewal = current.as_ref().is_some_and(|current| {
        has_paid_history
            && amount > 0.0
            && current.plan_id == Some(payment.purchase_id)
            && current.is_trial.unwrap_or(0) == 0
            && current.end_date.is_some()
    });
    let start_date = if same_plan_renewal {
        current.as_ref().and_then(|current| current.end_date.as_deref()).unwrap_or(now)
    } else {
        now
    };
    let start_zoned = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", start_date)
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map_err(|error| laravel::Error::msg(format!("Subscription start date could not be parsed: {error}")))?;
    let span = match duration {
        "month" => jiff::Span::new().months(duration_value),
        "year" => jiff::Span::new().years(duration_value),
        "week" => jiff::Span::new().weeks(duration_value),
        _ => jiff::Span::new().days(duration_value),
    };
    let end_zoned = start_zoned
        .checked_add(span)
        .map_err(|error| laravel::Error::msg(format!("Subscription expiration could not be calculated: {error}")))?;
    let start_text = start_zoned.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let end_text = end_zoned.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let promotion_id = metadata.get("promotion_id").and_then(Value::as_i64);
    let subscription_id = if same_plan_renewal {
        let current = current.as_ref().expect("same-plan renewal has a current subscription");
        let previous_end = current.end_date.as_deref().unwrap_or(now);
        db::table("subscriptions")
            .filter(col("id").eq(current.id))
            .filter(col("user_id").eq(payment.user_id))
            .update(db::values! {
                end_date: end_text.clone(),
                status: "active",
                cancel_at_period_end: false,
                cancelled_at: Option::<String>::None,
                cancellation_reason: Option::<String>::None,
                updated_at: now,
            })
            .await?;
        let previous = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", previous_end)
            .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
            .map_err(|error| laravel::Error::msg(format!("Subscription renewal boundary could not be parsed: {error}")))?;
        let extension_seconds = end_zoned.timestamp().as_second() - previous.timestamp().as_second();
        if extension_seconds > 0 {
            shift_governed_grants(payment.user_id, previous_end, extension_seconds, now_zoned.clone()).await?;
        }
        current.id
    } else {
        preserve_governed_grants(payment.user_id, &end_zoned, now_zoned.clone()).await?;
        let active: Vec<ActiveSubscription> = db::table("subscriptions")
            .select(["id", "identifier"])
            .filter(col("user_id").eq(payment.user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        for row in active.into_iter().filter(|row| {
            !row.identifier.as_deref().is_some_and(|identifier| identifier.starts_with("governed:"))
        }) {
            db::table("subscriptions")
                .filter(col("id").eq(row.id))
                .update(db::values! { status: "inactive", updated_at: now })
                .await?;
        }
        let snapshot = json!([plan_snapshot]);
        db::table("subscriptions")
            .insert_get_id(db::values! {
                plan_id: payment.purchase_id,
                user_id: payment.user_id,
                start_date: start_text.clone(),
                end_date: end_text.clone(),
                status: "active",
                is_trial: false,
                amount: plan_snapshot.get("price").and_then(Value::as_f64).unwrap_or(0.0),
                discount_percentage: plan_snapshot.get("discount_percentage").and_then(Value::as_f64).unwrap_or(0.0),
                total_amount: amount,
                name: plan_snapshot.get("name").and_then(Value::as_str).unwrap_or("Subscription"),
                identifier: plan_snapshot.get("identifier").and_then(Value::as_str),
                r#type: duration,
                duration: duration_value,
                level: plan_snapshot.get("level").and_then(Value::as_i64).unwrap_or(0),
                plan_type: snapshot.to_string(),
                coupon_id: promotion_id,
                created_at: now,
                updated_at: now,
            }, "id")
            .await?
    };
    db::table("subscriptions_transactions")
        .insert(db::values! {
            subscriptions_id: subscription_id,
            user_id: payment.user_id,
            amount: amount,
            currency_code: payment.currency.to_ascii_uppercase(),
            payment_type: payment_type,
            payment_status: "paid",
            transaction_id: transaction_id,
            created_at: now,
            updated_at: now,
        })
        .await?;
    db::table("subscription_entitlement_periods")
        .insert(db::values! {
            verified_payment_id: payment.id,
            subscription_id: subscription_id,
            user_id: payment.user_id,
            duration_seconds: (end_zoned.timestamp().as_second() - start_zoned.timestamp().as_second()).max(0),
            period_start_at: start_text.clone(),
            period_end_at: end_text.clone(),
            created_at: now,
            updated_at: now,
        })
        .await?;
    db::table("users")
        .filter(col("id").eq(payment.user_id))
        .update(db::values! { is_subscribe: 1 })
        .await?;
    let coupon_reservation = metadata.get("coupon_reservation").and_then(Value::as_str);
    if promotion_id.is_some() || coupon_reservation.is_some() {
        subscription_checkout::consume_coupon(
            coupon_reservation,
            promotion_id.unwrap_or(0),
            payment.user_id,
            subscription_id,
        )
        .await?;
    }
    let Some(mut subscription) = db::table("subscriptions")
        .select(["*"])
        .filter(col("id").eq(subscription_id))
        .filter(col("user_id").eq(payment.user_id))
        .first::<Value>()
        .await? else {
            return Ok(None);
        };
    add_subscription_resource_fields(&mut subscription);
    Ok(Some(subscription))
}

/// Match the extra field appended by PHP's SubscriptionResource.
pub(super) fn add_subscription_resource_fields(subscription: &mut Value) {
    let Some(fields) = subscription.as_object_mut() else {
        return;
    };
    let amount = fields.get("amount").and_then(number_as_f64).unwrap_or(0.0);
    let discount_percentage = fields
        .get("discount_percentage")
        .and_then(number_as_f64)
        .unwrap_or(0.0);
    fields.insert("discount_amount".into(), json!((amount / 100.0) * discount_percentage));
}

fn number_as_f64(value: &Value) -> Option<f64> {
    value.as_f64().or_else(|| value.as_str()?.parse::<f64>().ok())
}

async fn preserve_governed_grants(user_id: i64, paid_end: &jiff::Zoned, now: jiff::Zoned) -> laravel::Result<()> {
    let grants: Vec<GovernedPeriod> = db::table("governed_entitlement_periods")
        .select(["id", "user_id", "subscription_id", "period_start_at", "period_end_at"])
        .filter(col("user_id").eq(user_id))
        .filter(col("revoked_at").is_null())
        .filter(col("period_end_at").gt(now.strftime("%Y-%m-%d %H:%M:%S").to_string()))
        .order_by(col("period_start_at").asc())
        .lock_for_update()
        .get()
        .await?;
    let mut cursor = paid_end.clone();
    for grant in grants {
        let start = parse_zoned(&grant.period_start_at)?;
        let end = parse_zoned(&grant.period_end_at)?;
        if start.timestamp() < paid_end.timestamp() {
            let effective = if start.timestamp() > now.timestamp() { start } else { now.clone() };
            let seconds = (end.timestamp().as_second() - effective.timestamp().as_second()).max(0);
            if seconds == 0 { continue; }
            let next_end = cursor.checked_add(jiff::SignedDuration::from_secs(seconds))
                .map_err(|error| laravel::Error::msg(format!("Governed entitlement could not be rescheduled: {error}")))?;
            update_governed_grant(&grant, &cursor, &next_end, now.strftime("%Y-%m-%d %H:%M:%S").to_string()).await?;
            cursor = next_end;
        } else if start.timestamp() < cursor.timestamp() {
            let seconds = (end.timestamp().as_second() - start.timestamp().as_second()).max(0);
            let next_end = cursor.checked_add(jiff::SignedDuration::from_secs(seconds))
                .map_err(|error| laravel::Error::msg(format!("Governed entitlement could not be rescheduled: {error}")))?;
            update_governed_grant(&grant, &cursor, &next_end, now.strftime("%Y-%m-%d %H:%M:%S").to_string()).await?;
            cursor = next_end;
        } else {
            cursor = end;
        }
    }
    Ok(())
}

async fn shift_governed_grants(user_id: i64, boundary: &str, seconds: i64, now: jiff::Zoned) -> laravel::Result<()> {
    let grants: Vec<GovernedPeriod> = db::table("governed_entitlement_periods")
        .select(["id", "user_id", "subscription_id", "period_start_at", "period_end_at"])
        .filter(col("user_id").eq(user_id))
        .filter(col("revoked_at").is_null())
        .filter(col("period_start_at").ge(boundary))
        .order_by(col("period_start_at").asc())
        .lock_for_update()
        .get()
        .await?;
    for grant in grants {
        let start = parse_zoned(&grant.period_start_at)?;
        let end = parse_zoned(&grant.period_end_at)?;
        let shifted_start = start.checked_add(jiff::SignedDuration::from_secs(seconds))
            .map_err(|error| laravel::Error::msg(format!("Governed entitlement could not be shifted: {error}")))?;
        let shifted_end = end.checked_add(jiff::SignedDuration::from_secs(seconds))
            .map_err(|error| laravel::Error::msg(format!("Governed entitlement could not be shifted: {error}")))?;
        update_governed_grant(&grant, &shifted_start, &shifted_end, now.strftime("%Y-%m-%d %H:%M:%S").to_string()).await?;
    }
    Ok(())
}

async fn update_governed_grant(
    grant: &GovernedPeriod,
    start: &jiff::Zoned,
    end: &jiff::Zoned,
    now: String,
) -> laravel::Result<()> {
    let start_text = start.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let end_text = end.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let status = if start.timestamp() <= parse_zoned(&now)?.timestamp() { "active" } else { "scheduled" };
    db::table("governed_entitlement_periods")
        .filter(col("id").eq(&grant.id))
        .update(db::values! { period_start_at: start_text.clone(), period_end_at: end_text.clone(), updated_at: now.clone() })
        .await?;
    if let Some(subscription_id) = grant.subscription_id {
        db::table("subscriptions")
            .filter(col("id").eq(subscription_id))
            .filter(col("user_id").eq(grant.user_id))
            .update(db::values! { start_date: start_text, end_date: end_text, status: status, updated_at: now })
            .await?;
    }
    Ok(())
}

fn parse_zoned(value: &str) -> laravel::Result<jiff::Zoned> {
    jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", value)
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map_err(|error| laravel::Error::msg(format!("Stored entitlement date could not be parsed: {error}")))
}

async fn load_fulfilled_rental(id: Option<i64>, user_id: i64) -> laravel::Result<Option<Value>> {
    let Some(id) = id else {
        return Ok(None);
    };
    #[derive(db::FromRow)]
    struct Rental {
        id: i64,
        user_id: i64,
        movie_id: String,
        r#type: String,
        content_price: Option<f64>,
        price: Option<f64>,
        discount_percentage: Option<f64>,
        first_play_date: Option<String>,
        view_expiry_date: Option<String>,
        access_duration: Option<i64>,
        available_for: Option<String>,
        created_at: Option<String>,
        updated_at: Option<String>,
    }
    let row: Option<Rental> = db::table("pay_per_views")
        .select([
            "id",
            "user_id",
            "movie_id",
            "type",
            "content_price",
            "price",
            "discount_percentage",
            "first_play_date",
            "view_expiry_date",
            "access_duration",
            "available_for",
            "created_at",
            "updated_at",
        ])
        .filter(col("id").eq(id))
        .filter(col("user_id").eq(user_id))
        .first()
        .await?;
    Ok(row.map(|r| {
        json!({
            "id":r.id, "user_id":r.user_id, "movie_id":r.movie_id, "type":r.r#type,
            "content_price":r.content_price, "price":r.price, "discount_percentage":r.discount_percentage,
            "first_play_date":r.first_play_date, "view_expiry_date":r.view_expiry_date,
            "access_duration":r.access_duration, "available_for":r.available_for,
            "created_at":r.created_at, "updated_at":r.updated_at,
        })
    }))
}

#[derive(db::FromRow)]
struct LockedProviderState {
    id: i64,
    fulfilled_at: Option<String>,
    gateway_metadata: Option<String>,
}

async fn record_provider_state(
    payment_id: i64,
    user_id: i64,
    state: &str,
    detail: Option<&str>,
    detail_key: Option<&str>,
) -> laravel::Result<bool> {
    db::transaction(async |_| {
        let row: Option<LockedProviderState> = db::table("verified_payments")
            .select(["id", "fulfilled_at", "gateway_metadata"])
            .filter(col("id").eq(payment_id))
            .filter(col("user_id").eq(user_id))
            .lock_for_update()
            .first()
            .await?;
        let Some(row) = row else {
            return Ok(false);
        };
        if row.fulfilled_at.is_some() {
            return Ok(false);
        }
        let mut metadata = decode_metadata(row.gateway_metadata.as_deref());
        let current = metadata.get("status").and_then(Value::as_str).unwrap_or("pending");
        if matches!(
            current,
            "verified" | "risk_held" | "risk_rejected" | "fulfilled" | "refunded"
        ) || (matches!(state, "failed" | "cancelled") && matches!(current, "failed" | "cancelled"))
        {
            return Ok(false);
        }
        metadata.insert("status".into(), json!(state));
        if let Some(detail) = detail.filter(|value| !value.is_empty()) {
            let key = detail_key.unwrap_or("last_provider_note");
            metadata.insert(key.into(), json!(detail.chars().take(255).collect::<String>()));
        }
        db::table("verified_payments")
            .filter(col("id").eq(row.id))
            .filter(col("user_id").eq(user_id))
            .update(db::values! {
                gateway_metadata: Value::Object(metadata),
                updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
            })
            .await?;
        Ok(true)
    })
    .await
}

async fn fetch_content_terms(content_id: i64, kind: &str) -> laravel::Result<Option<(f64, i64, Option<i64>)>> {
    #[derive(db::FromRow)]
    struct Terms {
        price: Option<f64>,
        available_for: Option<i64>,
        access_duration: Option<i64>,
    }
    let table = match kind {
        "movie" | "tvshow" => "entertainments",
        "episode" => "episodes",
        "video" => "videos",
        _ => return Ok(None),
    };
    let terms: Option<Terms> = db::table(table)
        .select(["price", "available_for", "access_duration"])
        .filter(col("id").eq(content_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    Ok(terms.map(|row| {
        (
            row.price.unwrap_or_default(),
            row.available_for.unwrap_or(2),
            row.access_duration,
        )
    }))
}

async fn fetch_provider_validation(
    tran_id: &str,
    val_id: Option<&str>,
    sandbox: bool,
    credentials: &(String, String),
) -> Result<Value, reqwest::Error> {
    let base = if sandbox {
        "https://sandbox.sslcommerz.com"
    } else {
        "https://securepay.sslcommerz.com"
    };
    let endpoint = if val_id.is_some() {
        "validationserverAPI.php"
    } else {
        "merchantTransIDvalidationAPI.php"
    };
    let mut params = HashMap::from([
        ("store_id", credentials.0.as_str()),
        ("store_passwd", credentials.1.as_str()),
        ("format", "json"),
    ]);
    if let Some(val_id) = val_id {
        params.insert("val_id", val_id);
    } else {
        params.insert("tran_id", tran_id);
    }
    let client = reqwest::Client::builder()
        .connect_timeout(std::time::Duration::from_secs(8))
        .timeout(std::time::Duration::from_secs(15))
        .build()?;
    let response = client
        .get(format!("{base}/validator/api/{endpoint}"))
        .query(&params)
        .send()
        .await?
        .error_for_status()?;
    let value: Value = response.json().await?;
    Ok(if let Value::Array(items) = &value {
        items.first().cloned().unwrap_or(Value::Null)
    } else {
        value
    })
}

async fn resolve_transaction_credentials(
    sandbox: bool,
    required_store_id: &str,
) -> laravel::Result<Option<(String, String)>> {
    let scope = if sandbox { "sandbox" } else { "live" };
    let prefix = if sandbox {
        "SSLCOMMERZ_SANDBOX"
    } else {
        "SSLCOMMERZ_LIVE"
    };
    let names = [
        format!("sslcommerz_{scope}_store_id"),
        format!("sslcommerz_{scope}_store_password"),
        format!("sslcommerz_{scope}_previous_store_id"),
        format!("sslcommerz_{scope}_previous_store_password"),
        format!("sslcommerz_{scope}_credential_history"),
        "sslcommerz_store_id".into(),
        "sslcommerz_store_password".into(),
    ];
    let rows: Vec<PaymentSetting> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(names))
        .get()
        .await?;
    let settings: HashMap<String, String> = rows
        .into_iter()
        .filter_map(|row| row.val.map(|value| (row.name, value)))
        .collect();
    let active_id = settings
        .get(&format!("sslcommerz_{scope}_store_id"))
        .filter(|value| !value.trim().is_empty())
        .cloned()
        .or_else(|| std::env::var(format!("{prefix}_STORE_ID")).ok());
    if active_id.as_deref() == Some(required_store_id)
        && let Some(password) = resolve_setting_secret(
            &settings,
            &format!("sslcommerz_{scope}_store_password"),
            &format!("{prefix}_STORE_PASSWORD"),
        )
    {
        return Ok(Some((required_store_id.to_owned(), password)));
    }
    let previous_id_key = format!("sslcommerz_{scope}_previous_store_id");
    let previous_pass_key = format!("sslcommerz_{scope}_previous_store_password");
    if settings
        .get(&previous_id_key)
        .is_some_and(|id| !id.trim().is_empty() && id == required_store_id)
        && let Some(password) = settings
            .get(&previous_pass_key)
            .filter(|value| !value.trim().is_empty())
            .and_then(|value| decrypt_setting(value).ok())
    {
        return Ok(Some((required_store_id.to_owned(), password)));
    }
    let history_key = format!("sslcommerz_{scope}_credential_history");
    if let Some(history) = settings.get(&history_key).and_then(|value| decrypt_setting(value).ok())
        && let Ok(history) = serde_json::from_str::<HashMap<String, String>>(&history)
        && let Some(password) = history.get(required_store_id).filter(|value| !value.trim().is_empty())
    {
        return Ok(Some((required_store_id.to_owned(), password.clone())));
    }
    let configured_environment = std::env::var("SSLCOMMERZ_SANDBOX")
        .ok()
        .is_none_or(|value| is_truthy(&value));
    if configured_environment == sandbox
        && settings
            .get("sslcommerz_store_id")
            .is_some_and(|id| !id.trim().is_empty() && id == required_store_id)
    {
        if let Some(password) = settings
            .get("sslcommerz_store_password")
            .and_then(|value| decrypt_setting(value).ok())
        {
            return Ok(Some((required_store_id.to_owned(), password)));
        }
        if let Ok(password) = std::env::var("SSLCOMMERZ_STORE_PASSWORD") {
            return Ok(Some((required_store_id.to_owned(), password)));
        }
    }
    Ok(None)
}

fn resolve_setting_secret(
    settings: &HashMap<String, String>,
    setting_key: &str,
    environment_key: &str,
) -> Option<String> {
    if let Some(value) = settings.get(setting_key).filter(|value| !value.trim().is_empty()) {
        return decrypt_setting(value).ok();
    }
    std::env::var(environment_key)
        .ok()
        .filter(|value| !value.trim().is_empty())
}

fn decrypt_setting(value: &str) -> Result<String, &'static str> {
    crate::config::laravel_encryption::decrypt_string(
        value,
        &std::env::var("APP_KEY").map_err(|_| "APP_KEY is missing")?,
    )
}

fn normalize_provider_validation(
    value: Value,
    expected_tran_id: &str,
    expected_val_id: Option<&str>,
) -> Option<ProviderValidation> {
    let object = value.as_object()?;
    let status = object.get("status")?.as_str()?.trim().to_ascii_uppercase();
    let tran_id = object
        .get("tran_id")
        .and_then(Value::as_str)
        .unwrap_or("")
        .trim()
        .to_owned();
    let provider_val_id = object
        .get("val_id")
        .and_then(Value::as_str)
        .unwrap_or("")
        .trim()
        .to_owned();
    if (!tran_id.is_empty() && tran_id != expected_tran_id)
        || (matches!(
            status.as_str(),
            "VALID" | "VALIDATED" | "FAILED" | "CANCELLED" | "EXPIRED"
        ) && tran_id != expected_tran_id)
        || (expected_val_id.is_some_and(|expected| !provider_val_id.is_empty() && expected != provider_val_id))
    {
        return None;
    }
    if !matches!(
        status.as_str(),
        "VALID" | "VALIDATED" | "FAILED" | "CANCELLED" | "EXPIRED" | "UNATTEMPTED"
    ) {
        return None;
    }
    let currency = object
        .get("currency_type")
        .or_else(|| object.get("currency"))
        .and_then(Value::as_str)
        .map(|value| value.trim().to_ascii_uppercase())
        .filter(|value| !value.is_empty());
    let amount_minor = object
        .get("currency_amount")
        .or_else(|| object.get("amount"))
        .and_then(parse_decimal_minor);
    if matches!(status.as_str(), "VALID" | "VALIDATED") && (currency.is_none() || amount_minor.is_none()) {
        return None;
    }
    Some(ProviderValidation {
        status,
        validation_id: if expected_val_id.is_some() {
            expected_val_id.unwrap_or_default().to_owned()
        } else {
            provider_val_id
        },
        currency,
        amount_minor,
        risk_level: object.get("risk_level").and_then(Value::as_i64).unwrap_or(0),
        bank_tran_id: object
            .get("bank_tran_id")
            .and_then(Value::as_str)
            .unwrap_or("")
            .to_owned(),
        card_type: object
            .get("card_type")
            .and_then(Value::as_str)
            .map(|value| value.chars().take(64).collect()),
        risk_title: object.get("risk_title").and_then(Value::as_str).map(str::to_owned),
        tran_date: object.get("tran_date").and_then(Value::as_str).map(str::to_owned),
        error: object
            .get("error")
            .and_then(Value::as_str)
            .map(|value| value.chars().take(255).collect()),
    })
}

fn parse_decimal_minor(value: &Value) -> Option<i64> {
    let raw = match value {
        Value::String(value) => value.trim().to_owned(),
        Value::Number(value) => value.to_string(),
        _ => return None,
    };
    if raw.contains(['e', 'E']) {
        return None;
    }
    if !raw.bytes().all(|byte| byte.is_ascii_digit() || byte == b'.') {
        return None;
    }
    let mut parts = raw.split('.');
    let whole_text = parts.next()?;
    if whole_text.is_empty() || (whole_text.len() > 1 && whole_text.starts_with('0')) {
        return None;
    }
    let whole = whole_text.parse::<i64>().ok()?;
    let fraction = parts.next().unwrap_or("");
    if parts.next().is_some() || fraction.len() > 2 || !fraction.bytes().all(|byte| byte.is_ascii_digit()) {
        return None;
    }
    let fraction = match fraction.len() {
        0 => 0,
        1 => fraction.parse::<i64>().ok()? * 10,
        2 => fraction.parse::<i64>().ok()?,
        _ => return None,
    };
    whole.checked_mul(100)?.checked_add(fraction)
}

fn decode_metadata(raw: Option<&str>) -> Map<String, Value> {
    raw.and_then(|raw| serde_json::from_str::<Value>(raw).ok())
        .and_then(|value| value.as_object().cloned())
        .unwrap_or_default()
}

fn is_truthy(value: &str) -> bool {
    matches!(value.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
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

#[cfg(test)]
mod tests {
    use super::{normalize_provider_validation, parse_decimal_minor};
    use serde_json::json;

    #[test]
    fn revocation_overrides_fulfillment() {
        assert!(super::revoked(&json!({"status":"refunded"})));
        assert!(super::revoked(&json!({"status":"fulfilled","entitlement_revoked_at":"2026-01-01"})));
        assert!(!super::revoked(&json!({"status":"fulfilled","entitlement_revoked_at":null})));
    }

    #[test]
    fn provider_amounts_are_parsed_without_float_rounding() {
        assert_eq!(parse_decimal_minor(&json!("123.45")), Some(12345));
        assert_eq!(parse_decimal_minor(&json!("123")), Some(12300));
        assert_eq!(parse_decimal_minor(&json!("1.234")), None);
        assert_eq!(parse_decimal_minor(&json!("1e2")), None);
        assert_eq!(parse_decimal_minor(&json!("-1.00")), None);
    }

    #[test]
    fn provider_validation_requires_matching_transaction_and_amount_evidence() {
        let valid = json!({"status":"VALID","tran_id":"SSLCZ-1","val_id":"VAL-1","currency_type":"BDT","currency_amount":"10.00"});
        assert!(normalize_provider_validation(valid.clone(), "SSLCZ-1", Some("VAL-1")).is_some());
        assert!(normalize_provider_validation(valid.clone(), "SSLCZ-2", Some("VAL-1")).is_none());
        assert!(normalize_provider_validation(valid.clone(), "SSLCZ-1", Some("VAL-2")).is_none());
        assert!(
            normalize_provider_validation(json!({"status":"VALID","tran_id":"SSLCZ-1"}), "SSLCZ-1", None).is_none()
        );
        assert!(normalize_provider_validation(json!({"status":"UNATTEMPTED"}), "SSLCZ-1", None).is_some());
        assert!(normalize_provider_validation(json!({"status":"FAILED"}), "SSLCZ-1", None).is_none());
    }
}
