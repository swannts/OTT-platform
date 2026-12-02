use crate::{response::{success, ApiError, Envelope}, AppState};
use axum::{extract::{Path, State}, Json};
use serde::Serialize;

#[derive(Serialize)]
pub struct Page {
    id: u64,
    slug: String,
    name: String,
    url: String,
}

pub async fn details(State(state): State<AppState>, Path(key): Path<String>)
    -> Result<Json<Envelope<Page>>, ApiError>
{
    let (id, slug, name): (u64, String, String) = sqlx::query_as(
        "SELECT id, slug, name FROM pages WHERE deleted_at IS NULL
         AND status = 1 AND (slug = ? OR id = ?) ORDER BY id LIMIT 1"
    )
    .bind(&key)
    .bind(key.parse::<u64>().ok())
    .fetch_optional(&state.db)
    .await?
    .ok_or(ApiError::PageMissing)?;
    let url = format!("{}/pages/{}", state.frontend_url, urlencoding::encode(&slug));
    Ok(success(Page { id, slug, name, url }, "Page details retrieved successfully"))
}
