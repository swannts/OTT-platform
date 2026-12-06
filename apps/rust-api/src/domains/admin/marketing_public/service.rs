use serde_json::{json, Value};
use sqlx::{types::chrono::NaiveDateTime, MySqlPool};

use crate::ApiError;

use super::repository;

pub async fn list_featured_collections(pool: &MySqlPool) -> Result<Value, ApiError> {
    let rows = repository::fetch_featured_collections(pool).await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|row| {
            json!({
                "id": row.id,
                "name": row.name,
                "slug": row.slug,
                "featured_content": parsed_json(row.featured_content.as_deref()),
                "published_at": timestamp(row.published_at),
                "expires_at": timestamp(row.expires_at),
            })
        })
        .collect();
    Ok(json!({"data": data}))
}

pub async fn get_campaign_landing(pool: &MySqlPool, slug: &str) -> Result<Value, ApiError> {
    let campaign = repository::fetch_published_campaign_by_slug(pool, slug)
        .await?
        .ok_or(ApiError::NotFound)?;

    let coupon = if let Some(coupon_id) = campaign.coupon_id {
        let row = repository::fetch_active_coupon_by_id(pool, coupon_id)
            .await?
            .ok_or(ApiError::NotFound)?;
        Some(
            json!({"code": row.code, "discount_type": row.discount_type, "discount": row.discount}),
        )
    } else {
        None
    };

    let landing = parsed_json(campaign.landing_page.as_deref()).unwrap_or(Value::Null);
    let headline = landing
        .get("headline")
        .filter(|value| !value.is_null())
        .cloned()
        .unwrap_or_else(|| json!(&campaign.name));
    let description = landing
        .get("description")
        .filter(|value| !value.is_null())
        .cloned()
        .unwrap_or_else(|| json!(&campaign.body));
    Ok(json!({"data": {
        "name": campaign.name,
        "headline": headline,
        "description": description,
        "hero_image": landing.get("hero_image").cloned(),
        "call_to_action": campaign.call_to_action,
        "destination_url": campaign.destination_url,
        "featured_content": parsed_json(campaign.featured_content.as_deref()).unwrap_or_else(|| json!([])),
        "coupon": coupon,
        "expires_at": timestamp(campaign.expires_at),
    }}))
}

fn parsed_json(raw: Option<&str>) -> Option<Value> {
    raw.and_then(|raw| serde_json::from_str(raw).ok())
}

fn timestamp(value: Option<NaiveDateTime>) -> Option<String> {
    value.map(|value| value.format("%Y-%m-%dT%H:%M:%S%.6fZ").to_string())
}
