use sqlx::MySqlPool;

use crate::ApiError;

use super::models::{FaqRow, PageRow};

pub async fn list_pages(
    pool: &MySqlPool,
    limit: i64,
    offset: i64,
) -> Result<Vec<PageRow>, ApiError> {
    // Eloquent's default pagination has no explicit ordering.
    let pages: Vec<PageRow> = sqlx::query_as(
        "SELECT id, slug, name FROM pages WHERE status = 1 AND deleted_at IS NULL LIMIT ? OFFSET ?",
    )
    .bind(limit)
    .bind(offset)
    .fetch_all(pool)
    .await?;

    Ok(pages)
}

pub async fn find_page_by_slug_or_id(
    pool: &MySqlPool,
    slug: &str,
) -> Result<Option<PageRow>, ApiError> {
    let page: Option<PageRow> = sqlx::query_as(
        "SELECT id, slug, name FROM pages WHERE (slug = ? OR CAST(id AS CHAR) = ?) AND status = 1 AND deleted_at IS NULL LIMIT 1",
    )
    .bind(slug)
    .bind(slug)
    .fetch_optional(pool)
    .await?;

    Ok(page)
}

pub async fn list_faqs(pool: &MySqlPool, model_type: &str) -> Result<Vec<FaqRow>, ApiError> {
    // Laravel accepts per_page here but does not paginate this endpoint.
    let faqs: Vec<FaqRow> = sqlx::query_as(
        "SELECT f.id, f.question, f.answer, f.status, f.created_by, f.updated_by, f.deleted_by, DATE_FORMAT(f.created_at, '%Y-%m-%dT%H:%i:%s.000000Z') AS created_at, DATE_FORMAT(f.updated_at, '%Y-%m-%dT%H:%i:%s.000000Z') AS updated_at, DATE_FORMAT(f.deleted_at, '%Y-%m-%dT%H:%i:%s.000000Z') AS deleted_at, m.id AS feature_media_id, m.file_name AS feature_file_name, m.disk AS feature_disk FROM faqs f LEFT JOIN media m ON m.id = (SELECT m2.id FROM media m2 WHERE m2.model_type = ? AND m2.model_id = f.id AND m2.collection_name = 'feature_image' ORDER BY m2.order_column, m2.id LIMIT 1) WHERE f.status = 1 AND f.deleted_at IS NULL",
    )
    .bind(model_type)
    .fetch_all(pool)
    .await?;

    Ok(faqs)
}
