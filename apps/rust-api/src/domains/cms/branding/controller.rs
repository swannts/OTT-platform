use axum::{
    extract::State,
    http::{header::HeaderName, HeaderValue},
    response::{IntoResponse, Response},
    routing::get,
    Json, Router,
};

use crate::{ApiError, AppState};

use super::service;

pub fn router() -> Router<AppState> {
    Router::new().route("/api/v3/branding", get(branding))
}

async fn branding(State(state): State<AppState>) -> Result<Response, ApiError> {
    let payload = service::get_branding(&state.pool).await?;
    let request_id = payload.meta.request_id.clone();

    let mut response = Json(payload).into_response();
    response.headers_mut().insert(
        HeaderName::from_static("x-request-id"),
        HeaderValue::from_str(&request_id).expect("generated UUID is a valid header value"),
    );
    Ok(response)
}
