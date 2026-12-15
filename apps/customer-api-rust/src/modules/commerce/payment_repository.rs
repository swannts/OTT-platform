use super::resources::add_subscription_resource_fields;
use laravel::db::{self, col};
use laravel::prelude::*;
use serde_json::Map;
use serde_json::{Value, json};

#[derive(db::FromRow, Clone)]
pub(super) struct VerifiedPaymentRecord {
    pub(super) id: i64,
    pub(super) user_id: i64,
    pub(super) purchase_type: String,
    pub(super) purchase_id: String,
    pub(super) amount_minor: i64,
    pub(super) currency: String,
    pub(super) fulfillment_id: Option<i64>,
    pub(super) fulfilled_at: Option<String>,
    pub(super) val_id: Option<String>,
    pub(super) bank_tran_id: Option<String>,
    pub(super) risk_level: Option<i64>,
    pub(super) gateway_metadata: Option<String>,
}

pub(super) async fn find_payment(
    user_id: i64,
    purchase_type: &str,
    tran_id: &str,
) -> laravel::Result<Option<VerifiedPaymentRecord>> {
    db::table("verified_payments")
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
        .await
}

pub(super) async fn lock_payment(id: i64, user_id: i64) -> laravel::Result<Option<VerifiedPaymentRecord>> {
    db::table("verified_payments")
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
        .filter(col("id").eq(id))
        .filter(col("user_id").eq(user_id))
        .lock_for_update()
        .first()
        .await
}

pub(super) async fn load_fulfilled_purchase(
    purchase_type: &str,
    id: Option<i64>,
    user_id: i64,
) -> laravel::Result<Option<Value>> {
    if purchase_type == "subscription" {
        let Some(id) = id else {
            return Ok(None);
        };
        return load_subscription(id, user_id).await;
    }
    load_fulfilled_rental(id, user_id).await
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

pub(super) async fn record_provider_state(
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

pub(super) async fn fetch_content_terms(
    content_id: &str,
    kind: &str,
) -> laravel::Result<Option<(f64, i64, Option<i64>)>> {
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

pub(super) fn decode_metadata(raw: Option<&str>) -> Map<String, Value> {
    raw.and_then(|raw| serde_json::from_str::<Value>(raw).ok())
        .and_then(|value| value.as_object().cloned())
        .unwrap_or_default()
}

pub(super) async fn load_subscription(id: i64, user_id: i64) -> laravel::Result<Option<Value>> {
    let Some(mut subscription) = db::table("subscriptions")
        .select(["*"])
        .filter(col("id").eq(id))
        .filter(col("user_id").eq(user_id))
        .first::<Value>()
        .await?
    else {
        return Ok(None);
    };
    add_subscription_resource_fields(&mut subscription);
    Ok(Some(subscription))
}

pub(super) async fn purchase_kind(user_id: i64, tran_id: &str) -> laravel::Result<Option<String>> {
    #[derive(db::FromRow)]
    struct PurchaseKind {
        purchase_type: String,
    }
    let row = db::table("verified_payments")
        .select(["purchase_type"])
        .filter(col("gateway").eq("sslcommerz"))
        .filter(col("provider_reference").eq(tran_id))
        .filter(col("user_id").eq(user_id))
        .first::<PurchaseKind>()
        .await?;
    Ok(row.map(|row| row.purchase_type))
}

pub(super) async fn insert_initiated_payment(
    provider_reference: &str,
    user_id: i64,
    purchase_type: &str,
    purchase_id: &str,
    amount_minor: i64,
    currency: &str,
    gateway_metadata: Value,
) -> laravel::Result<()> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("verified_payments")
        .insert(db::values! {
            gateway: "sslcommerz",
            provider_reference: provider_reference,
            user_id: user_id,
            purchase_type: purchase_type,
            purchase_id: purchase_id,
            amount_minor: amount_minor,
            currency: currency,
            gateway_metadata: gateway_metadata,
            created_at: now.clone(),
            updated_at: now,
        })
        .await?;
    Ok(())
}

pub(super) async fn update_payment_state(transaction_id: &str, metadata: Value) -> laravel::Result<()> {
    db::table("verified_payments")
        .filter(col("provider_reference").eq(transaction_id))
        .update(db::values! {
            gateway_metadata: metadata,
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    Ok(())
}
