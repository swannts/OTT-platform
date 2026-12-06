use sqlx::MySqlPool;

use super::models::{CategoryRow, ChannelRow};

pub async fn fetch_categories(
    pool: &MySqlPool,
    search: &str,
    pattern: &str,
    per_page: i64,
    offset: i64,
) -> Result<Vec<CategoryRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, slug, description, file_url, status FROM live_tv_category \
         WHERE status = 1 AND deleted_at IS NULL AND (? = '' OR name LIKE ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(search)
    .bind(pattern)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await
}

pub async fn fetch_channels_by_category(
    pool: &MySqlPool,
    category_id: &str,
) -> Result<Vec<ChannelRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT c.id, c.name, c.name_bn, c.slug, c.description, c.description_bn, \
         c.poster_url, c.thumb_url, c.poster_tv_url, c.plan_id, p.level AS plan_level, \
         c.status, c.access FROM live_tv_channel c LEFT JOIN plan p ON p.id = c.plan_id \
         AND p.deleted_at IS NULL WHERE c.category_id = ? AND c.status = 1 AND c.deleted_at IS NULL",
    )
    .bind(category_id)
    .fetch_all(pool)
    .await
}
