use sqlx::MySqlPool;
pub type Row = (u64, String, String);

pub async fn find(db: &MySqlPool, key: &str) -> Result<Option<Row>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, slug, name FROM pages WHERE deleted_at IS NULL
         AND status = 1 AND (slug = ? OR id = ?) ORDER BY id LIMIT 1"
    )
    .bind(key)
    .bind(key.parse::<u64>().ok())
    .fetch_optional(db)
    .await
}
pub async fn list(db: &MySqlPool, per_page: u64, offset: u64) -> Result<Vec<Row>, sqlx::Error> {
    sqlx::query_as::<_, (u64, String, String)>(
        "SELECT id, slug, name FROM pages WHERE deleted_at IS NULL AND status = 1
         ORDER BY id LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(db)
    .await
}
