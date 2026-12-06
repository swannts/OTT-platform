use axum::{
    extract::{Query, State},
    routing::get,
    Json, Router,
};
use serde_json::Value;

use crate::{ApiError, AppState};

use super::{models::GenreQuery, service};

pub fn router() -> Router<AppState> {
    Router::new().route("/api/genre-list", get(genre_list))
}

async fn genre_list(
    State(state): State<AppState>,
    Query(query): Query<GenreQuery>,
) -> Result<Json<Value>, ApiError> {
    let body = service::get_genre_list(&state.pool, query).await?;
    Ok(Json(body))
}
