use sqlx::MySqlPool;

#[derive(sqlx::FromRow)]
pub struct Row {
    pub id: u64,
    pub title: Option<String>,
    pub description: Option<String>,
    pub file_url: Option<String>,
}

pub async fn published(db: &MySqlPool, limit: u64, offset: u64) -> Result<Vec<Row>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, title, description, file_url FROM onboardings
         WHERE status = 1 AND deleted_at IS NULL ORDER BY id LIMIT ? OFFSET ?",
    )
    .bind(limit)
    .bind(offset)
    .fetch_all(db)
    .await
}
