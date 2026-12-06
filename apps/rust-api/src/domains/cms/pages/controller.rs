use axum::{
    extract::{Path, Query, State},
    http::StatusCode,
    routing::get,
    Json, Router,
};
use serde_json::{json, Value};

use crate::{ApiError, AppState};

use super::{models::ListQuery, service};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/page-list", get(page_list))
        .route("/api/faq-list", get(faq_list))
        .route("/api/v3/pages/{slug}", get(page_details))
}

async fn page_list(
    State(state): State<AppState>,
    Query(query): Query<ListQuery>,
) -> Result<Json<Value>, ApiError> {
    let data = service::get_page_list(&state.pool, query).await?;
    Ok(Json(
        json!({ "status": true, "message": "Page List", "data": data }),
    ))
}

async fn page_details(
    State(state): State<AppState>,
    Path(slug): Path<String>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    match service::get_page_details(&state.pool, &slug).await? {
        Some(page) => Ok((
            StatusCode::OK,
            Json(json!({
                "status": true,
                "message": "Page details retrieved successfully",
                "data": page,
            })),
        )),
        None => Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "status": false, "message": "Page not found." })),
        )),
    }
}

async fn faq_list(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    let data = service::get_faq_list(&state.pool).await?;
    Ok(Json(
        json!({ "status": true, "message": "Faq List", "data": data }),
    ))
}
