use sqlx::MySqlPool;

use crate::ApiError;

use super::models::{CampaignRow, CollectionRow, CouponRow};

pub async fn fetch_featured_collections(pool: &MySqlPool) -> Result<Vec<CollectionRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, name, slug, CAST(featured_content AS CHAR) AS featured_content, published_at, expires_at \
         FROM marketing_campaigns WHERE kind = 'featured_collection' AND status = 'published' \
         AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY published_at DESC LIMIT 20",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_published_campaign_by_slug(
    pool: &MySqlPool,
    slug: &str,
) -> Result<Option<CampaignRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT name, body, call_to_action, destination_url, CAST(featured_content AS CHAR) AS featured_content, \
         CAST(landing_page AS CHAR) AS landing_page, coupon_id, expires_at FROM marketing_campaigns \
         WHERE slug = ? AND kind IN ('landing_page', 'promotion') AND status = 'published' \
         AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1",
    )
    .bind(slug)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn fetch_active_coupon_by_id(
    pool: &MySqlPool,
    coupon_id: i64,
) -> Result<Option<CouponRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT code, discount_type, CAST(discount AS CHAR) AS discount FROM coupons \
         WHERE id = ? AND status = 1 AND deleted_at IS NULL \
         AND (start_date IS NULL OR start_date <= CURRENT_DATE()) \
         AND (expire_date IS NULL OR expire_date >= CURRENT_DATE()) LIMIT 1",
    )
    .bind(coupon_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}
