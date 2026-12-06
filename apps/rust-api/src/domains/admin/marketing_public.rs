use axum::{
    extract::{Path, State},
    routing::get,
    Json, Router,
};
use serde_json::{json, Value};
use sqlx::{types::chrono::NaiveDateTime, FromRow};

use crate::{ApiError, AppState};

pub fn router() -> Router<AppState> {
    Router::new()
        .route(
            "/api/v3/marketing/featured-collections",
            get(featured_collections),
        )
        .route("/api/v3/marketing/campaigns/{slug}", get(campaign_landing))
}

#[derive(FromRow)]
struct CampaignRow {
    name: String,
    body: String,
    call_to_action: Option<String>,
    destination_url: Option<String>,
    featured_content: Option<String>,
    landing_page: Option<String>,
    coupon_id: Option<i64>,
    expires_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
struct CollectionRow {
    id: i64,
    name: String,
    slug: Option<String>,
    featured_content: Option<String>,
    published_at: Option<NaiveDateTime>,
    expires_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
struct CouponRow {
    code: String,
    discount_type: String,
    discount: String,
}

async fn featured_collections(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    let rows: Vec<CollectionRow> = sqlx::query_as(
        "SELECT id, name, slug, CAST(featured_content AS CHAR) AS featured_content, published_at, expires_at \
         FROM marketing_campaigns WHERE kind = 'featured_collection' AND status = 'published' \
         AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY published_at DESC LIMIT 20",
    )
    .fetch_all(&state.pool)
    .await?;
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
    Ok(Json(json!({"data": data})))
}

async fn campaign_landing(
    State(state): State<AppState>,
    Path(slug): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let campaign: CampaignRow = sqlx::query_as(
        "SELECT name, body, call_to_action, destination_url, CAST(featured_content AS CHAR) AS featured_content, \
         CAST(landing_page AS CHAR) AS landing_page, coupon_id, expires_at FROM marketing_campaigns \
         WHERE slug = ? AND kind IN ('landing_page', 'promotion') AND status = 'published' \
         AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1",
    )
    .bind(slug)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    let coupon = if let Some(coupon_id) = campaign.coupon_id {
        let row: CouponRow = sqlx::query_as(
            "SELECT code, discount_type, CAST(discount AS CHAR) AS discount FROM coupons \
             WHERE id = ? AND status = 1 AND deleted_at IS NULL \
             AND (start_date IS NULL OR start_date <= CURRENT_DATE()) \
             AND (expire_date IS NULL OR expire_date >= CURRENT_DATE()) LIMIT 1",
        )
        .bind(coupon_id)
        .fetch_optional(&state.pool)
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
    Ok(Json(json!({"data": {
        "name": campaign.name,
        "headline": headline,
        "description": description,
        "hero_image": landing.get("hero_image").cloned(),
        "call_to_action": campaign.call_to_action,
        "destination_url": campaign.destination_url,
        "featured_content": parsed_json(campaign.featured_content.as_deref()).unwrap_or_else(|| json!([])),
        "coupon": coupon,
        "expires_at": timestamp(campaign.expires_at),
    }})))
}

fn parsed_json(raw: Option<&str>) -> Option<Value> {
    raw.and_then(|raw| serde_json::from_str(raw).ok())
}

fn timestamp(value: Option<NaiveDateTime>) -> Option<String> {
    value.map(|value| value.format("%Y-%m-%dT%H:%M:%S%.6fZ").to_string())
}
