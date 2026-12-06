use sqlx::MySqlPool;

use crate::ApiError;

use super::models::SeoRow;

pub async fn fetch_first_seo(pool: &MySqlPool) -> Result<Option<SeoRow>, ApiError> {
    let seo: Option<SeoRow> = sqlx::query_as(
        "SELECT meta_title, meta_keywords, meta_description, short_description, seo_image, \
         canonical_url, google_site_verification FROM seo ORDER BY id ASC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    Ok(seo)
}

pub async fn fetch_default_settings(
    pool: &MySqlPool,
) -> Result<Vec<(String, Option<String>)>, ApiError> {
    let defaults: Vec<(String, Option<String>)> = sqlx::query_as(
        "SELECT name, val FROM settings WHERE name IN ('app_name', 'site_description') \
         AND deleted_at IS NULL",
    )
    .fetch_all(pool)
    .await?;

    Ok(defaults)
}

pub async fn insert_default_seo(
    pool: &MySqlPool,
    title: &str,
    keywords: &str,
    description: &str,
    canonical_url: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO seo (meta_title, meta_keywords, short_description, canonical_url, \
         created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())",
    )
    .bind(title)
    .bind(keywords)
    .bind(description)
    .bind(canonical_url)
    .execute(pool)
    .await?;

    Ok(())
}
