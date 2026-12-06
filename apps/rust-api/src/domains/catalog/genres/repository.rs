use sqlx::MySqlPool;

use super::models::GenreRow;

pub async fn fetch_genres(
    pool: &MySqlPool,
    search: &str,
    pattern: &str,
    limit: i64,
    offset: i64,
) -> Result<Vec<GenreRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, name_bn, file_url, status FROM genres \
         WHERE status = 1 AND deleted_at IS NULL AND (? = '' OR name LIKE ?) \
         ORDER BY updated_at DESC, id DESC LIMIT ? OFFSET ?",
    )
    .bind(search)
    .bind(pattern)
    .bind(limit)
    .bind(offset)
    .fetch_all(pool)
    .await
}
