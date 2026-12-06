use axum::{
    extract::{Path, State},
    routing::get,
    Json, Router,
};
use serde_json::Value;

use crate::{ApiError, AppState};

use super::service;

pub fn router() -> Router<AppState> {
    Router::new()
        .route(
            "/api/v3/marketing/featured-collections",
            get(featured_collections),
        )
        .route("/api/v3/marketing/campaigns/{slug}", get(campaign_landing))
}

async fn featured_collections(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    Ok(Json(service::list_featured_collections(&state.pool).await?))
}

async fn campaign_landing(
    State(state): State<AppState>,
    Path(slug): Path<String>,
) -> Result<Json<Value>, ApiError> {
    Ok(Json(
        service::get_campaign_landing(&state.pool, &slug).await?,
    ))
}
