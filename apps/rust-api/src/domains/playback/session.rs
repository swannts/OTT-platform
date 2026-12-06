use std::{
    env,
    net::IpAddr,
    path::{Path, PathBuf},
};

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
use base64::{engine::general_purpose, Engine as _};
use chrono::{DateTime, Duration, Utc};
use hmac::{Hmac, Mac};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::Sha256;
use sqlx::{FromRow, MySqlPool};
use uuid::Uuid;

use crate::{
    shared::{authenticate, storage_url, AuthUser},
    ApiError, AppState,
};

type HmacSha256 = Hmac<Sha256>;

const HEARTBEAT_TTL_SECONDS: i64 = 120;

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

#[derive(Deserialize)]
struct PlaybackDetailsPayload {
    id: String,
    #[serde(rename = "type")]
    content_type: String,
    profile_id: u64,
}

#[derive(Deserialize)]
struct DiagnosticsPayload {
    session_id: String,
    error_code: Option<String>,
    event_type: Option<String>,
    duration_ms: Option<u32>,
    quality: Option<String>,
}

#[derive(Deserialize)]
struct SaveDownloadPayload {
    entertainment_id: u64,
    entertainment_type: String,
    is_download: Option<Value>,
    #[serde(rename = "type")]
    download_type: Option<String>,
    quality: Option<String>,
    device_id: Option<String>,
    url: Option<String>,
}

#[derive(Deserialize)]
struct DeleteDownloadPayload {
    id: Value,
}

#[derive(Deserialize)]
struct SaveWatchContentPayload {
    entertainment_id: String,
    entertainment_type: String,
    profile_id: Option<u64>,
}

#[derive(FromRow)]
struct ProfileRow {
    id: u64,
    is_child_profile: Option<i8>,
}

#[derive(FromRow)]
struct DeviceActivityRow {
    id: u64,
    last_activity: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
struct ContentRow {
    id: u64,
    #[sqlx(rename = "type")]
    row_type: Option<String>,
    entertainment_id: Option<u64>,
    access_policy: Option<String>,
    plan_level: Option<i64>,
    is_restricted: Option<i8>,
    media_asset_id: Option<u64>,
    video_upload_type: Option<String>,
    video_url_input: Option<String>,
}

#[derive(FromRow)]
struct LicenseWindowRow {
    starts_at: Option<DateTime<Utc>>,
    ends_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
struct MediaAssetRow {
    id: u64,
    disk: String,
    source_path: String,
    rendition_path: Option<String>,
    status: String,
    metadata: Option<String>,
    processing_provider: Option<String>,
    provider_video_id: Option<String>,
    provider_metadata: Option<String>,
}

#[derive(FromRow)]
struct AssetTrackRow {
    disk: String,
    path: String,
}

#[derive(FromRow)]
struct StreamMappingRow {
    id: u64,
    url_type: Option<String>,
    url: Option<String>,
    quality: Option<String>,
}

#[derive(FromRow)]
struct PlaybackSessionRow {
    id: u64,
    session_id: String,
    user_id: u64,
    device_token_id: u64,
    profile_id: u64,
    content_id: String,
    content_type: String,
    ended_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
struct UserEligibilityRow {
    status: Option<i8>,
    is_banned: Option<i8>,
}

#[derive(FromRow)]
struct SubscriptionLimitRow {
    plan_type: Option<String>,
    plan_level: Option<i64>,
    sub_level: Option<i64>,
}

async fn playback_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<PlaybackDetailsPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    let content_id = payload.id.trim();
    if content_id.is_empty() || content_id.len() > 64 {
        return Err(ApiError::BadRequest("invalid content id"));
    }
    if !matches!(
        payload.content_type.as_str(),
        "movie" | "tvshow" | "episode" | "video"
    ) {
        return Err(ApiError::BadRequest("invalid content type"));
    }
    if payload.profile_id < 1 {
        return Err(ApiError::BadRequest("invalid profile_id"));
    }

    let authz = match authorize_playback(
        &state.pool,
        &user,
        content_id,
        &payload.content_type,
        payload.profile_id,
        &headers,
    )
    .await
    {
        Ok(res) => res,
        Err(AuthzFailure { message, status }) => {
            if status == StatusCode::FORBIDDEN {
                let _ = record_diagnostic_event(
                    &state.pool,
                    &user,
                    "playback.authorization_denied",
                    Some(&payload.content_type),
                    Some(content_id),
                    None,
                    None,
                    None,
                )
                .await;
            }
            return Ok(api_error(&message, status));
        }
    };

    let content = authz.content;
    let profile = authz.profile;

    let mut media_asset: Option<MediaAssetRow> = None;
    if let Some(asset_id) = content.media_asset_id {
        let asset: Option<MediaAssetRow> = sqlx::query_as(
            "SELECT id, disk, source_path, rendition_path, status, metadata, \
                    processing_provider, provider_video_id, provider_metadata \
             FROM media_assets WHERE id = ? AND status = 'ready' AND deleted_at IS NULL LIMIT 1",
        )
        .bind(asset_id)
        .fetch_optional(&state.pool)
        .await?;

        let ready = match &asset {
            Some(a) => is_media_asset_ready(&state.pool, a).await?,
            None => false,
        };
        if !ready {
            let _ = record_diagnostic_event(
                &state.pool,
                &user,
                "playback.media_not_ready",
                Some(&payload.content_type),
                Some(&content.id.to_string()),
                None,
                None,
                None,
            )
            .await;
            return Ok(api_error(
                "The linked media asset is not ready for protected playback.",
                StatusCode::SERVICE_UNAVAILABLE,
            ));
        }
        media_asset = asset;
    } else {
        let access = content
            .access_policy
            .as_deref()
            .unwrap_or("free")
            .to_lowercase();
        if !matches!(access.as_str(), "" | "free") {
            return Ok(api_error(
                "Protected playback requires a private, signed media asset.",
                StatusCode::SERVICE_UNAVAILABLE,
            ));
        }
    }

    let max_quality = maximum_video_quality(&state.pool, user.id).await?;
    if media_asset
        .as_ref()
        .and_then(|a| a.processing_provider.as_deref())
        == Some("bunny")
        && max_quality.is_some()
    {
        return Ok(api_error(
            "This provider configuration cannot securely enforce the current plan video quality limit.",
            StatusCode::SERVICE_UNAVAILABLE,
        ));
    }

    let mut bunny_manifest_url: Option<String> = None;
    if let Some(ref asset) = media_asset {
        if asset.processing_provider.as_deref() == Some("bunny") {
            match authorize_bunny_playback(asset) {
                Ok(url) => bunny_manifest_url = Some(url),
                Err(_) => {
                    return Ok(api_error(
                        "Protected playback is not configured for this title.",
                        StatusCode::SERVICE_UNAVAILABLE,
                    ));
                }
            }
        }
    }

    let mut qualities =
        load_playback_qualities(&state.pool, &content, &payload.content_type).await?;
    if media_asset.is_none()
        && qualities
            .first()
            .and_then(|q| q.get("url"))
            .and_then(Value::as_str)
            .unwrap_or("")
            .is_empty()
    {
        return Ok(api_error(
            "Playback is not configured for this title.",
            StatusCode::NOT_FOUND,
        ));
    }

    let (session_id, expires_at) = match start_playback_session(
        &state.pool,
        &user,
        profile.id,
        &content.id.to_string(),
        &payload.content_type,
    )
    .await
    {
        Ok(res) => res,
        Err(AuthzFailure { message, status }) => return Ok(api_error(&message, status)),
    };

    let _ = record_diagnostic_event(
        &state.pool,
        &user,
        "playback.session_started",
        Some(&payload.content_type),
        Some(&content.id.to_string()),
        Some(&session_id),
        None,
        None,
    )
    .await;

    let mut session_json = json!({
        "session_id": session_id,
        "expires_at": expires_at.to_rfc3339(),
    });

    if let Some(ref asset) = media_asset {
        let manifest_url = if let Some(bunny_url) = bunny_manifest_url {
            bunny_url
        } else {
            sign_playback_media_url(asset.id, "master.m3u8", &session_id)
        };
        qualities = vec![json!({
            "quality": "Auto",
            "url_type": "HLS",
            "url": manifest_url,
        })];
        session_json["media_url"] = Value::String(manifest_url);
    }

    Ok(api_success(
        Some(json!({
            "content_id": content.id,
            "content_type": payload.content_type,
            "profile_id": profile.id,
            "playback_session": session_json,
            "video_qualities": qualities,
        })),
        Some("Playback authorized."),
        StatusCode::OK,
    ))
}

async fn heartbeat_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(session_id): AxumPath<String>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;
    validate_uuid(&session_id)?;

    let session: Option<PlaybackSessionRow> = sqlx::query_as(
        "SELECT id, session_id, user_id, device_token_id, profile_id, content_id, content_type, ended_at \
         FROM playback_sessions \
         WHERE session_id = ? AND user_id = ? AND device_token_id = ? \
           AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1",
    )
    .bind(&session_id)
    .bind(user.id)
    .bind(user.token_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(session) = session else {
        return Ok(api_error(
            "Playback session has expired or was revoked.",
            StatusCode::FORBIDDEN,
        ));
    };

    if let Err(AuthzFailure { message, status }) = authorize_playback(
        &state.pool,
        &user,
        &session.content_id,
        &session.content_type,
        session.profile_id,
        &headers,
    )
    .await
    {
        return Ok(api_error(&message, status));
    }

    let asset_id: Option<u64> = match session.content_type.as_str() {
        "movie" | "tvshow" => {
            sqlx::query_scalar("SELECT media_asset_id FROM entertainments WHERE id = ? LIMIT 1")
                .bind(&session.content_id)
                .fetch_optional(&state.pool)
                .await?
                .flatten()
        }
        "episode" => sqlx::query_scalar("SELECT media_asset_id FROM episodes WHERE id = ? LIMIT 1")
            .bind(&session.content_id)
            .fetch_optional(&state.pool)
            .await?
            .flatten(),
        "video" => sqlx::query_scalar("SELECT media_asset_id FROM videos WHERE id = ? LIMIT 1")
            .bind(&session.content_id)
            .fetch_optional(&state.pool)
            .await?
            .flatten(),
        _ => None,
    };

    let asset: Option<MediaAssetRow> = if let Some(id) = asset_id {
        sqlx::query_as(
            "SELECT id, disk, source_path, rendition_path, status, metadata, \
                    processing_provider, provider_video_id, provider_metadata \
             FROM media_assets WHERE id = ? LIMIT 1",
        )
        .bind(id)
        .fetch_optional(&state.pool)
        .await?
    } else {
        None
    };

    let max_quality = maximum_video_quality(&state.pool, user.id).await?;
    if asset
        .as_ref()
        .and_then(|a| a.processing_provider.as_deref())
        == Some("bunny")
        && max_quality.is_some()
    {
        return Ok(api_error(
            "This provider configuration cannot securely enforce the current plan video quality limit.",
            StatusCode::SERVICE_UNAVAILABLE,
        ));
    }

    let expires_at = match renew_playback_session(&state.pool, &user, &session_id).await {
        Ok(exp) => exp,
        Err(AuthzFailure { message, status }) => return Ok(api_error(&message, status)),
    };

    let mut data = serde_json::Map::new();
    data.insert(
        "expires_at".to_owned(),
        Value::String(expires_at.to_rfc3339()),
    );

    if let Some(id) = asset_id {
        if let Some(ref a) = asset {
            if a.processing_provider.as_deref() == Some("bunny") {
                match authorize_bunny_playback_with_ttl(a) {
                    Ok((manifest_url, url_expires_at)) => {
                        data.insert("media_url".to_owned(), Value::String(manifest_url));
                        data.insert(
                            "media_url_expires_at".to_owned(),
                            Value::String(url_expires_at),
                        );
                    }
                    Err(_) => {
                        return Ok(api_error(
                            "Protected playback could not be renewed.",
                            StatusCode::SERVICE_UNAVAILABLE,
                        ));
                    }
                }
            } else {
                data.insert(
                    "media_url".to_owned(),
                    Value::String(sign_playback_media_url(id, "master.m3u8", &session_id)),
                );
            }
        } else {
            data.insert(
                "media_url".to_owned(),
                Value::String(sign_playback_media_url(id, "master.m3u8", &session_id)),
            );
        }
    }

    Ok(api_success(
        Some(Value::Object(data)),
        Some("Playback session refreshed."),
        StatusCode::OK,
    ))
}

async fn end_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(session_id): AxumPath<String>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;
    validate_uuid(&session_id)?;

    let mut tx = state.pool.begin().await?;
    let session: Option<PlaybackSessionRow> = sqlx::query_as(
        "SELECT id, session_id, user_id, device_token_id, profile_id, content_id, content_type, ended_at \
         FROM playback_sessions \
         WHERE session_id = ? AND user_id = ? AND device_token_id = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(&session_id)
    .bind(user.id)
    .bind(user.token_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(session) = session else {
        return Ok(api_error(
            "Playback session has expired or was revoked.",
            StatusCode::FORBIDDEN,
        ));
    };

    let should_record = session.ended_at.is_none();
    if should_record {
        sqlx::query(
            "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(session.id)
        .execute(&mut *tx)
        .await?;
    }
    tx.commit().await?;

    if should_record {
        let _ = record_diagnostic_event(
            &state.pool,
            &user,
            "playback.session_ended",
            Some(&session.content_type),
            Some(&session.content_id),
            Some(&session_id),
            None,
            None,
        )
        .await;
    }

    Ok(api_success(
        None,
        Some("Playback session ended."),
        StatusCode::OK,
    ))
}

async fn record_diagnostics(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DiagnosticsPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    validate_uuid(&payload.session_id)?;

    if let Some(ref event_type) = payload.event_type {
        if !matches!(
            event_type.as_str(),
            "startup_failed" | "started" | "rebuffered" | "quality_changed"
        ) {
            return Err(ApiError::BadRequest("invalid event_type"));
        }
    } else {
        let Some(ref error_code) = payload.error_code else {
            return Err(ApiError::BadRequest(
                "error_code is required when event_type is absent",
            ));
        };
        if !matches!(
            error_code.as_str(),
            "network_error"
                | "decoder_error"
                | "manifest_error"
                | "license_error"
                | "unknown_error"
        ) {
            return Err(ApiError::BadRequest("invalid error_code"));
        }
    }

    if let Some(ms) = payload.duration_ms {
        if ms > 120_000 {
            return Err(ApiError::BadRequest("duration_ms exceeds maximum"));
        }
    }

    if let Some(ref quality) = payload.quality {
        if !matches!(
            quality.as_str(),
            "auto" | "480p" | "720p" | "1080p" | "1440p" | "2160p"
        ) {
            return Err(ApiError::BadRequest("invalid quality"));
        }
    }

    let session: Option<PlaybackSessionRow> = sqlx::query_as(
        "SELECT id, session_id, user_id, device_token_id, profile_id, content_id, content_type, ended_at \
         FROM playback_sessions \
         WHERE session_id = ? AND user_id = ? AND device_token_id = ? \
           AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1",
    )
    .bind(&payload.session_id)
    .bind(user.id)
    .bind(user.token_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(session) = session else {
        return Err(ApiError::NotFound);
    };

    let event_code = if let Some(ref et) = payload.event_type {
        format!("playback.{et}")
    } else {
        let ec = payload.error_code.as_deref().unwrap_or("unknown_error");
        format!("playback.client_error.{ec}")
    };

    record_diagnostic_event(
        &state.pool,
        &user,
        &event_code,
        Some(&session.content_type),
        Some(&session.content_id),
        Some(&session.session_id),
        payload.duration_ms,
        payload.quality.as_deref(),
    )
    .await?;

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
    let params = parse_query_params(query_str);

    if !verify_laravel_signed_url(asset_id, &file, query_str, &params, &headers) {
        return Ok(api_error("Invalid signature.", StatusCode::FORBIDDEN));
    }

    let session_id = params
        .iter()
        .find(|(k, _)| k == "sessionId")
        .map(|(_, v)| v.as_str())
        .unwrap_or("");
    if session_id.is_empty() {
        return Ok(api_error(
            "Playback session expired or revoked.",
            StatusCode::FORBIDDEN,
        ));
    }

    let session: Option<PlaybackSessionRow> = sqlx::query_as(
        "SELECT id, session_id, user_id, device_token_id, profile_id, content_id, content_type, ended_at \
         FROM playback_sessions \
         WHERE session_id = ? AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1",
    )
    .bind(session_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(session) = session else {
        return Ok(api_error(
            "Playback session expired or revoked.",
            StatusCode::FORBIDDEN,
        ));
    };

    let token_exists: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM personal_access_tokens WHERE id = ? AND tokenable_id = ?",
    )
    .bind(session.device_token_id)
    .bind(session.user_id)
    .fetch_one(&state.pool)
    .await?;
    if token_exists == 0 {
        return Ok(api_error(
            "Playback device was revoked.",
            StatusCode::FORBIDDEN,
        ));
    }

    let device_exists: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM devices \
         WHERE user_id = ? AND sanctum_token_id = ? AND active_profile = ? AND deleted_at IS NULL",
    )
    .bind(session.user_id)
    .bind(session.device_token_id)
    .bind(session.profile_id.to_string())
    .fetch_one(&state.pool)
    .await?;
    if device_exists == 0 {
        return Ok(api_error(
            "Playback device was revoked.",
            StatusCode::FORBIDDEN,
        ));
    }

    let user_row: Option<(u64, Option<String>, Option<String>, String, Option<String>, Option<String>, Option<i8>, Option<i8>, Option<String>, Option<String>)> =
        sqlx::query_as(
            "SELECT id, first_name, last_name, email, mobile, user_type, is_subscribe, \
                    is_parental_lock_enable, pin, file_url \
             FROM users WHERE id = ? AND status = 1 AND is_banned = 0 AND deleted_at IS NULL LIMIT 1",
        )
        .bind(session.user_id)
        .fetch_optional(&state.pool)
        .await?;

    let Some((
        uid,
        first_name,
        last_name,
        email,
        mobile,
        user_type,
        is_subscribe,
        is_parental_lock_enable,
        pin,
        file_url,
    )) = user_row
    else {
        return Err(ApiError::NotFound);
    };

    let auth_user = AuthUser {
        token_id: session.device_token_id,
        token_name: String::new(),
        abilities: None,
        id: uid,
        first_name,
        last_name,
        email,
        mobile,
        user_type,
        is_subscribe,
        is_parental_lock_enable,
        pin,
        file_url,
    };

    let content_media_asset_id: Option<Option<u64>> = match session.content_type.as_str() {
        "movie" | "tvshow" => {
            sqlx::query_scalar("SELECT media_asset_id FROM entertainments WHERE id = ? LIMIT 1")
                .bind(&session.content_id)
                .fetch_optional(&state.pool)
                .await?
        }
        "episode" => {
            sqlx::query_scalar("SELECT media_asset_id FROM episodes WHERE id = ? LIMIT 1")
                .bind(&session.content_id)
                .fetch_optional(&state.pool)
                .await?
        }
        "video" => {
            sqlx::query_scalar("SELECT media_asset_id FROM videos WHERE id = ? LIMIT 1")
                .bind(&session.content_id)
                .fetch_optional(&state.pool)
                .await?
        }
        _ => {
            return Ok(api_error(
                "Unsupported playback content.",
                StatusCode::FORBIDDEN,
            ))
        }
    };

    let Some(Some(linked_asset_id)) = content_media_asset_id else {
        return Ok(api_error(
            "Media is no longer assigned to this title.",
            StatusCode::FORBIDDEN,
        ));
    };
    if linked_asset_id != asset_id {
        return Ok(api_error(
            "Media is no longer assigned to this title.",
            StatusCode::FORBIDDEN,
        ));
    }

    if authorize_playback(
        &state.pool,
        &auth_user,
        &session.content_id,
        &session.content_type,
        session.profile_id,
        &headers,
    )
    .await
    .is_err()
    {
        return Ok(api_error(
            "Playback entitlement expired or was revoked.",
            StatusCode::FORBIDDEN,
        ));
    }

    let max_quality = maximum_video_quality(&state.pool, auth_user.id).await?;

    let asset: Option<MediaAssetRow> = sqlx::query_as(
        "SELECT id, disk, source_path, rendition_path, status, metadata, \
                processing_provider, provider_video_id, provider_metadata \
         FROM media_assets WHERE id = ? AND status = 'ready' AND deleted_at IS NULL LIMIT 1",
    )
    .bind(asset_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(asset) = asset else {
        return Err(ApiError::NotFound);
    };
    if asset.disk != "private" {
        return Err(ApiError::NotFound);
    }
    let Some(rendition_path) = asset
        .rendition_path
        .as_deref()
        .map(|s| s.trim_matches('/'))
        .filter(|s| !s.is_empty())
    else {
        return Err(ApiError::NotFound);
    };

    let relative_file = normalize_relative_media_path(&file)?;
    if let Some(max_q) = max_quality {
        if let Some(req_q) = extract_quality_from_path(&relative_file) {
            if req_q > max_q {
                return Ok(api_error(
                    "This plan does not allow the requested video quality.",
                    StatusCode::FORBIDDEN,
                ));
            }
        }
    }

    let private_root = private_storage_root();
    let base_path = tokio::fs::canonicalize(private_root.join(rendition_path))
        .await
        .map_err(|_| ApiError::NotFound)?;
    let full_path = tokio::fs::canonicalize(base_path.join(&relative_file))
        .await
        .map_err(|_| ApiError::NotFound)?;
    if !full_path.starts_with(&base_path) || !full_path.is_file() {
        return Err(ApiError::NotFound);
    }

    let ext = Path::new(&relative_file)
        .extension()
        .and_then(|e| e.to_str())
        .map(|s| s.to_ascii_lowercase())
        .unwrap_or_default();

    if ext == "m3u8" {
        let manifest = tokio::fs::read_to_string(&full_path)
            .await
            .map_err(|_| ApiError::NotFound)?;
        let manifest_base = Path::new(&relative_file)
            .parent()
            .and_then(|p| p.to_str())
            .unwrap_or("")
            .trim_matches('.');

        let rewritten_uris =
            rewrite_m3u8_uri_attributes(&manifest, manifest_base, asset_id, &session.session_id)?;
        let mut lines: Vec<String> = rewritten_uris.lines().map(ToOwned::to_owned).collect();
        if let Some(max_q) = max_quality {
            if Path::new(&relative_file)
                .file_name()
                .and_then(|n| n.to_str())
                == Some("master.m3u8")
            {
                lines = filter_master_quality(lines, max_q);
            }
        }
        for line in &mut lines {
            let trimmed = line.trim();
            if !trimmed.is_empty() && !trimmed.starts_with('#') {
                let joined = join_relative_media_path(manifest_base, trimmed)?;
                *line = sign_playback_media_url(asset_id, &joined, &session.session_id);
            }
        }

        let body = lines.join("\n");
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
        return Ok(resp);
    }

    let bytes = tokio::fs::read(&full_path)
        .await
        .map_err(|_| ApiError::NotFound)?;
    let mime = match ext.as_str() {
        "ts" => "video/mp2t",
        "m4s" => "video/iso.segment",
        "mp4" => "video/mp4",
        "m4a" => "audio/mp4",
        "aac" => "audio/aac",
        "vtt" | "webvtt" => "text/vtt",
        _ => "application/octet-stream",
    };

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

async fn save_download(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveDownloadPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    let existing: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM entertainment_downloads \
         WHERE entertainment_id = ? AND user_id = ? AND entertainment_type = ? AND deleted_at IS NULL \
         LIMIT 1",
    )
    .bind(payload.entertainment_id)
    .bind(user.id)
    .bind(&payload.entertainment_type)
    .fetch_optional(&state.pool)
    .await?;

    if existing.is_some() {
        return Ok(api_success(
            None,
            Some("Already downloaded."),
            StatusCode::OK,
        ));
    }

    let is_download: i8 = match payload.is_download {
        Some(Value::Bool(b)) => i8::from(b),
        Some(Value::Number(n)) => i8::from(n.as_i64().unwrap_or(0) != 0),
        Some(Value::String(ref s)) => i8::from(matches!(s.as_str(), "1" | "true" | "TRUE")),
        _ => 1,
    };

    sqlx::query(
        "INSERT INTO entertainment_downloads \
         (entertainment_id, user_id, entertainment_type, is_download, `type`, quality, device_id, url, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(payload.entertainment_id)
    .bind(user.id)
    .bind(&payload.entertainment_type)
    .bind(is_download)
    .bind(payload.download_type.as_deref())
    .bind(payload.quality.as_deref())
    .bind(payload.device_id.as_deref())
    .bind(payload.url.as_deref())
    .execute(&state.pool)
    .await?;

    Ok(api_success(
        None,
        Some("Movie downloaded successfully."),
        StatusCode::OK,
    ))
}

async fn delete_download(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteDownloadPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    let raw = match &payload.id {
        Value::String(s) => s.clone(),
        Value::Number(n) => n.to_string(),
        _ => String::new(),
    };
    let ids: Vec<u64> = raw
        .split(',')
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .filter_map(|s| s.parse::<u64>().ok())
        .collect();

    if ids.is_empty() {
        return Ok(api_error("Download removed.", StatusCode::BAD_REQUEST));
    }

    let placeholders = vec!["?"; ids.len()].join(", ");
    let sql =
        format!("DELETE FROM entertainment_downloads WHERE user_id = ? AND id IN ({placeholders})");
    let mut q = sqlx::query(&sql).bind(user.id);
    for id in ids {
        q = q.bind(id);
    }
    q.execute(&state.pool).await?;

    Ok(api_success(None, Some("Download removed."), StatusCode::OK))
}

async fn save_watch_content(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveWatchContentPayload>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    let entertainment_id = payload.entertainment_id.trim();
    if entertainment_id.is_empty() || entertainment_id.len() > 64 {
        return Err(ApiError::BadRequest("invalid entertainment_id"));
    }
    if !matches!(
        payload.entertainment_type.as_str(),
        "movie" | "tvshow" | "episode" | "video"
    ) {
        return Err(ApiError::BadRequest("invalid entertainment_type"));
    }

    let active_profile_raw: Option<Option<String>> = sqlx::query_scalar(
        "SELECT active_profile FROM devices \
         WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL \
         LIMIT 1",
    )
    .bind(user.id)
    .bind(user.token_id)
    .fetch_optional(&state.pool)
    .await?;

    let active_profile_id = active_profile_raw
        .flatten()
        .and_then(|s| s.trim().parse::<u64>().ok());

    let Some(profile_id) = active_profile_id else {
        return Ok(api_error(
            "Select an active viewing profile.",
            StatusCode::FORBIDDEN,
        ));
    };

    if let Some(req_profile_id) = payload.profile_id {
        if req_profile_id != profile_id {
            return Ok(api_error(
                "Select an active viewing profile.",
                StatusCode::FORBIDDEN,
            ));
        }
    }

    let mut tx = state.pool.begin().await?;
    sqlx::query(
        "INSERT INTO user_watch_histories \
         (entertainment_id, user_id, profile_id, entertainment_type, created_at, updated_at) \
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(entertainment_id)
    .bind(user.id)
    .bind(profile_id)
    .bind(&payload.entertainment_type)
    .execute(&mut *tx)
    .await?;

    sqlx::query(
        "DELETE FROM continue_watches \
         WHERE user_id = ? AND profile_id = ? AND entertainment_id = ? AND entertainment_type = ?",
    )
    .bind(user.id)
    .bind(profile_id)
    .bind(entertainment_id)
    .bind(&payload.entertainment_type)
    .execute(&mut *tx)
    .await?;

    tx.commit().await?;

    Ok(api_success(
        None,
        Some("Watch history saved."),
        StatusCode::OK,
    ))
}

async fn download_invoice(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(id): AxumPath<u64>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    let exists: Option<u64> =
        sqlx::query_scalar("SELECT id FROM subscriptions WHERE id = ? AND user_id = ? LIMIT 1")
            .bind(id)
            .bind(user.id)
            .fetch_optional(&state.pool)
            .await?;

    if exists.is_none() {
        return Ok(api_error("Subscription not found", StatusCode::NOT_FOUND));
    }

    let file_name = format!("invoices/invoice_{id}.pdf");
    let invoice_url =
        storage_url(Some(&file_name), "", "").unwrap_or_else(|| format!("/storage/{file_name}"));

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "invoice_url": invoice_url,
        })),
    )
        .into_response())
}

async fn download_pay_per_view_invoice(
    State(state): State<AppState>,
    headers: HeaderMap,
    AxumPath(id): AxumPath<u64>,
) -> Result<Response, ApiError> {
    let user = authenticate(&state, &headers).await?;

    let exists: Option<u64> =
        sqlx::query_scalar("SELECT id FROM pay_per_views WHERE id = ? AND user_id = ? LIMIT 1")
            .bind(id)
            .bind(user.id)
            .fetch_optional(&state.pool)
            .await?;

    if exists.is_none() {
        return Ok(api_error(
            "Pay-per-view purchase not found",
            StatusCode::NOT_FOUND,
        ));
    }

    let file_name = format!("invoices/ppv_invoice_{id}.pdf");
    let invoice_url =
        storage_url(Some(&file_name), "", "").unwrap_or_else(|| format!("/storage/{file_name}"));

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "invoice_url": invoice_url,
        })),
    )
        .into_response())
}

struct AuthzSuccess {
    content: ContentRow,
    profile: ProfileRow,
}

struct AuthzFailure {
    message: String,
    status: StatusCode,
}

async fn authorize_playback(
    pool: &MySqlPool,
    user: &AuthUser,
    content_id: &str,
    content_type: &str,
    profile_id: u64,
    headers: &HeaderMap,
) -> Result<AuthzSuccess, AuthzFailure> {
    let eligible: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE id = ? AND status = 1 AND is_banned = 0 AND deleted_at IS NULL",
    )
    .bind(user.id)
    .fetch_one(pool)
    .await
    .map_err(|_| AuthzFailure {
        message: "This account is not eligible for playback.".to_owned(),
        status: StatusCode::FORBIDDEN,
    })?;
    if eligible == 0 {
        return Err(AuthzFailure {
            message: "This account is not eligible for playback.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    }

    let profile: Option<ProfileRow> = sqlx::query_as(
        "SELECT id, is_child_profile FROM user_multi_profiles \
         WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(profile_id)
    .bind(user.id)
    .fetch_optional(pool)
    .await
    .map_err(|_| AuthzFailure {
        message: "The selected profile is unavailable.".to_owned(),
        status: StatusCode::FORBIDDEN,
    })?;

    let Some(profile) = profile else {
        return Err(AuthzFailure {
            message: "The selected profile is unavailable.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    };

    let device: Option<DeviceActivityRow> = sqlx::query_as(
        "SELECT id, last_activity FROM devices \
         WHERE user_id = ? AND sanctum_token_id = ? AND active_profile = ? AND deleted_at IS NULL \
         LIMIT 1",
    )
    .bind(user.id)
    .bind(user.token_id)
    .bind(profile.id.to_string())
    .fetch_optional(pool)
    .await
    .map_err(|_| AuthzFailure {
        message: "Select this profile on the current device before playback.".to_owned(),
        status: StatusCode::FORBIDDEN,
    })?;

    let Some(device) = device else {
        return Err(AuthzFailure {
            message: "Select this profile on the current device before playback.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    };

    let five_min_ago = Utc::now() - Duration::minutes(5);
    if device
        .last_activity
        .map(|t| t <= five_min_ago)
        .unwrap_or(true)
    {
        let _ = sqlx::query(
            "UPDATE devices SET last_activity = UTC_TIMESTAMP() \
             WHERE id = ? AND (last_activity IS NULL OR last_activity <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))",
        )
        .bind(device.id)
        .execute(pool)
        .await;
    }

    let content: Option<ContentRow> = match content_type {
        "movie" | "tvshow" => {
            sqlx::query_as(
                "SELECT e.id, e.`type`, CAST(NULL AS UNSIGNED) AS entertainment_id, \
                        e.movie_access AS access_policy, p.level AS plan_level, \
                        e.is_restricted, e.media_asset_id, e.video_upload_type, e.video_url_input \
                 FROM entertainments e \
                 LEFT JOIN plans p ON p.id = e.plan_id \
                 WHERE e.id = ? AND e.`type` = ? AND e.status = 1 AND e.deleted_at IS NULL \
                 LIMIT 1",
            )
            .bind(content_id)
            .bind(content_type)
            .fetch_optional(pool)
            .await
        }
        "episode" => {
            sqlx::query_as(
                "SELECT ep.id, CAST('episode' AS CHAR) AS `type`, ep.entertainment_id, \
                        ep.access AS access_policy, p.level AS plan_level, \
                        ep.is_restricted, ep.media_asset_id, ep.video_upload_type, ep.video_url_input \
                 FROM episodes ep \
                 LEFT JOIN plans p ON p.id = ep.plan_id \
                 WHERE ep.id = ? AND ep.status = 1 AND ep.deleted_at IS NULL \
                 LIMIT 1",
            )
            .bind(content_id)
            .fetch_optional(pool)
            .await
        }
        "video" => {
            sqlx::query_as(
                "SELECT v.id, CAST('video' AS CHAR) AS `type`, CAST(NULL AS UNSIGNED) AS entertainment_id, \
                        v.access AS access_policy, p.level AS plan_level, \
                        v.is_restricted, v.media_asset_id, v.video_upload_type, v.video_url_input \
                 FROM videos v \
                 LEFT JOIN plans p ON p.id = v.plan_id \
                 WHERE v.id = ? AND v.status = 1 AND v.deleted_at IS NULL \
                 LIMIT 1",
            )
            .bind(content_id)
            .fetch_optional(pool)
            .await
        }
        _ => {
            return Err(AuthzFailure {
                message: "This content type is not available for playback.".to_owned(),
                status: StatusCode::FORBIDDEN,
            })
        }
    }
    .map_err(|_| AuthzFailure {
        message: "This content is unavailable.".to_owned(),
        status: StatusCode::FORBIDDEN,
    })?;

    let Some(content) = content else {
        return Err(AuthzFailure {
            message: "This content is unavailable.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    };

    assert_within_licensing_window(pool, &content, content_type).await?;
    assert_allowed_territories(pool, &content, content_type, headers).await?;

    if profile.is_child_profile.unwrap_or(0) == 1 && content.is_restricted.unwrap_or(0) == 1 {
        return Err(AuthzFailure {
            message: "This title is not available for a child profile.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    }

    let access = content
        .access_policy
        .as_deref()
        .unwrap_or("")
        .to_lowercase();

    if access == "free" {
        return Ok(AuthzSuccess { content, profile });
    }

    if matches!(access.as_str(), "pay-per-view" | "unlock") {
        let row_type = content.row_type.as_deref().unwrap_or(content_type);
        let purchased: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM pay_per_views pv \
             WHERE pv.user_id = ? AND pv.movie_id = ? AND pv.`type` IN (?, ?) \
               AND (pv.view_expiry_date IS NULL OR pv.view_expiry_date > UTC_TIMESTAMP()) \
               AND EXISTS ( \
                   SELECT 1 FROM payperviewstransactions pvt \
                   WHERE pvt.pay_per_view_id = pv.id \
                     AND ( \
                         (pvt.payment_type = 'free' AND pvt.amount = 0) \
                         OR EXISTS ( \
                             SELECT 1 FROM verified_payments vp \
                             WHERE vp.gateway = pvt.payment_type \
                               AND vp.provider_reference = pvt.transaction_id \
                               AND vp.user_id = pvt.user_id \
                               AND vp.purchase_type = 'pay_per_view' \
                               AND vp.fulfillment_type = 'pay_per_view' \
                               AND vp.fulfillment_id = pvt.pay_per_view_id \
                               AND vp.fulfilled_at IS NOT NULL \
                         ) \
                     ) \
               )",
        )
        .bind(user.id)
        .bind(content.id)
        .bind(content_type)
        .bind(row_type)
        .fetch_one(pool)
        .await
        .unwrap_or(0);

        if purchased > 0 {
            return Ok(AuthzSuccess { content, profile });
        }
        return Err(AuthzFailure {
            message: "An active purchase is required to watch this title.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    }

    if matches!(access.as_str(), "paid" | "premium" | "subscription") {
        let sub: Option<SubscriptionLimitRow> = sqlx::query_as(
            "SELECT s.plan_type, p.level AS plan_level, s.level AS sub_level \
             FROM subscriptions s \
             LEFT JOIN plans p ON p.id = s.plan_id \
             WHERE s.user_id = ? AND s.status = 'active' \
               AND (s.end_date IS NULL OR s.end_date > UTC_TIMESTAMP()) \
             ORDER BY s.id DESC LIMIT 1",
        )
        .bind(user.id)
        .fetch_optional(pool)
        .await
        .map_err(|_| AuthzFailure {
            message: "An active subscription with the required plan is needed.".to_owned(),
            status: StatusCode::FORBIDDEN,
        })?;

        let subscriber_level = sub
            .as_ref()
            .and_then(|s| s.plan_level.or(s.sub_level))
            .unwrap_or(0);
        let required_level = content.plan_level.unwrap_or(0);

        if sub.is_some() && required_level > 0 && subscriber_level >= required_level {
            return Ok(AuthzSuccess { content, profile });
        }
        return Err(AuthzFailure {
            message: "An active subscription with the required plan is needed.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    }

    Err(AuthzFailure {
        message: "This title does not have a valid access policy.".to_owned(),
        status: StatusCode::FORBIDDEN,
    })
}

async fn assert_within_licensing_window(
    pool: &MySqlPool,
    content: &ContentRow,
    content_type: &str,
) -> Result<(), AuthzFailure> {
    let mapped_type = match content_type {
        "movie" | "tvshow" => "entertainment",
        "episode" => "episode",
        _ => "video",
    };

    let mut windows: Vec<LicenseWindowRow> = Vec::new();
    if content_type == "episode" {
        if let Some(parent_id) = content.entertainment_id {
            if let Ok(Some(w)) = sqlx::query_as::<_, LicenseWindowRow>(
                "SELECT starts_at, ends_at FROM content_license_windows \
                 WHERE content_type = 'entertainment' AND content_id = ? LIMIT 1",
            )
            .bind(parent_id.to_string())
            .fetch_optional(pool)
            .await
            {
                windows.push(w);
            }
        }
    }

    if let Ok(Some(w)) = sqlx::query_as::<_, LicenseWindowRow>(
        "SELECT starts_at, ends_at FROM content_license_windows \
         WHERE content_type = ? AND content_id = ? LIMIT 1",
    )
    .bind(mapped_type)
    .bind(content.id.to_string())
    .fetch_optional(pool)
    .await
    {
        windows.push(w);
    }

    let now = Utc::now();
    for w in windows {
        let starts_future = w.starts_at.map(|s| s > now).unwrap_or(false);
        let ended_past = w.ends_at.map(|e| e <= now).unwrap_or(false);
        let inverted = match (w.starts_at, w.ends_at) {
            (Some(s), Some(e)) => e <= s,
            _ => false,
        };
        if starts_future || ended_past || inverted {
            return Err(AuthzFailure {
                message: "This title is outside its licensed playback window.".to_owned(),
                status: StatusCode::FORBIDDEN,
            });
        }
    }

    Ok(())
}

async fn assert_allowed_territories(
    pool: &MySqlPool,
    content: &ContentRow,
    content_type: &str,
    headers: &HeaderMap,
) -> Result<(), AuthzFailure> {
    let mapped_type = match content_type {
        "movie" | "tvshow" => "entertainment",
        "episode" => "episode",
        _ => "video",
    };

    let mut items: Vec<(&str, String)> = Vec::new();
    if content_type == "episode" {
        if let Some(parent_id) = content.entertainment_id {
            items.push(("entertainment", parent_id.to_string()));
        }
    }
    items.push((mapped_type, content.id.to_string()));

    let mut policies: Vec<Vec<String>> = Vec::new();
    for (lt, lid) in items {
        let codes: Vec<String> = sqlx::query_scalar(
            "SELECT country_code FROM content_license_territories WHERE content_type = ? AND content_id = ?",
        )
        .bind(lt)
        .bind(lid)
        .fetch_all(pool)
        .await
        .unwrap_or_default();
        if !codes.is_empty() {
            policies.push(codes);
        }
    }

    if policies.is_empty() {
        return Ok(());
    }

    let resolved = resolve_trusted_country(pool, headers).await;
    for allowed in policies {
        match resolved.as_deref() {
            Some(cc) if allowed.iter().any(|c| c == cc) => {}
            _ => {
                return Err(AuthzFailure {
                    message: "This title is not licensed for playback in this territory."
                        .to_owned(),
                    status: StatusCode::FORBIDDEN,
                });
            }
        }
    }

    Ok(())
}

async fn resolve_trusted_country(pool: &MySqlPool, headers: &HeaderMap) -> Option<String> {
    let header_name = env::var("TRUSTED_GEO_COUNTRY_HEADER").ok()?;
    let header_name = header_name.trim();
    if header_name.is_empty() {
        return None;
    }
    let cidrs = env::var("TRUSTED_GEO_PROXY_CIDRS").unwrap_or_default();
    if cidrs.trim().is_empty() {
        return None;
    }
    let remote_ip: Option<IpAddr> = headers
        .get("x-real-ip")
        .or_else(|| headers.get("x-forwarded-for"))
        .and_then(|v| v.to_str().ok())
        .and_then(|s| s.split(',').next())
        .and_then(|s| s.trim().parse().ok());

    let remote_ip = remote_ip?;
    let edge_trusted = cidrs
        .split(',')
        .any(|cidr| ip_in_cidr(remote_ip, cidr.trim()));
    if !edge_trusted {
        return None;
    }

    let code = headers
        .get(header_name)
        .and_then(|v| v.to_str().ok())
        .map(|s| s.trim().to_ascii_uppercase())?;
    if code.len() != 2
        || !code.chars().all(|c| c.is_ascii_uppercase())
        || matches!(code.as_str(), "XX" | "T1" | "A1")
    {
        return None;
    }

    let exists: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM countries WHERE status = 1 AND deleted_at IS NULL AND UPPER(code) = ?",
    )
    .bind(&code)
    .fetch_one(pool)
    .await
    .unwrap_or(0);

    (exists > 0).then_some(code)
}

fn ip_in_cidr(ip: IpAddr, cidr: &str) -> bool {
    let Some((net_str, prefix_str)) = cidr.split_once('/') else {
        return cidr.parse::<IpAddr>().map(|n| n == ip).unwrap_or(false);
    };
    let Ok(net) = net_str.parse::<IpAddr>() else {
        return false;
    };
    let Ok(prefix) = prefix_str.parse::<u32>() else {
        return false;
    };
    match (ip, net) {
        (IpAddr::V4(a), IpAddr::V4(b)) if prefix <= 32 => {
            let mask = if prefix == 0 {
                0
            } else {
                !0u32 << (32 - prefix)
            };
            (u32::from(a) & mask) == (u32::from(b) & mask)
        }
        (IpAddr::V6(a), IpAddr::V6(b)) if prefix <= 128 => {
            let mask = if prefix == 0 {
                0
            } else {
                !0u128 << (128 - prefix)
            };
            (u128::from(a) & mask) == (u128::from(b) & mask)
        }
        _ => false,
    }
}

async fn maximum_video_quality(pool: &MySqlPool, user_id: u64) -> Result<Option<i64>, ApiError> {
    let plan_type: Option<Option<String>> = sqlx::query_scalar(
        "SELECT plan_type FROM subscriptions \
         WHERE user_id = ? AND status = 'active' AND (end_date IS NULL OR end_date > UTC_TIMESTAMP()) \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;

    Ok(plan_type.flatten().and_then(|pt| {
        crate::domains::auth::tv_qr::extract_integer_limit(&pt, "max-video-quality")
    }))
}

async fn concurrent_stream_limit(pool: &MySqlPool, user_id: u64) -> Result<i64, ApiError> {
    let plan_type: Option<Option<String>> = sqlx::query_scalar(
        "SELECT plan_type FROM subscriptions \
         WHERE user_id = ? AND status = 'active' AND (end_date IS NULL OR end_date > UTC_TIMESTAMP()) \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;

    let limit = plan_type.flatten().and_then(|pt| {
        crate::domains::auth::tv_qr::extract_integer_limit(&pt, "simultaneous-streams").or_else(
            || crate::domains::auth::tv_qr::extract_integer_limit(&pt, "concurrent-streams"),
        )
    });

    Ok(limit.map(|l| l.min(10)).unwrap_or(1))
}

async fn start_playback_session(
    pool: &MySqlPool,
    user: &AuthUser,
    profile_id: u64,
    content_id: &str,
    content_type: &str,
) -> Result<(String, DateTime<Utc>), AuthzFailure> {
    let mut tx = pool.begin().await.map_err(|_| AuthzFailure {
        message: "Database error.".to_owned(),
        status: StatusCode::SERVICE_UNAVAILABLE,
    })?;

    let account: Option<UserEligibilityRow> =
        sqlx::query_as("SELECT status, is_banned FROM users WHERE id = ? LIMIT 1 FOR UPDATE")
            .bind(user.id)
            .fetch_optional(&mut *tx)
            .await
            .map_err(|_| AuthzFailure {
                message: "This account is not eligible for playback.".to_owned(),
                status: StatusCode::FORBIDDEN,
            })?;

    let Some(account) = account else {
        return Err(AuthzFailure {
            message: "This account is not eligible for playback.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    };
    if account.status.unwrap_or(0) != 1 || account.is_banned.unwrap_or(0) != 0 {
        return Err(AuthzFailure {
            message: "This account is not eligible for playback.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    }

    let now = Utc::now();
    let expires_at = now + Duration::seconds(HEARTBEAT_TTL_SECONDS);

    let _ = sqlx::query(
        "UPDATE playback_sessions SET ended_at = ?, updated_at = ? \
         WHERE user_id = ? AND ended_at IS NULL AND expires_at <= ?",
    )
    .bind(now.naive_utc())
    .bind(now.naive_utc())
    .bind(user.id)
    .bind(now.naive_utc())
    .execute(&mut *tx)
    .await;

    let active: Option<(u64, String)> = sqlx::query_as(
        "SELECT id, session_id FROM playback_sessions \
         WHERE user_id = ? AND ended_at IS NULL AND expires_at > ? \
           AND device_token_id = ? AND profile_id = ? AND content_id = ? AND content_type = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(user.id)
    .bind(now.naive_utc())
    .bind(user.token_id)
    .bind(profile_id)
    .bind(content_id)
    .bind(content_type)
    .fetch_optional(&mut *tx)
    .await
    .map_err(|_| AuthzFailure {
        message: "Failed to check playback session.".to_owned(),
        status: StatusCode::SERVICE_UNAVAILABLE,
    })?;

    let session_id = if let Some((active_id, existing_sid)) = active {
        sqlx::query(
            "UPDATE playback_sessions SET last_heartbeat_at = ?, expires_at = ?, updated_at = ? WHERE id = ?",
        )
        .bind(now.naive_utc())
        .bind(expires_at.naive_utc())
        .bind(now.naive_utc())
        .bind(active_id)
        .execute(&mut *tx)
        .await
        .map_err(|_| AuthzFailure {
            message: "Failed to update playback session.".to_owned(),
            status: StatusCode::SERVICE_UNAVAILABLE,
        })?;
        existing_sid
    } else {
        let limit = concurrent_stream_limit(pool, user.id).await.unwrap_or(1);
        let active_count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM playback_sessions \
             WHERE user_id = ? AND ended_at IS NULL AND expires_at > ?",
        )
        .bind(user.id)
        .bind(now.naive_utc())
        .fetch_one(&mut *tx)
        .await
        .unwrap_or(0);

        if active_count >= limit {
            return Err(AuthzFailure {
                message: "The simultaneous stream limit has been reached.".to_owned(),
                status: StatusCode::FORBIDDEN,
            });
        }

        let new_sid = Uuid::new_v4().to_string();
        sqlx::query(
            "INSERT INTO playback_sessions \
             (session_id, user_id, device_token_id, profile_id, content_id, content_type, last_heartbeat_at, expires_at, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        )
        .bind(&new_sid)
        .bind(user.id)
        .bind(user.token_id)
        .bind(profile_id)
        .bind(content_id)
        .bind(content_type)
        .bind(now.naive_utc())
        .bind(expires_at.naive_utc())
        .bind(now.naive_utc())
        .bind(now.naive_utc())
        .execute(&mut *tx)
        .await
        .map_err(|_| AuthzFailure {
            message: "Failed to create playback session.".to_owned(),
            status: StatusCode::SERVICE_UNAVAILABLE,
        })?;
        new_sid
    };

    tx.commit().await.map_err(|_| AuthzFailure {
        message: "Failed to commit playback session.".to_owned(),
        status: StatusCode::SERVICE_UNAVAILABLE,
    })?;

    Ok((session_id, expires_at))
}

async fn renew_playback_session(
    pool: &MySqlPool,
    user: &AuthUser,
    session_id: &str,
) -> Result<DateTime<Utc>, AuthzFailure> {
    let mut tx = pool.begin().await.map_err(|_| AuthzFailure {
        message: "Database error.".to_owned(),
        status: StatusCode::SERVICE_UNAVAILABLE,
    })?;

    let account: Option<UserEligibilityRow> =
        sqlx::query_as("SELECT status, is_banned FROM users WHERE id = ? LIMIT 1 FOR UPDATE")
            .bind(user.id)
            .fetch_optional(&mut *tx)
            .await
            .map_err(|_| AuthzFailure {
                message: "This account is not eligible for playback.".to_owned(),
                status: StatusCode::FORBIDDEN,
            })?;

    let Some(account) = account else {
        return Err(AuthzFailure {
            message: "This account is not eligible for playback.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    };
    if account.status.unwrap_or(0) != 1 || account.is_banned.unwrap_or(0) != 0 {
        return Err(AuthzFailure {
            message: "This account is not eligible for playback.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    }

    let now = Utc::now();
    let expires_at = now + Duration::seconds(HEARTBEAT_TTL_SECONDS);

    let updated = sqlx::query(
        "UPDATE playback_sessions \
         SET last_heartbeat_at = ?, expires_at = ?, updated_at = ? \
         WHERE session_id = ? AND user_id = ? AND device_token_id = ? \
           AND ended_at IS NULL AND expires_at > ?",
    )
    .bind(now.naive_utc())
    .bind(expires_at.naive_utc())
    .bind(now.naive_utc())
    .bind(session_id)
    .bind(user.id)
    .bind(user.token_id)
    .bind(now.naive_utc())
    .execute(&mut *tx)
    .await
    .map_err(|_| AuthzFailure {
        message: "Playback session has expired or was revoked.".to_owned(),
        status: StatusCode::FORBIDDEN,
    })?;

    if updated.rows_affected() != 1 {
        return Err(AuthzFailure {
            message: "Playback session has expired or was revoked.".to_owned(),
            status: StatusCode::FORBIDDEN,
        });
    }

    tx.commit().await.map_err(|_| AuthzFailure {
        message: "Database error.".to_owned(),
        status: StatusCode::SERVICE_UNAVAILABLE,
    })?;

    Ok(expires_at)
}

#[allow(clippy::too_many_arguments)]
async fn record_diagnostic_event(
    pool: &MySqlPool,
    user: &AuthUser,
    event_code: &str,
    content_type: Option<&str>,
    content_id: Option<&str>,
    session_id: Option<&str>,
    duration_ms: Option<u32>,
    quality: Option<&str>,
) -> Result<(), ApiError> {
    let device_id: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM devices WHERE user_id = ? AND sanctum_token_id = ? LIMIT 1",
    )
    .bind(user.id)
    .bind(user.token_id)
    .fetch_optional(pool)
    .await?;

    sqlx::query(
        "INSERT INTO playback_diagnostic_events \
         (user_id, device_id, session_id, event_code, content_type, content_id, duration_ms, quality, occurred_at, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user.id)
    .bind(device_id)
    .bind(session_id)
    .bind(event_code)
    .bind(content_type)
    .bind(content_id)
    .bind(duration_ms)
    .bind(quality)
    .execute(pool)
    .await?;

    Ok(())
}

async fn is_media_asset_ready(pool: &MySqlPool, asset: &MediaAssetRow) -> Result<bool, ApiError> {
    if asset.status != "ready" {
        return Ok(false);
    }
    if asset.processing_provider.as_deref() == Some("bunny") {
        let has_video_id = asset
            .provider_video_id
            .as_deref()
            .map(|s| !s.trim().is_empty())
            .unwrap_or(false);
        let meta: Value = asset
            .provider_metadata
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or(Value::Null);
        let provider_status = meta.get("status").and_then(Value::as_i64).unwrap_or(-1);
        let has_resolutions = meta
            .get("available_resolutions")
            .and_then(Value::as_array)
            .map(|a| !a.is_empty())
            .unwrap_or(false);
        let valid_duration = meta
            .get("duration")
            .and_then(Value::as_f64)
            .map(|d| d > 0.0)
            .unwrap_or(false);
        return Ok(has_video_id && provider_status == 3 && has_resolutions && valid_duration);
    }

    if asset.disk != "private" {
        return Ok(false);
    }
    let root = private_storage_root();
    let Some(rendition) = asset
        .rendition_path
        .as_deref()
        .map(|s| s.trim_matches('/'))
        .filter(|s| !s.is_empty())
    else {
        return Ok(false);
    };

    let source_ok = root
        .join(asset.source_path.trim_start_matches('/'))
        .is_file();
    let master_ok = root.join(rendition).join("master.m3u8").is_file();
    let dash_ok = root.join(rendition).join("manifest.mpd").is_file();
    let poster_ok = root.join(rendition).join("poster.jpg").is_file();

    let meta: Value = asset
        .metadata
        .as_deref()
        .and_then(|s| serde_json::from_str(s).ok())
        .unwrap_or(Value::Null);
    let has_video = meta
        .get("Streams")
        .and_then(Value::as_array)
        .map(|streams| {
            streams.iter().any(|s| {
                s.get("codec_type").and_then(Value::as_str) == Some("video")
                    && s.get("width").and_then(Value::as_i64).unwrap_or(0) > 0
                    && s.get("height").and_then(Value::as_i64).unwrap_or(0) > 0
            })
        })
        .unwrap_or(false);
    let has_duration = meta
        .get("Format")
        .and_then(|f| f.get("duration"))
        .and_then(|d| match d {
            Value::Number(n) => n.as_f64(),
            Value::String(s) => s.parse::<f64>().ok(),
            _ => None,
        })
        .map(|d| d > 0.0)
        .unwrap_or(false);

    let tracks: Vec<AssetTrackRow> = sqlx::query_as(
        "SELECT disk, path FROM media_asset_tracks WHERE media_asset_id = ? AND deleted_at IS NULL",
    )
    .bind(asset.id)
    .fetch_all(pool)
    .await?;

    let tracks_ok = tracks
        .iter()
        .all(|t| t.disk == "private" && root.join(t.path.trim_start_matches('/')).is_file());

    Ok(source_ok && has_video && has_duration && master_ok && dash_ok && poster_ok && tracks_ok)
}

async fn load_playback_qualities(
    pool: &MySqlPool,
    content: &ContentRow,
    content_type: &str,
) -> Result<Vec<Value>, ApiError> {
    let default_type = content
        .video_upload_type
        .as_deref()
        .unwrap_or("URL")
        .trim()
        .to_owned();
    let raw_input = content.video_url_input.as_deref().unwrap_or("").trim();
    let default_url = if default_type == "Local" {
        storage_url(Some(raw_input), "video", content_type).unwrap_or_default()
    } else {
        raw_input.to_owned()
    };

    let mut qualities = vec![json!({
        "quality": "default_quality",
        "url": default_url,
        "url_type": default_type,
    })];

    let rows: Vec<StreamMappingRow> = match content_type {
        "movie" | "tvshow" => {
            sqlx::query_as(
                "SELECT id, `type` AS url_type, url, quality FROM entertainment_stream_content_mappings WHERE entertainment_id = ?",
            )
            .bind(content.id)
            .fetch_all(pool)
            .await?
        }
        "episode" => {
            sqlx::query_as(
                "SELECT id, `type` AS url_type, url, quality FROM episode_stream_content_mappings WHERE episode_id = ?",
            )
            .bind(content.id)
            .fetch_all(pool)
            .await?
        }
        _ => {
            sqlx::query_as(
                "SELECT id, `type` AS url_type, url, quality FROM video_stream_content_mappings WHERE video_id = ?",
            )
            .bind(content.id)
            .fetch_all(pool)
            .await?
        }
    };

    for row in rows {
        let u_type = row.url_type.as_deref().unwrap_or("").trim().to_owned();
        let raw_u = row.url.as_deref().unwrap_or("").trim();
        let resolved_u = if u_type == "Local" {
            storage_url(Some(raw_u), "video", content_type).unwrap_or_default()
        } else {
            raw_u.to_owned()
        };
        qualities.push(json!({
            "id": row.id,
            "quality": row.quality.as_deref().unwrap_or("").trim(),
            "url_type": u_type,
            "url": resolved_u,
        }));
    }

    Ok(qualities)
}

fn authorize_bunny_playback(asset: &MediaAssetRow) -> Result<String, ()> {
    let (url, _) = authorize_bunny_playback_with_ttl(asset)?;
    Ok(url)
}

fn authorize_bunny_playback_with_ttl(asset: &MediaAssetRow) -> Result<(String, String), ()> {
    let host = env::var("BUNNY_CDN_HOSTNAME").unwrap_or_default();
    let key = env::var("BUNNY_TOKEN_AUTH_KEY").unwrap_or_default();
    let host = host
        .trim()
        .trim_start_matches("https://")
        .trim_start_matches("http://");
    let key = key.trim();
    let guid = asset.provider_video_id.as_deref().unwrap_or("").trim();
    if host.is_empty() || key.is_empty() || guid.is_empty() {
        return Err(());
    }
    let ttl = env::var("BUNNY_PLAYBACK_TOKEN_TTL")
        .ok()
        .and_then(|v| v.parse::<i64>().ok())
        .unwrap_or(300)
        .clamp(30, 3600);
    let expires = Utc::now().timestamp() + ttl;
    let token_path = format!("/{guid}/");
    let path = format!("/{guid}/playlist.m3u8");
    let mut mac = HmacSha256::new_from_slice(key.as_bytes()).map_err(|_| ())?;
    mac.update(format!("{token_path}{expires}").as_bytes());
    let sig = general_purpose::URL_SAFE_NO_PAD.encode(mac.finalize().into_bytes());
    let encoded_tp = percent_encode(&token_path);
    let url = format!(
        "https://{host}/bcdn_token=HS256-{sig}&expires={expires}&token_path={encoded_tp}{path}"
    );
    let exp_iso = DateTime::from_timestamp(expires, 0)
        .unwrap_or_else(Utc::now)
        .to_rfc3339();
    Ok((url, exp_iso))
}

fn app_key_bytes() -> Vec<u8> {
    let raw = env::var("APP_KEY").unwrap_or_default();
    let trimmed = raw.trim();
    if let Some(b64) = trimmed.strip_prefix("base64:") {
        if let Ok(decoded) = general_purpose::STANDARD.decode(b64) {
            return decoded;
        }
    }
    trimmed.as_bytes().to_vec()
}

fn sign_playback_media_url(asset_id: u64, file: &str, session_id: &str) -> String {
    let base_url = env::var("APP_URL")
        .unwrap_or_else(|_| "http://localhost".to_owned())
        .trim_end_matches('/')
        .to_owned();
    let expires = Utc::now().timestamp() + 110;
    let clean_file = file.trim_start_matches('/');
    let unsigned = format!(
        "{base_url}/api/v3/playback/media/{asset_id}/{clean_file}?expires={expires}&sessionId={}",
        percent_encode(session_id)
    );
    let key = app_key_bytes();
    let sig = if let Ok(mut mac) = HmacSha256::new_from_slice(&key) {
        mac.update(unsigned.as_bytes());
        hex::encode(mac.finalize().into_bytes())
    } else {
        String::new()
    };
    format!("{unsigned}&signature={sig}")
}

fn verify_laravel_signed_url(
    asset_id: u64,
    file: &str,
    raw_query: &str,
    params: &[(String, String)],
    headers: &HeaderMap,
) -> bool {
    let Some(expires_str) = params
        .iter()
        .find(|(k, _)| k == "expires")
        .map(|(_, v)| v.as_str())
    else {
        return false;
    };
    let Ok(expires) = expires_str.parse::<i64>() else {
        return false;
    };
    if expires < Utc::now().timestamp() {
        return false;
    }

    let Some(signature) = params
        .iter()
        .find(|(k, _)| k == "signature")
        .map(|(_, v)| v.as_str())
    else {
        return false;
    };
    let Ok(sig_bytes) = hex::decode(signature) else {
        return false;
    };

    let key = app_key_bytes();
    if key.is_empty() {
        return false;
    }

    let query_without_sig: Vec<&str> = raw_query
        .split('&')
        .filter(|part| !part.is_empty() && !part.starts_with("signature="))
        .collect();
    let qs = query_without_sig.join("&");
    let clean_file = file.trim_start_matches('/');
    let path = format!("/api/v3/playback/media/{asset_id}/{clean_file}");

    let mut candidate_bases = Vec::new();
    if let Ok(app_url) = env::var("APP_URL") {
        let trimmed = app_url.trim().trim_end_matches('/');
        if !trimmed.is_empty() {
            candidate_bases.push(trimmed.to_owned());
        }
    }
    if let Some(host) = headers.get("host").and_then(|h| h.to_str().ok()) {
        let proto = headers
            .get("x-forwarded-proto")
            .and_then(|p| p.to_str().ok())
            .unwrap_or("http");
        candidate_bases.push(format!("{proto}://{host}"));
        if proto == "http" {
            candidate_bases.push(format!("https://{host}"));
        }
    }

    for base in candidate_bases {
        let unsigned = if qs.is_empty() {
            format!("{base}{path}")
        } else {
            format!("{base}{path}?{qs}")
        };
        if let Ok(mut mac) = HmacSha256::new_from_slice(&key) {
            mac.update(unsigned.as_bytes());
            if mac.verify_slice(&sig_bytes).is_ok() {
                return true;
            }
        }
    }

    false
}

fn parse_query_params(raw_query: &str) -> Vec<(String, String)> {
    raw_query
        .split('&')
        .filter(|p| !p.is_empty())
        .filter_map(|pair| {
            let (k, v) = pair.split_once('=')?;
            Some((k.to_owned(), v.to_owned()))
        })
        .collect()
}

fn percent_encode(input: &str) -> String {
    let mut out = String::with_capacity(input.len());
    for byte in input.bytes() {
        match byte {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' => {
                out.push(byte as char);
            }
            _ => {
                out.push('%');
                out.push_str(&format!("{byte:02X}"));
            }
        }
    }
    out
}

fn private_storage_root() -> PathBuf {
    if let Ok(p) = env::var("STORAGE_PRIVATE_ROOT") {
        if !p.trim().is_empty() {
            return PathBuf::from(p);
        }
    }
    PathBuf::from("apps/api/storage/app/private")
}

fn normalize_relative_media_path(path: &str) -> Result<String, ApiError> {
    if path.is_empty() || path.contains('\0') || path.contains('\\') || path.starts_with('/') {
        return Err(ApiError::NotFound);
    }
    if path.split('/').any(|seg| seg == "." || seg == "..") {
        return Err(ApiError::NotFound);
    }
    let ext = Path::new(path)
        .extension()
        .and_then(|e| e.to_str())
        .map(|s| s.to_ascii_lowercase())
        .unwrap_or_default();
    if !matches!(
        ext.as_str(),
        "m3u8" | "ts" | "m4s" | "mp4" | "m4a" | "aac" | "vtt" | "webvtt"
    ) {
        return Err(ApiError::NotFound);
    }
    Ok(path.to_owned())
}

fn join_relative_media_path(base: &str, file: &str) -> Result<String, ApiError> {
    if file.contains("://") || file.contains('?') {
        return Err(ApiError::NotFound);
    }
    let trimmed = file.trim_start_matches('/');
    let joined = if base.is_empty() {
        trimmed.to_owned()
    } else {
        format!("{base}/{trimmed}")
    };
    normalize_relative_media_path(&joined)
}

fn rewrite_m3u8_uri_attributes(
    manifest: &str,
    manifest_base: &str,
    asset_id: u64,
    session_id: &str,
) -> Result<String, ApiError> {
    let mut out = String::with_capacity(manifest.len());
    let mut rest = manifest;
    while let Some(idx) = rest.find("URI=\"") {
        out.push_str(&rest[..idx + 5]);
        let after_quote = &rest[idx + 5..];
        let Some(end_quote) = after_quote.find('"') else {
            out.push_str(after_quote);
            return Ok(out);
        };
        let uri_val = &after_quote[..end_quote];
        let joined = join_relative_media_path(manifest_base, uri_val)?;
        out.push_str(&sign_playback_media_url(asset_id, &joined, session_id));
        out.push('"');
        rest = &after_quote[end_quote + 1..];
    }
    out.push_str(rest);
    Ok(out)
}

fn extract_quality_from_path(path: &str) -> Option<i64> {
    for q in [480i64, 720, 1080, 1440, 2160] {
        let token = format!("{q}p");
        if let Some(pos) = path.to_ascii_lowercase().find(&token) {
            let before_ok = pos == 0 || path.as_bytes()[pos - 1] == b'/';
            let after_idx = pos + token.len();
            let after_ok =
                after_idx == path.len() || matches!(path.as_bytes()[after_idx], b'_' | b'.' | b'-');
            if before_ok && after_ok {
                return Some(q);
            }
        }
    }
    None
}

fn filter_master_quality(lines: Vec<String>, max_quality: i64) -> Vec<String> {
    let mut filtered = Vec::with_capacity(lines.len());
    let mut skip_variant_uri = false;
    for line in lines {
        let trimmed = line.trim();
        if let Some(rest) = trimmed.strip_prefix("#EXT-X-STREAM-INF:") {
            let height = parse_resolution_height(rest);
            skip_variant_uri = height.map(|h| h > max_quality).unwrap_or(false);
            if skip_variant_uri {
                continue;
            }
        } else if skip_variant_uri && !trimmed.is_empty() && !trimmed.starts_with('#') {
            skip_variant_uri = false;
            continue;
        } else {
            skip_variant_uri = false;
        }
        filtered.push(line);
    }
    filtered
}

fn parse_resolution_height(attrs: &str) -> Option<i64> {
    let pos = attrs.find("RESOLUTION=")?;
    let after = &attrs[pos + "RESOLUTION=".len()..];
    let x_pos = after.find('x')?;
    let height_part = &after[x_pos + 1..];
    let digits: String = height_part
        .chars()
        .take_while(|c| c.is_ascii_digit())
        .collect();
    digits.parse::<i64>().ok()
}

fn validate_uuid(raw: &str) -> Result<Uuid, ApiError> {
    Uuid::parse_str(raw.trim()).map_err(|_| ApiError::BadRequest("invalid session_id UUID"))
}
