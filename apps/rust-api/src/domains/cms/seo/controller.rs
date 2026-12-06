use axum::{extract::State, routing::get, Json, Router};

use crate::{ApiError, AppState};

use super::{models::SeoResponse, service};

pub fn router() -> Router<AppState> {
    Router::new().route("/api/v3/seo-settings", get(seo_settings))
}

async fn seo_settings(State(state): State<AppState>) -> Result<Json<SeoResponse>, ApiError> {
    let response = service::get_seo_settings(&state.pool).await?;
    Ok(Json(response))
}
