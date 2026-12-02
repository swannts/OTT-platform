use super::repository;
use crate::{AppState,http::response::ApiError};
use serde::Serialize;
#[derive(Serialize)]
pub struct Page {
    id: u64,
    slug: String,
    name: String,
    url: String,
}

pub async fn details(state: &AppState, key: &str) -> Result<Page, ApiError> {
    let row = repository::find(&state.db, key).await?.ok_or(ApiError::PageMissing)?;
    Ok(resource(state, row))
}
pub async fn list(state: &AppState, (limit, offset): (u64,u64)) -> Result<Vec<Page>, ApiError> {
    let rows = repository::list(&state.db, limit, offset).await?;
    Ok(rows.into_iter().map(|row| resource(state,row)).collect())
}
fn resource(state: &AppState, (id, slug, name): (u64, String, String)) -> Page {
    let url = format!("{}/pages/{}", state.frontend_url, urlencoding::encode(&slug));
    Page { id, slug, name, url }
}
