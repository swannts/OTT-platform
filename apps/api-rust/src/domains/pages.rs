use crate::{http::response::{success, ApiError, Envelope}, AppState};
use axum::{extract::{Path, Query, State}, Json};
use serde::{Deserialize, Serialize};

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
    Ok(success(resource(&state, (id, slug, name)), "Page details retrieved successfully"))
}

#[derive(Deserialize)]
pub struct Pagination {
    per_page: Option<String>,
    page: Option<String>,
}

pub async fn index(
    State(state): State<AppState>,
    Query(query): Query<Pagination>,
) -> Result<Json<Envelope<Vec<Page>>>, ApiError> {
    let per_page = positive_integer(query.per_page.as_deref(), 10);
    let page = positive_integer(query.page.as_deref(), 1);
    let offset = (page - 1).saturating_mul(per_page);
    let rows = sqlx::query_as::<_, (u64, String, String)>(
        "SELECT id, slug, name FROM pages WHERE deleted_at IS NULL AND status = 1
         ORDER BY id LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.db)
    .await?;
    let pages = rows.into_iter().map(|row| resource(&state, row)).collect();
    Ok(success(pages, "Page List"))
}

fn positive_integer(raw: Option<&str>, default: u64) -> u64 {
    raw.and_then(|value| value.trim().parse().ok())
        .filter(|value| *value > 0)
        .unwrap_or(default)
}

fn resource(state: &AppState, (id, slug, name): (u64, String, String)) -> Page {
    let url = format!("{}/pages/{}", state.frontend_url, urlencoding::encode(&slug));
    Page { id, slug, name, url }
}
