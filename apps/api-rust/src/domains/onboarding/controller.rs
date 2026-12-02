use super::service::{self, Slide};
use crate::http::pagination::Pagination;
use crate::{http::response::{success, ApiError, Envelope}, AppState};
use axum::{extract::{Query, State}, Json};

pub async fn index(
    State(state): State<AppState>,
    Query(query): Query<Pagination>,
) -> Result<Json<Envelope<Vec<Slide>>>, ApiError> {
    Ok(success(service::list(&state, query.window()).await?, "Onboardings List"))
}
