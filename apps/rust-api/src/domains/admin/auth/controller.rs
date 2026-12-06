use axum::{
    extract::{Query, State},
    http::HeaderMap,
    routing::{get, post},
    Json, Router,
};
use serde_json::Value;

use crate::{ApiError, AppState};

use super::{models::PermissionFilters, service};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/admin/me", get(me))
        .route("/api/admin/logout", post(logout))
        .route("/api/admin/dashboard", get(dashboard))
        .route("/api/admin/permissions", get(permissions))
}

fn authorization_header(headers: &HeaderMap) -> Option<&str> {
    headers
        .get(axum::http::header::AUTHORIZATION)
        .and_then(|value| value.to_str().ok())
}

async fn me(State(state): State<AppState>, headers: HeaderMap) -> Result<Json<Value>, ApiError> {
    Ok(Json(
        service::get_me(&state.pool, authorization_header(&headers)).await?,
    ))
}

async fn logout(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    Ok(Json(
        service::logout(&state.pool, authorization_header(&headers)).await?,
    ))
}

async fn dashboard(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    Ok(Json(
        service::get_dashboard(&state.pool, authorization_header(&headers)).await?,
    ))
}

async fn permissions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<PermissionFilters>,
) -> Result<Json<Value>, ApiError> {
    Ok(Json(
        service::list_permissions(&state.pool, authorization_header(&headers), filters).await?,
    ))
}
