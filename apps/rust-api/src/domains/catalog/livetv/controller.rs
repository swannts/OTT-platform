use axum::{
    extract::{Query, State},
    http::{HeaderMap, StatusCode},
    routing::get,
    Json, Router,
};
use serde_json::Value;

use crate::{
    shared::{authenticate_optional, ok_response},
    ApiError, AppState,
};

use super::{
    models::{ChannelDetailsQuery, ChannelListQuery, DeviceQuery},
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/livetv-dashboard", get(livetv_dashboard))
        .route("/api/livetv-details", get(livetv_details))
        .route("/api/channel-list", get(channel_list))
        .route("/api/v2/livetv-dashboard", get(livetv_dashboard_v2))
        .route("/api/v3/livetv-dashboard", get(livetv_dashboard_v3))
        .route("/api/v3/livetv-details", get(livetv_details_v3))
        .route("/api/v3/channel-list", get(channel_list_v3))
}

fn detect_device_type(headers: &HeaderMap, query_device: Option<&str>) -> String {
    if let Some(dt) = query_device.filter(|s| !s.trim().is_empty()) {
        return dt.trim().to_owned();
    }
    if let Some(dt) = headers.get("device-type").and_then(|v| v.to_str().ok()) {
        let trimmed = dt.trim();
        if !trimmed.is_empty() {
            return trimmed.to_owned();
        }
    }
    "mobile".to_owned()
}

async fn livetv_dashboard(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let body = service::get_livetv_dashboard(&state.pool, auth.map(|u| u.id)).await?;
    Ok(ok_response("Live TV dashboard", body))
}

async fn livetv_dashboard_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let body = service::get_livetv_dashboard_v2(&state.pool, auth.map(|u| u.id)).await?;
    Ok(ok_response("Live TV dashboard", body))
}

async fn livetv_dashboard_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DeviceQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers, q.device_type.as_deref());
    let body =
        service::get_livetv_dashboard_v3(&state.pool, auth.map(|u| u.id), &device_type).await?;
    Ok(ok_response("Live TV dashboard", body))
}

async fn livetv_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelDetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let body = service::get_livetv_details(&state.pool, auth.map(|u| u.id), q.channel_id).await?;
    Ok(ok_response("Live TV details", body))
}

async fn livetv_details_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelDetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers, None);
    let body =
        service::get_livetv_details_v3(&state.pool, auth.map(|u| u.id), &device_type, q.channel_id)
            .await?;
    Ok(ok_response("Live TV details", body))
}

async fn channel_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let body = service::get_channel_list(&state.pool, auth.map(|u| u.id), q.category_id).await?;
    Ok(ok_response("Channel list", body))
}

async fn channel_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers, None);
    let body =
        service::get_channel_list_v3(&state.pool, auth.map(|u| u.id), &device_type, q).await?;
    Ok(ok_response("Channel list", body))
}
