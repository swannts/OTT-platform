use axum::{
    extract::State,
    http::{HeaderMap, StatusCode},
    routing::{get, post},
    Json, Router,
};
use serde_json::Value;

use crate::{
    shared::{authenticate, ok_response},
    ApiError, AppState,
};

use super::{
    models::{CheckSessionRequest, ServiceReply, SessionRequest, WebQrScanRequest},
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/tv/initiate-session", get(initiate_session))
        .route("/api/tv/check-session", post(check_session))
        .route("/api/tv/confrim-session", post(confirm_session))
        .route("/api/web-qr-scan", post(web_qr_scan))
}

fn into_json_tuple(reply: ServiceReply) -> (StatusCode, Json<Value>) {
    match reply {
        ServiceReply::Json { status, body } => (
            StatusCode::from_u16(status).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR),
            Json(body),
        ),
        ServiceReply::Ok { message, data } => ok_response(message, data),
    }
}

async fn initiate_session(
    State(state): State<AppState>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let reply = service::initiate_session(&state.pool).await?;
    Ok(into_json_tuple(reply))
}

async fn confirm_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SessionRequest>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let reply = service::confirm_session(&state.pool, user.id, payload).await?;
    Ok(into_json_tuple(reply))
}

async fn check_session(
    State(state): State<AppState>,
    Json(payload): Json<CheckSessionRequest>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let reply = service::check_session(&state.pool, payload).await?;
    Ok(into_json_tuple(reply))
}

async fn web_qr_scan(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<WebQrScanRequest>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let reply = service::web_qr_scan(&state.pool, user.id, payload).await?;
    Ok(into_json_tuple(reply))
}
