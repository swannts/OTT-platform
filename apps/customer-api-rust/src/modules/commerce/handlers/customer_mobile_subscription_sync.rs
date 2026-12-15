use std::str::FromStr;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};

use crate::modules::authentication::resolve_authenticated_customer;

use super::pay_per_view_verification::{self, VerifiedPaymentRecord};

#[derive(db::FromRow)]
struct Setting {
    val: Option<String>,
}

#[derive(db::FromRow)]
struct MobilePlan {
    id: i64,
    apple_identifier: Option<String>,
    android_identifier: Option<String>,
}

/// Reconcile the authenticated customer's Apple/Google purchase through the
/// RevenueCat server API. No receipt, plan, amount, or entitlement is accepted
/// from the client.
pub async fn sync(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Authentication is required."));
    };
    if !std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty()) {
        return Ok(api_error(
            StatusCode::SERVICE_UNAVAILABLE,
            "Subscription synchronization is not configured.",
        ));
    }
    let Some(api_key) = std::env::var("REVENUECAT_API_KEY")
        .ok()
        .filter(|value| !value.trim().is_empty())
    else {
        return Ok(sync_failed());
    };
    let Some(entitlement_id) = db::table("settings")
        .select(["val"])
        .filter(col("name").eq("iap_entitlement_id"))
        .first::<Setting>()
        .await?
        .and_then(|setting| setting.val)
        .filter(|value| !value.trim().is_empty())
    else {
        return Ok(sync_failed());
    };

    let client = reqwest::Client::builder()
        .connect_timeout(std::time::Duration::from_secs(3))
        .timeout(std::time::Duration::from_secs(8))
        .build()
        .map_err(|error| laravel::Error::msg(format!("RevenueCat client could not be configured: {error}")))?;
    let response = match client
        .get(format!("https://api.revenuecat.com/v1/subscribers/{user_id}"))
        .bearer_auth(api_key)
        .header(reqwest::header::ACCEPT, "application/json")
        .send()
        .await
    {
        Ok(response) => response,
        Err(_) => return Ok(sync_failed()),
    };
    if response.status() == reqwest::StatusCode::NOT_FOUND {
        let data = deactivate(user_id).await?;
        return Ok(success_response(
            json!({ "has_active_subscription": data.is_some(), "subscription": data }),
        ));
    }
    if !response.status().is_success() {
        return Ok(sync_failed());
    }
    let payload: Value = match response.json().await {
        Ok(value) => value,
        Err(_) => return Ok(sync_failed()),
    };
    let entitlement = payload
        .pointer("/subscriber/entitlements")
        .and_then(|value| value.get(&entitlement_id));
    let Some(entitlement) = entitlement else {
        let data = deactivate(user_id).await?;
        return Ok(success_response(
            json!({ "has_active_subscription": data.is_some(), "subscription": data }),
        ));
    };
    let product = entitlement
        .get("product_identifier")
        .and_then(Value::as_str)
        .unwrap_or("")
        .trim();
    if product.is_empty() {
        return Ok(sync_failed());
    }
    let expiration = match entitlement.get("expires_date").and_then(Value::as_str) {
        Some(value) if !value.is_empty() => match parse_store_date(value) {
            Some((db_value, timestamp)) if timestamp > jiff::Timestamp::now() => Some((db_value, timestamp)),
            Some(_) => {
                let data = deactivate(user_id).await?;
                return Ok(success_response(
                    json!({ "has_active_subscription": data.is_some(), "subscription": data }),
                ));
            }
            None => return Ok(sync_failed()),
        },
        _ => None,
    };
    let purchase_date = entitlement
        .get("purchase_date")
        .and_then(Value::as_str)
        .and_then(parse_store_date)
        .map(|(date, _)| date);
    let product_base = product.split(':').next().unwrap_or(product);
    let plans: Vec<MobilePlan> = db::table("plan")
        .select(["id", "apple_identifier", "android_identifier"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    let Some(plan) = plans.into_iter().find(|plan| {
        plan.apple_identifier.as_deref() == Some(product)
            || plan.android_identifier.as_deref() == Some(product)
            || plan.android_identifier.as_deref() == Some(product_base)
    }) else {
        return Ok(sync_failed());
    };

    let expires_key = expiration
        .as_ref()
        .map(|(date, _)| date.replace(['-', ':', ' '], ""))
        .unwrap_or_else(|| "lifetime".into());
    let digest = hex::encode(Sha256::digest(format!("{product}|{expires_key}").as_bytes()));
    let provider_reference = format!("rc_{user_id}_{}", &digest[..32]);
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let metadata = json!({ "status": "verified", "provider": "revenuecat", "product_identifier": product });
    let result = db::transaction(async |_| {
        let customer: Option<Value> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        if customer.is_none() {
            return Ok(None);
        }
        let existing: Option<VerifiedPaymentRecord> = db::table("verified_payments")
            .select(["id", "user_id", "purchase_type", "purchase_id", "amount_minor", "currency", "fulfillment_id", "fulfilled_at", "val_id", "bank_tran_id", "risk_level", "gateway_metadata"])
            .filter(col("gateway").eq("revenuecat"))
            .filter(col("provider_reference").eq(&provider_reference))
            .filter(col("user_id").eq(user_id))
            .lock_for_update()
            .first()
            .await?;
        let payment = if let Some(payment) = existing {
            payment
        } else {
            let payment_id = db::table("verified_payments")
                .insert_get_id(db::values! {
                    gateway: "revenuecat",
                    provider_reference: provider_reference.clone(),
                    user_id: user_id,
                    purchase_type: "subscription",
                    purchase_id: plan.id.to_string(),
                    amount_minor: 0_i64,
                    currency: "USD",
                    gateway_metadata: metadata.clone(),
                    created_at: now.clone(),
                    updated_at: now.clone(),
                }, "id")
                .await?;
            db::table("verified_payments")
                .select(["id", "user_id", "purchase_type", "purchase_id", "amount_minor", "currency", "fulfillment_id", "fulfilled_at", "val_id", "bank_tran_id", "risk_level", "gateway_metadata"])
                .filter(col("id").eq(payment_id))
                .first::<VerifiedPaymentRecord>()
                .await?
                .ok_or_else(|| laravel::Error::msg("RevenueCat payment record could not be loaded."))?
        };
        if payment.purchase_type != "subscription" || payment.purchase_id != plan.id.to_string() {
            return Ok(None);
        }
        let subscription_id = if payment.fulfilled_at.is_some() {
            payment.fulfillment_id
        } else {
            let Some(mut subscription) = pay_per_view_verification::fulfill_subscription(
                &payment,
                metadata.as_object().expect("metadata is an object"),
                &provider_reference,
                "revenuecat",
                &now,
            ).await? else { return Ok(None); };
            let id = subscription.get("id").and_then(Value::as_i64);
            if let Some(id) = id {
                db::table("verified_payments")
                    .filter(col("id").eq(payment.id))
                    .update(db::values! {
                        fulfillment_type: "subscription",
                        fulfillment_id: id,
                        fulfilled_at: now.clone(),
                        gateway_metadata: json!({ "status": "fulfilled", "provider": "revenuecat", "product_identifier": product }),
                        updated_at: now.clone(),
                    })
                    .await?;
                apply_store_dates(id, user_id, purchase_date.as_deref(), expiration.as_ref().map(|(date, _)| date.as_str()), &now).await?;
                if let Some(start) = purchase_date.as_deref() { subscription["start_date"] = json!(start); }
                subscription["end_date"] = expiration.as_ref().map(|(date, _)| json!(date)).unwrap_or(Value::Null);
                Some(id)
            } else { None }
        };
        if let Some(id) = subscription_id {
            if payment.fulfilled_at.is_some() {
                apply_store_dates(id, user_id, purchase_date.as_deref(), expiration.as_ref().map(|(date, _)| date.as_str()), &now).await?;
            }
            Ok(db::table("subscriptions")
                .select(["*"])
                .filter(col("id").eq(id))
                .filter(col("user_id").eq(user_id))
                .first::<Value>()
                .await?
                .map(|mut subscription| { pay_per_view_verification::add_subscription_resource_fields(&mut subscription); subscription }))
        } else { Ok(None) }
    }).await?;
    let Some(subscription) = result else {
        return Ok(sync_failed());
    };
    Ok(success_response(
        json!({ "has_active_subscription": true, "subscription": subscription }),
    ))
}

async fn apply_store_dates(
    id: i64,
    user_id: i64,
    start: Option<&str>,
    end: Option<&str>,
    now: &str,
) -> laravel::Result<()> {
    let mut values = db::values! { updated_at: now.to_owned() };
    if let Some(start) = start {
        values = values.set("start_date", start.to_owned());
    }
    values = values.set("end_date", end.map(str::to_owned));
    db::table("subscriptions")
        .filter(col("id").eq(id))
        .filter(col("user_id").eq(user_id))
        .update(values)
        .await?;
    Ok(())
}

async fn deactivate(user_id: i64) -> laravel::Result<Option<Value>> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        let mut mobile_subscription_ids: Vec<IdRow> = db::table("subscriptions_transactions")
            .select(["subscriptions_id AS id"])
            .filter(col("user_id").eq(user_id))
            .filter(col("payment_type").eq("revenuecat"))
            .get()
            .await?;
        let legacy_mobile_subscription_ids: Vec<IdRow> = db::table("subscriptions_transactions")
            .select(["subscriptions_id AS id"])
            .filter(col("user_id").eq(user_id))
            .filter(col("payment_type").eq("in_app_purchase"))
            .get()
            .await?;
        mobile_subscription_ids.extend(legacy_mobile_subscription_ids);
        for row in mobile_subscription_ids {
            db::table("subscriptions")
                .filter(col("user_id").eq(user_id))
                .filter(col("id").eq(row.id))
                .filter(col("status").eq("active"))
                .filter(col("deleted_at").is_null())
                .update(db::values! { status: "inactive", updated_at: now.clone() })
                .await?;
        }
        let active = db::table("subscriptions")
            .select(["*"])
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").desc())
            .first::<Value>()
            .await?;
        db::table("users")
            .filter(col("id").eq(user_id))
            .update(db::values! { is_subscribe: i64::from(active.is_some()), updated_at: now })
            .await?;
        Ok(active.map(|mut subscription| {
            pay_per_view_verification::add_subscription_resource_fields(&mut subscription);
            subscription
        }))
    })
    .await
}

fn parse_store_date(value: &str) -> Option<(String, jiff::Timestamp)> {
    let timestamp = jiff::Timestamp::from_str(value).ok()?;
    let zoned = timestamp.to_zoned(jiff::tz::TimeZone::UTC);
    Some((zoned.strftime("%Y-%m-%d %H:%M:%S").to_string(), timestamp))
}

#[derive(db::FromRow)]
struct IdRow {
    id: i64,
}

fn api_error(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

fn success_response(data: Value) -> Response {
    Json(json!({ "status": true, "data": data, "message": "In-app subscription status synchronized." })).into_response()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

fn sync_failed() -> Response {
    api_error(
        StatusCode::BAD_GATEWAY,
        "Unable to verify the current store subscription.",
    )
}

#[cfg(test)]
mod tests {
    use super::parse_store_date;

    #[test]
    fn converts_revenuecat_dates_to_utc_database_timestamps() {
        let (date, _) = parse_store_date("2026-12-14T17:30:00+05:30").unwrap();
        assert_eq!(date, "2026-12-14 12:00:00");
        assert!(parse_store_date("not-a-date").is_none());
    }
}
