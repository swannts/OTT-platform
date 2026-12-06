use axum::{extract::State, routing::get, Json, Router};

use crate::{ApiError, AppState};

use super::{models::ShortDramaConfigResponse, service};

pub fn router() -> Router<AppState> {
    Router::new().route("/api/short-drama-config", get(short_drama_config))
}

async fn short_drama_config(
    State(state): State<AppState>,
) -> Result<Json<ShortDramaConfigResponse>, ApiError> {
    let response = service::get_short_drama_config(&state.pool).await?;
    Ok(Json(response))
}
