use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::get,
    Json, Router,
};
use serde_json::{json, Value};

use crate::{
    shared::{authenticate, authenticate_optional, ok_response},
    ApiError, AppState,
};

use super::{models::DashboardQuery, service};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/get-tranding-data", get(get_tranding_data))
        .route("/api/v2/dashboard-detail", get(dashboard_detail_v2))
        .route(
            "/api/v2/dashboard-detail-data",
            get(dashboard_detail_data_v2),
        )
        .route("/api/v3/dashboard-detail", get(dashboard_detail_v3))
        .route(
            "/api/v3/dashboard-detail-data",
            get(dashboard_detail_data_v3),
        )
        .route("/api/v3/banner-data", get(banner_data_v3))
        .route(
            "/api/v2/web-continuewatch-list",
            get(web_continuewatch_list_v2),
        )
        .route("/api/v2/top-10-movie", get(top_10_movie_v2))
        .route("/api/web-continuewatch-list", get(web_continuewatch_list))
        .route("/api/get-pinpopup/{id}", get(get_pinpopup))
        .route("/api/content-list/{type}", get(content_list_by_type))
}

fn detect_device_type(headers: &HeaderMap) -> String {
    headers
        .get("device-type")
        .and_then(|v| v.to_str().ok())
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("mobile")
        .to_owned()
}

fn json_content_list(
    data: Vec<Value>,
    has_more: bool,
    current_page: u64,
) -> (StatusCode, Json<Value>) {
    (
        StatusCode::OK,
        Json(json!({
            "status": true,
            "data": data,
            "hasMore": has_more,
            "currentPage": current_page,
        })),
    )
}

async fn get_tranding_data(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_trending_data(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Trending movies", data))
}

async fn dashboard_detail_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_dashboard_detail_v2(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Dashboard detail", data))
}

async fn dashboard_detail_data_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_dashboard_detail_data_v2(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Dashboard detail", data))
}

async fn dashboard_detail_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_dashboard_detail_v3(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Dashboard detail", data))
}

async fn dashboard_detail_data_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_dashboard_detail_data_v3(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Dashboard detail", data))
}

async fn banner_data_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_banner_data_v3(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Banner data", data))
}

async fn web_continuewatch_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = service::get_web_continuewatch_list(&state.pool, user, q).await?;
    Ok(ok_response("Continue watch list", data))
}

async fn web_continuewatch_list_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    web_continuewatch_list(State(state), headers, Query(q)).await
}

async fn top_10_movie_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_top_10_movie_v2(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Top 10 movies", data))
}

async fn get_pinpopup(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let body = service::get_pinpopup(&state.pool, user.id, id).await?;
    Ok((StatusCode::OK, Json(body)))
}

async fn content_list_by_type(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(content_type): Path<String>,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let (data, has_more, page) =
        service::get_content_list_by_type(&state.pool, auth, &device_type, content_type, q).await?;
    Ok(json_content_list(data, has_more, page))
}
