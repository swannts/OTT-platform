use std::{env, net::IpAddr};

use axum::{
    body::Body,
    extract::{Path as AxumPath, RawQuery, State},
    http::{
        header::{CACHE_CONTROL, CONTENT_TYPE},
        HeaderMap, HeaderValue, StatusCode,
    },
    response::{IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};
use serde_json::{json, Value};

use crate::{shared::authenticate, ApiError, AppState};

use super::{
    models::{
        DeleteDownloadPayload, DiagnosticsPayload, GeoHeaderContext, PlaybackDetailsPayload,
        SaveDownloadPayload, SaveWatchContentPayload, ServeMediaOutput, ServiceOutcome,
        SignedUrlHeaders,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/playback/details", post(playback_details))
        .route(
            "/api/v3/playback/sessions/{sessionId}/heartbeat",
            post(heartbeat_playback),
        )
        .route(
            "/api/v3/playback/sessions/{sessionId}/end",
            post(end_playback),
        )
        .route("/api/v3/playback/diagnostics", post(record_diagnostics))
        .route("/api/v3/playback/media/{assetId}/{*file}", get(serve_media))
        .route("/api/save-download", post(save_download))
        .route("/api/delete-download", post(delete_download))
        .route("/api/save-watch-content", post(save_watch_content))
        .route("/api/download-invoice/{id}", get(download_invoice))
        .route(
            "/api/pay-per-view-invoice/{id}",
            get(download_pay_per_view_invoice),
        )
}

fn api_success(data: Option<Value>, message: Option<&str>, status: StatusCode) -> Response {
    let mut obj = serde_json::Map::new();
    obj.insert("status".to_owned(), Value::Bool(true));
    if let Some(msg) = message {
        obj.insert("message".to_owned(), Value::String(msg.to_owned()));
    }
    if let Some(d) = data {
        obj.insert("data".to_owned(), d);
    }
    (status, Json(Value::Object(obj))).into_response()
}

fn api_error(message: &str, status: StatusCode) -> Response {
    (
        status,
        Json(json!({
            "status": false,
            "message": message,
        })),
    )
        .into_response()
}

fn status_from_u16(code: u16) -> StatusCode {
    StatusCode::from_u16(code).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR)
}

fn extract_geo_context(headers: &HeaderMap) -> GeoHeaderContext {
    let remote_ip: Option<IpAddr> = headers
        .get("x-real-ip")
        .or_else(|| headers.get("x-forwarded-for"))
        .and_then(|v| v.to_str().ok())
        .and_then(|s| s.split(',').next())
        .and_then(|s| s.trim().parse().ok());

    let country_code_raw = env::var("TRUSTED_GEO_COUNTRY_HEADER")
        .ok()
        .map(|h| h.trim().to_owned())
        .filter(|h| !h.is_empty())
        .and_then(|header_name| {
            headers
                .get(header_name.as_str())
                .and_then(|v| v.to_str().ok())
                .map(ToOwned::to_owned)
        });

    GeoHeaderContext {
        remote_ip,
        country_code_raw,
    }
}

fn extract_signed_url_headers(headers: &HeaderMap) -> SignedUrlHeaders {
    let host = headers
        .get("host")
        .and_then(|h| h.to_str().ok())
        .map(ToOwned::to_owned);
    let proto = headers
        .get("x-forwarded-proto")
        .and_then(|p| p.to_str().ok())
        .unwrap_or("http")
        .to_owned();
    SignedUrlHeaders { host, proto }
}

async fn playback_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<PlaybackDetailsPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let geo = extract_geo_context(&headers);

    match service::playback_details(&state.pool, &user, &payload, &geo).await? {
        ServiceOutcome::Ok(data) => Ok(api_success(
            Some(data),
            Some("Playback authorized."),
            StatusCode::OK,
        )),
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
    }
}

async fn heartbeat_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(session_id): AxumPath<String>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let geo = extract_geo_context(&headers);

    match service::heartbeat_playback(&state.pool, &user, &session_id, &geo).await? {
        ServiceOutcome::Ok(data) => Ok(api_success(
            Some(data),
            Some("Playback session refreshed."),
            StatusCode::OK,
        )),
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
    }
}

async fn end_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(session_id): AxumPath<String>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    match service::end_playback(&state.pool, &user, &session_id).await? {
        ServiceOutcome::Ok(()) => Ok(api_success(
            None,
            Some("Playback session ended."),
            StatusCode::OK,
        )),
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
    }
}

async fn record_diagnostics(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DiagnosticsPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::record_diagnostics(&state.pool, &user, &payload).await?;

    Ok((
        StatusCode::ACCEPTED,
        Json(json!({ "data": { "recorded": true } })),
    ))
}

async fn serve_media(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath((asset_id, file)): AxumPath<(u64, String)>,
    RawQuery(raw_query): RawQuery,
) -> Result<Response, ApiError> {
    let query_str = raw_query.as_deref().unwrap_or("");
    let url_headers = extract_signed_url_headers(&headers);
    let geo = extract_geo_context(&headers);

    match service::serve_media(&state.pool, asset_id, &file, query_str, &url_headers, &geo).await? {
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
        ServiceOutcome::Ok(ServeMediaOutput::Playlist(body)) => {
            let mut resp = Response::new(Body::from(body));
            *resp.status_mut() = StatusCode::OK;
            resp.headers_mut().insert(
                CONTENT_TYPE,
                HeaderValue::from_static("application/vnd.apple.mpegurl"),
            );
            resp.headers_mut().insert(
                CACHE_CONTROL,
                HeaderValue::from_static("private, no-store, max-age=0"),
            );
            resp.headers_mut().insert(
                "x-content-type-options",
                HeaderValue::from_static("nosniff"),
            );
            Ok(resp)
        }
        ServiceOutcome::Ok(ServeMediaOutput::Segment { bytes, mime }) => {
            let mut resp = Response::new(Body::from(bytes));
            *resp.status_mut() = StatusCode::OK;
            resp.headers_mut()
                .insert(CONTENT_TYPE, HeaderValue::from_static(mime));
            resp.headers_mut().insert(
                CACHE_CONTROL,
                HeaderValue::from_static("private, no-store, max-age=0"),
            );
            resp.headers_mut().insert(
                "x-content-type-options",
                HeaderValue::from_static("nosniff"),
            );
            Ok(resp)
        }
    }
}

async fn save_download(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveDownloadPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let message = service::save_download(&state.pool, &user, &payload).await?;

    Ok(api_success(None, Some(message), StatusCode::OK))
}

async fn delete_download(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteDownloadPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    match service::delete_download(&state.pool, &user, &payload).await? {
        ServiceOutcome::Ok(()) => Ok(api_success(None, Some("Download removed."), StatusCode::OK)),
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
    }
}

async fn save_watch_content(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveWatchContentPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    match service::save_watch_content(&state.pool, &user, &payload).await? {
        ServiceOutcome::Ok(()) => Ok(api_success(
            None,
            Some("Watch history saved."),
            StatusCode::OK,
        )),
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
    }
}

async fn download_invoice(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(id): AxumPath<u64>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    match service::download_invoice(&state.pool, &user, id).await? {
        ServiceOutcome::Ok(invoice_url) => Ok((
            StatusCode::OK,
            Json(json!({
                "status": true,
                "invoice_url": invoice_url,
            })),
        )
            .into_response()),
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
    }
}

async fn download_pay_per_view_invoice(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(id): AxumPath<u64>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    match service::download_pay_per_view_invoice(&state.pool, &user, id).await? {
        ServiceOutcome::Ok(invoice_url) => Ok((
            StatusCode::OK,
            Json(json!({
                "status": true,
                "invoice_url": invoice_url,
            })),
        )
            .into_response()),
        ServiceOutcome::ApiJsonError {
            status_code,
            message,
        } => Ok(api_error(&message, status_from_u16(status_code))),
    }
}
