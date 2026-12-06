use axum::{
    extract::{Query, State},
    routing::get,
    Json, Router,
};
use serde_json::Value;

use crate::{ApiError, AppState};

use super::{models::CastCrewQuery, service};

pub fn router() -> Router<AppState> {
    Router::new().route("/api/castcrew-list", get(castcrew_list))
}

async fn castcrew_list(
    State(state): State<AppState>,
    Query(query): Query<CastCrewQuery>,
) -> Result<Json<Value>, ApiError> {
    let body = service::get_castcrew_list(&state.pool, query).await?;
    Ok(Json(body))
}
