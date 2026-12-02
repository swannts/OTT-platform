use crate::{http::response::{success, ApiError, Envelope}, AppState};
use axum::{extract::{Path, Query, State}, Json};
use super::service::{self, Page};
use crate::http::pagination::Pagination;
pub async fn details(State(state): State<AppState>, Path(key): Path<String>)
    -> Result<Json<Envelope<Page>>, ApiError>
{
    Ok(success(service::details(&state,&key).await?, "Page details retrieved successfully"))
}
pub async fn index(
    State(state): State<AppState>,
    Query(query): Query<Pagination>,
) -> Result<Json<Envelope<Vec<Page>>>, ApiError> {
    Ok(success(service::list(&state,query.window()).await?, "Page List"))
}
