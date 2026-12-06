use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::get,
    Json, Router,
};
use serde_json::{json, Value};

use crate::{ApiError, AppState};

use super::{models::Filters, service};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/blogs", get(index))
        .route("/api/v3/blogs/{slug}", get(show))
        .route("/api/v3/blog-categories", get(categories))
}

fn extract_locale(headers: &HeaderMap) -> Option<&str> {
    headers
        .get("app-locale")
        .and_then(|v| v.to_str().ok())
        .or_else(|| headers.get("accept-language").and_then(|v| v.to_str().ok()))
}

async fn index(
    State(state): State<AppState>,
    Query(filters): Query<Filters>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let payload = service::get_blogs(&state.pool, filters, extract_locale(&headers)).await?;
    Ok(Json(payload))
}

async fn show(
    State(state): State<AppState>,
    Path(slug): Path<String>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    match service::get_blog_details(&state.pool, &slug, extract_locale(&headers)).await? {
        Some(payload) => Ok(Json(payload).into_response()),
        None => Ok((
            StatusCode::NOT_FOUND,
            Json(json!({"status": false, "message": "Blog article not found"})),
        )
            .into_response()),
    }
}

async fn categories(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let data = service::get_blog_categories(&state.pool, extract_locale(&headers)).await?;
    Ok(Json(
        json!({"status": true, "message": "Blog categories retrieved successfully", "data": data}),
    ))
}
