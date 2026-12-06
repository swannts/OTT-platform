//! Media Administration, Bunny Stream Webhook, Image BlurHash, Video Catalog,
//! Content Workflow, Content Licensing, Content Rights, and LiveTV Operations endpoints.

use std::{
    collections::{HashMap, HashSet},
    path::{Path as FsPath, PathBuf},
};

use axum::{
    body::Bytes,
    extract::{Multipart, Path, Query, State},
    http::{header, HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{delete, get, patch, post, put},
    Json, Router,
};
use chrono::{DateTime, NaiveDate, NaiveDateTime, Utc};
use hmac::{Hmac, Mac};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, MySql, QueryBuilder};
use tokio::io::AsyncWriteExt;
use uuid::Uuid;

use crate::{
    shared::{has_permission, pagination_bounds, require_admin_permission},
    ApiError, AppState,
};

type HmacSha256 = Hmac<Sha256>;

const MAX_UPLOAD_BYTES: u64 = 10 * 1024 * 1024 * 1024;
const CHUNK_SIZE_BYTES: u64 = 8 * 1024 * 1024;

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/webhooks/bunny-stream", post(bunny_stream_webhook))
        .route("/api/v3/image-blurhash", get(image_blurhash))
        // Media administration
        .route("/api/admin/media/overview", get(media_overview))
        .route("/api/admin/media/storage", get(media_storage))
        .route("/api/admin/media/assets", get(media_assets_index))
        .route("/api/admin/media/archived", get(media_archived))
        .route(
            "/api/admin/media/content-options",
            get(media_content_options),
        )
        .route(
            "/api/admin/media/provider-status",
            get(media_provider_status),
        )
        .route(
            "/api/admin/media/processing-jobs",
            get(media_processing_jobs),
        )
        .route("/api/admin/media/drm", get(media_drm_config))
        .route(
            "/api/admin/media/assets/{asset}",
            get(media_asset_show)
                .patch(media_asset_update)
                .delete(media_asset_destroy),
        )
        .route(
            "/api/admin/media/assets/{asset}/preview",
            get(media_asset_preview),
        )
        .route(
            "/api/admin/media/assets/{asset}/preview/{*file}",
            get(media_asset_preview_file),
        )
        .route(
            "/api/admin/media/assets/{asset}/versions",
            get(media_asset_versions),
        )
        .route(
            "/api/admin/media/assets/{asset}/quality",
            get(media_asset_quality),
        )
        .route(
            "/api/admin/media/assets/{asset}/versions/activate",
            post(media_asset_activate_version),
        )
        .route(
            "/api/admin/media/assets/{asset}/versions/{version}/rollback",
            post(media_asset_rollback_version),
        )
        .route(
            "/api/admin/media/assets/{asset}/refresh-provider",
            post(media_asset_refresh_provider),
        )
        .route(
            "/api/admin/media/assets/{asset}/quality/review",
            post(media_asset_review_quality),
        )
        .route(
            "/api/admin/media/assets/{asset}/restore",
            post(media_asset_restore),
        )
        .route(
            "/api/admin/media/assets/{asset}/retry",
            post(media_asset_retry),
        )
        .route(
            "/api/admin/media/assets/{asset}/tracks",
            post(media_asset_add_track),
        )
        .route(
            "/api/admin/media/assets/{asset}/tracks/{track}",
            delete(media_asset_delete_track),
        )
        .route(
            "/api/admin/media/assets/{asset}/content",
            put(media_asset_attach_content),
        )
        .route(
            "/api/admin/media/processing-jobs/{job}/cancel",
            post(media_cancel_processing_job),
        )
        .route("/api/admin/media/uploads", post(media_begin_upload))
        .route(
            "/api/admin/media/uploads/{session}",
            delete(media_cancel_upload),
        )
        .route(
            "/api/admin/media/uploads/{session}/chunks/{index}",
            put(media_upload_chunk),
        )
        .route(
            "/api/admin/media/uploads/{session}/complete",
            post(media_complete_upload),
        )
        // Video catalog
        .route("/api/admin/videos", get(videos_index).post(videos_store))
        .route("/api/admin/videos/artwork", post(videos_upload_artwork))
        .route(
            "/api/admin/videos/{video}",
            get(videos_show).patch(videos_update).delete(videos_destroy),
        )
        // Content review workflow
        .route("/api/admin/content/review-queue", get(content_review_queue))
        .route("/api/admin/content/{content}/submit", post(content_submit))
        .route(
            "/api/admin/content/reviews/{submission}/approve",
            post(content_approve),
        )
        .route(
            "/api/admin/content/reviews/{submission}/reject",
            post(content_reject),
        )
        .route(
            "/api/admin/content/reviews/{submission}/publish",
            post(content_publish),
        )
        // Content licensing
        .route(
            "/api/admin/content/{contentType}/{contentId}/license-window",
            get(license_window_show).put(license_window_update),
        )
        // Content rights contracts
        .route(
            "/api/admin/content-rights/contracts",
            get(contracts_index).post(contracts_store),
        )
        .route(
            "/api/admin/content-rights/contracts/{contract}",
            put(contracts_update),
        )
        .route(
            "/api/admin/content-rights/contracts/{contract}/document",
            post(contracts_upload_document).get(contracts_download_document),
        )
        // Live TV operations
        .route(
            "/api/admin/live-tv/operations/channels",
            get(livetv_channels),
        )
        .route(
            "/api/admin/live-tv/operations/schedules",
            get(livetv_schedules).post(livetv_create_schedule),
        )
        .route(
            "/api/admin/live-tv/operations/schedules/{schedule}",
            put(livetv_update_schedule),
        )
        .route(
            "/api/admin/live-tv/operations/schedules/{schedule}/status",
            patch(livetv_transition_schedule),
        )
        .route(
            "/api/admin/live-tv/operations/channels/{channel}/status",
            patch(livetv_update_channel_status),
        )
}

// ---------------------------------------------------------------------------
// Common helpers
// ---------------------------------------------------------------------------

fn storage_root(disk: &str) -> PathBuf {
    let base = std::env::var("LARAVEL_STORAGE_ROOT")
        .ok()
        .filter(|s| !s.is_empty())
        .map(PathBuf::from)
        .unwrap_or_else(|| {
            if FsPath::new("../api/storage/app").is_dir() {
                PathBuf::from("../api/storage/app")
            } else {
                PathBuf::from("apps/api/storage/app")
            }
        });
    match disk {
        "public" => base.join("public"),
        _ => base.join("private"),
    }
}

fn fmt_dt(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).to_rfc3339())
}

fn fmt_date(d: Option<NaiveDate>) -> Option<String> {
    d.map(|v| v.format("%Y-%m-%d").to_string())
}

fn request_id_from_headers(headers: &HeaderMap) -> String {
    if let Some(raw) = headers.get("x-request-id").and_then(|v| v.to_str().ok()) {
        let valid = !raw.is_empty()
            && raw.len() <= 64
            && raw
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_' | b':' | b'-'));
        if valid {
            return raw.to_owned();
        }
    }
    Uuid::new_v4().to_string()
}

async fn record_audit(
    executor: &mut sqlx::MySqlConnection,
    actor_id: u64,
    action: &str,
    resource_type: Option<&str>,
    resource_id: Option<&str>,
    request_id: &str,
    before: Option<Value>,
    after: Option<Value>,
    outcome: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO admin_audit_logs \
         (actor_id, action, resource_type, resource_id, request_id, before_values, after_values, outcome, created_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())",
    )
    .bind(actor_id)
    .bind(action)
    .bind(resource_type)
    .bind(resource_id)
    .bind(request_id)
    .bind(before.map(|v| v.to_string()))
    .bind(after.map(|v| v.to_string()))
    .bind(outcome)
    .execute(executor)
    .await?;
    Ok(())
}

async fn table_exists(pool: &sqlx::MySqlPool, table: &str) -> bool {
    sqlx::query_scalar::<_, i64>(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?",
    )
    .bind(table)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
        > 0
}

fn app_url() -> String {
    std::env::var("APP_URL")
        .ok()
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| "http://localhost:8000".to_owned())
}

fn sign_preview_url(asset_id: u64, file: &str, ttl_secs: i64) -> String {
    let expires = Utc::now().timestamp() + ttl_secs;
    let secret = std::env::var("APP_KEY").unwrap_or_else(|_| "ott-preview-key".to_owned());
    let path = format!("/api/admin/media/assets/{asset_id}/preview/{file}?expires={expires}");
    let mut mac = HmacSha256::new_from_slice(secret.as_bytes()).expect("hmac key");
    mac.update(path.as_bytes());
    let sig = hex::encode(mac.finalize().into_bytes());
    format!("{}{path}&signature={sig}", app_url().trim_end_matches('/'))
}

fn verify_signed_preview(asset_id: u64, file: &str, expires: i64, signature: &str) -> bool {
    if Utc::now().timestamp() > expires {
        return false;
    }
    let secret = std::env::var("APP_KEY").unwrap_or_else(|_| "ott-preview-key".to_owned());
    let path = format!("/api/admin/media/assets/{asset_id}/preview/{file}?expires={expires}");
    let Ok(mut mac) = HmacSha256::new_from_slice(secret.as_bytes()) else {
        return false;
    };
    mac.update(path.as_bytes());
    let expected = hex::encode(mac.finalize().into_bytes());
    constant_time_eq(expected.as_bytes(), signature.as_bytes())
}

fn constant_time_eq(a: &[u8], b: &[u8]) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff = 0u8;
    for (x, y) in a.iter().zip(b.iter()) {
        diff |= x ^ y;
    }
    diff == 0
}

fn bunny_env(key: &str) -> String {
    std::env::var(key).unwrap_or_default()
}

fn bunny_enabled() -> bool {
    matches!(
        bunny_env("BUNNY_STREAM_ENABLED").to_lowercase().as_str(),
        "true" | "1" | "yes"
    )
}

fn bunny_signed_cdn_url(
    host: &str,
    key: &str,
    path: &str,
    token_path: &str,
    ttl_seconds: i64,
) -> Value {
    let clamped = ttl_seconds.clamp(30, 3600);
    let expires = Utc::now().timestamp() + clamped;
    let mut mac = HmacSha256::new_from_slice(key.as_bytes()).expect("hmac");
    mac.update(format!("{token_path}{expires}").as_bytes());
    let sig_bytes = mac.finalize().into_bytes();
    use base64::{engine::general_purpose::URL_SAFE_NO_PAD, Engine};
    let sig = URL_SAFE_NO_PAD.encode(sig_bytes);
    let encoded_tp: String = token_path
        .bytes()
        .map(|b| match b {
            b'/' => "%2F".to_owned(),
            _ => (b as char).to_string(),
        })
        .collect();
    let url = format!(
        "https://{host}/bcdn_token=HS256-{sig}&expires={expires}&token_path={encoded_tp}{path}"
    );
    json!({
        "url": url,
        "manifest_url": url,
        "expires_at": DateTime::from_timestamp(expires, 0).map(|d| d.to_rfc3339()),
        "expires_in_seconds": clamped,
    })
}

async fn bunny_fetch_video(guid: &str) -> Result<(u16, Value), ApiError> {
    if !bunny_enabled() {
        return Err(ApiError::BadRequest("Bunny Stream is disabled."));
    }
    let base = std::env::var("BUNNY_STREAM_API_BASE_URL")
        .unwrap_or_else(|_| "https://video.bunnycdn.com/library".to_owned());
    let library_id = bunny_env("BUNNY_STREAM_LIBRARY_ID");
    let api_key = bunny_env("BUNNY_STREAM_API_KEY");
    if library_id.is_empty() || api_key.is_empty() {
        return Err(ApiError::BadRequest(
            "Bunny Stream credentials not configured.",
        ));
    }
    let url = format!(
        "{}/{}/videos/{}",
        base.trim_end_matches('/'),
        library_id,
        guid
    );
    let client = reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(10))
        .build()
        .map_err(|_| ApiError::BadRequest("HTTP client error"))?;
    let resp = client
        .get(&url)
        .header("AccessKey", api_key)
        .header("Accept", "application/json")
        .send()
        .await
        .map_err(|_| ApiError::BadRequest("Bunny API request failed"))?;
    let status = resp.status().as_u16();
    let body = resp.json::<Value>().await.unwrap_or(Value::Null);
    Ok((status, body))
}

async fn sync_bunny_asset(
    pool: &sqlx::MySqlPool,
    asset_id: u64,
    provider_video_id: &str,
    event_timestamp: Option<&str>,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE media_assets SET provider_sync_attempted_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(asset_id)
    .execute(pool)
    .await?;

    let (http_status, remote) = bunny_fetch_video(provider_video_id).await?;
    if http_status == 404 {
        let mut tx = pool.begin().await?;
        sqlx::query(
            "UPDATE media_assets SET provider_status = 'missing', provider_error_code = 'provider_video_missing', \
             provider_synced_at = UTC_TIMESTAMP(), status = 'failed', failure_code = 'provider_video_missing', \
             ready_at = NULL, rendition_path = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(asset_id)
        .execute(&mut *tx)
        .await?;
        sqlx::query(
            "UPDATE media_processing_jobs SET status = 'failed', failure_code = 'provider_video_missing', \
             completed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
             WHERE media_asset_id = ? AND type = 'transcode' ORDER BY id DESC LIMIT 1",
        )
        .bind(asset_id)
        .execute(&mut *tx)
        .await?;
        tx.commit().await?;
        return Ok(());
    }
    if http_status >= 400 {
        return Err(ApiError::BadRequest("Bunny status refresh failed."));
    }

    let p_status = remote.get("status").and_then(|v| v.as_i64()).unwrap_or(-1);
    let avail_raw = remote
        .get("availableResolutions")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let available: Vec<&str> = avail_raw
        .split(|c: char| c == ',' || c == ' ')
        .filter(|s| !s.is_empty())
        .collect();
    let length = remote.get("length").and_then(|v| v.as_f64()).unwrap_or(0.0);
    let failure = p_status == 5;
    let ready = p_status == 3 && !available.is_empty() && length > 0.0;
    let mapped = match p_status {
        0 => "queued",
        1 => "processing",
        2 => "encoding",
        3 => "finished",
        4 => "resolution_finished",
        5 => "failed",
        _ => "unknown",
    };

    let metadata = json!({
        "status": p_status,
        "encode_progress": remote.get("encodeProgress").and_then(|v| v.as_i64()),
        "available_resolutions": available,
        "duration": remote.get("length").and_then(|v| v.as_f64()),
        "width": remote.get("width").and_then(|v| v.as_i64()),
        "height": remote.get("height").and_then(|v| v.as_i64()),
        "storage_size": remote.get("storageSize").and_then(|v| v.as_i64()),
        "thumbnail_file_name": remote.get("thumbnailFileName").and_then(|v| v.as_str()),
        "provider_timestamp": event_timestamp,
    });
    let new_status = if failure {
        "failed"
    } else if ready {
        "ready"
    } else {
        "processing"
    };
    let rendition_path = if ready {
        Some(format!("bunny/{provider_video_id}"))
    } else {
        None
    };

    let mut tx = pool.begin().await?;
    if ready {
        sqlx::query(
            "UPDATE media_assets SET provider_status = ?, provider_metadata = ?, provider_synced_at = UTC_TIMESTAMP(), \
             provider_error_code = NULL, status = ?, quality_status = 'awaiting_manual_review', \
             ready_at = COALESCE(ready_at, UTC_TIMESTAMP()), failure_code = NULL, rendition_path = ?, \
             upload_status = 'uploaded', updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(mapped)
        .bind(metadata.to_string())
        .bind(new_status)
        .bind(rendition_path)
        .bind(asset_id)
        .execute(&mut *tx)
        .await?;
    } else {
        sqlx::query(
            "UPDATE media_assets SET provider_status = ?, provider_metadata = ?, provider_synced_at = UTC_TIMESTAMP(), \
             provider_error_code = ?, status = ?, ready_at = NULL, failure_code = ?, rendition_path = NULL, \
             upload_status = 'uploaded', updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(mapped)
        .bind(metadata.to_string())
        .bind(if failure { Some("provider_encoding_failed") } else { None })
        .bind(new_status)
        .bind(if failure { Some("provider_encoding_failed") } else { None })
        .bind(asset_id)
        .execute(&mut *tx)
        .await?;
    }
    let progress = remote
        .get("encodeProgress")
        .and_then(|v| v.as_i64())
        .unwrap_or(0)
        .clamp(0, 100);
    let job_status = if failure {
        "failed"
    } else if ready {
        "completed"
    } else {
        "processing"
    };
    sqlx::query(
        "UPDATE media_processing_jobs SET status = ?, progress = ?, updated_at = UTC_TIMESTAMP() \
         WHERE media_asset_id = ? AND type = 'transcode' ORDER BY id DESC LIMIT 1",
    )
    .bind(job_status)
    .bind(progress)
    .bind(asset_id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// 1. Bunny Stream Webhook & Image BlurHash
// ---------------------------------------------------------------------------

async fn bunny_stream_webhook(
    State(state): State<AppState>,
    headers: HeaderMap,
    body: Bytes,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let secret = std::env::var("BUNNY_STREAM_WEBHOOK_SECRET")
        .ok()
        .filter(|s| !s.is_empty())
        .or_else(|| {
            std::env::var("BUNNY_STREAM_READ_ONLY_API_KEY")
                .ok()
                .filter(|s| !s.is_empty())
        })
        .unwrap_or_default();
    if secret.is_empty() {
        return Ok((
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({ "message": "Bunny webhook verification is not configured." })),
        ));
    }

    let ver = headers
        .get("x-bunnystream-signature-version")
        .and_then(|v| v.to_str().ok());
    let alg = headers
        .get("x-bunnystream-signature-algorithm")
        .and_then(|v| v.to_str().ok());
    if ver != Some("v1") || alg != Some("hmac-sha256") {
        return Err(ApiError::Unauthorized);
    }

    let sig = headers
        .get("x-bunnystream-signature")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("")
        .to_lowercase();
    if sig.len() != 64 || !sig.bytes().all(|b| b.is_ascii_hexdigit()) {
        return Err(ApiError::Unauthorized);
    }
    let mut mac =
        HmacSha256::new_from_slice(secret.as_bytes()).map_err(|_| ApiError::Unauthorized)?;
    mac.update(&body);
    let expected = hex::encode(mac.finalize().into_bytes());
    if !constant_time_eq(expected.as_bytes(), sig.as_bytes()) {
        return Err(ApiError::Unauthorized);
    }

    let event: Value = serde_json::from_slice(&body)
        .map_err(|_| ApiError::BadRequest("Invalid webhook JSON payload."))?;
    let is_live = event.get("IsLiveStreamWebhook").and_then(|v| v.as_bool());
    let lib_id = event
        .get("VideoLibraryId")
        .map(|v| match v {
            Value::String(s) => s.clone(),
            Value::Number(n) => n.to_string(),
            _ => String::new(),
        })
        .unwrap_or_default();
    let video_guid = event
        .get("VideoGuid")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_owned();
    let event_id = event
        .get("EventId")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_owned();
    let status_num = event.get("Status").and_then(|v| v.as_i64());

    if is_live != Some(false)
        || lib_id != bunny_env("BUNNY_STREAM_LIBRARY_ID")
        || video_guid.is_empty()
        || event_id.is_empty()
        || status_num.is_none()
    {
        return Err(ApiError::BadRequest(
            "Invalid Bunny Stream webhook payload.",
        ));
    }

    let provider_ts = event.get("Timestamp").and_then(|v| v.as_str());
    let ins = sqlx::query(
        "INSERT INTO media_provider_webhook_events \
         (provider, event_id, provider_video_id, provider_timestamp, outcome, created_at, updated_at) \
         VALUES ('bunny', ?, ?, ?, 'received', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&event_id)
    .bind(&video_guid)
    .bind(provider_ts)
    .execute(&state.pool)
    .await;

    if let Err(sqlx::Error::Database(db_err)) = ins {
        if db_err.code().as_deref() == Some("23000") {
            return Ok((
                StatusCode::OK,
                Json(json!({ "received": true, "duplicate": true })),
            ));
        }
        return Err(ApiError::Database(sqlx::Error::Database(db_err)));
    } else if let Err(e) = ins {
        return Err(ApiError::Database(e));
    }

    let asset_id: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM media_assets WHERE processing_provider = 'bunny' \
         AND provider_library_id = ? AND provider_video_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(&lib_id)
    .bind(&video_guid)
    .fetch_optional(&state.pool)
    .await?;

    let Some(aid) = asset_id else {
        sqlx::query(
            "UPDATE media_provider_webhook_events SET outcome = 'unmatched', updated_at = UTC_TIMESTAMP() \
             WHERE provider = 'bunny' AND event_id = ?",
        )
        .bind(&event_id)
        .execute(&state.pool)
        .await?;
        return Ok((
            StatusCode::OK,
            Json(json!({ "received": true, "matched": false })),
        ));
    };

    if sync_bunny_asset(&state.pool, aid, &video_guid, provider_ts)
        .await
        .is_err()
    {
        sqlx::query(
            "UPDATE media_provider_webhook_events SET outcome = 'retry', updated_at = UTC_TIMESTAMP() \
             WHERE provider = 'bunny' AND event_id = ?",
        )
        .bind(&event_id)
        .execute(&state.pool)
        .await?;
        return Ok((
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({ "received": true, "synchronization": "pending" })),
        ));
    }

    sqlx::query(
        "UPDATE media_provider_webhook_events SET outcome = 'synchronized', updated_at = UTC_TIMESTAMP() \
         WHERE provider = 'bunny' AND event_id = ?",
    )
    .bind(&event_id)
    .execute(&state.pool)
    .await?;

    Ok((StatusCode::OK, Json(json!({ "received": true }))))
}

#[derive(Deserialize)]
struct BlurHashQuery {
    url: Option<String>,
}

async fn image_blurhash(Query(query): Query<BlurHashQuery>) -> Result<Response, ApiError> {
    let raw_url = query.url.as_deref().unwrap_or("");
    let path_part = raw_url
        .split('?')
        .next()
        .unwrap_or("")
        .strip_prefix("http://")
        .or_else(|| {
            raw_url
                .split('?')
                .next()
                .unwrap_or("")
                .strip_prefix("https://")
        })
        .and_then(|rest| rest.find('/').map(|idx| &rest[idx..]))
        .unwrap_or_else(|| raw_url.split('?').next().unwrap_or(""));

    let Some(rel) = path_part.strip_prefix("/storage/") else {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "message": "Only public storage images are supported." })),
        )
            .into_response());
    };
    if rel.is_empty() || rel.contains('\0') || rel.split('/').any(|seg| seg == "." || seg == "..") {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "message": "Invalid image path." })),
        )
            .into_response());
    }
    let full_path = storage_root("public").join(rel);
    let Ok(meta) = tokio::fs::metadata(&full_path).await else {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "message": "Image not found." })),
        )
            .into_response());
    };
    if !meta.is_file() || meta.len() > 30 * 1024 * 1024 {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "message": "Image not found." })),
        )
            .into_response());
    }

    // Image decoding + BlurHash encoding requires image/blurhash crates not present in Cargo.toml.
    Ok((
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "message": "Could not create image placeholder." })),
    )
        .into_response())
}

// ---------------------------------------------------------------------------
// 2. Media Administration
// ---------------------------------------------------------------------------

async fn media_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    let assets_avail = table_exists(&state.pool, "media_assets").await;
    let jobs_avail = table_exists(&state.pool, "media_processing_jobs").await;

    let mut asset_counts = HashMap::new();
    let mut total_assets = None;
    let mut awaiting_qr = None;
    let mut archived_assets = None;
    let mut total_bytes = None;
    let mut storage_by_cat = Value::Null;
    let mut recent_uploads = Value::Null;

    if assets_avail {
        let rows: Vec<(String, i64)> = sqlx::query_as(
            "SELECT status, COUNT(*) FROM media_assets WHERE deleted_at IS NULL GROUP BY status",
        )
        .fetch_all(&state.pool)
        .await?;
        for (st, c) in rows {
            asset_counts.insert(st, c);
        }
        total_assets = Some(
            sqlx::query_scalar::<_, i64>(
                "SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NULL",
            )
            .fetch_one(&state.pool)
            .await?,
        );
        awaiting_qr = Some(
            sqlx::query_scalar::<_, i64>(
                "SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NULL AND quality_status IN ('pending_inspection', 'awaiting_manual_review')",
            )
            .fetch_one(&state.pool)
            .await
            .unwrap_or(0),
        );
        archived_assets = Some(
            sqlx::query_scalar::<_, i64>(
                "SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NOT NULL",
            )
            .fetch_one(&state.pool)
            .await?,
        );
        total_bytes = Some(
            sqlx::query_scalar::<_, i64>(
                "SELECT COALESCE(CAST(SUM(size_bytes) AS SIGNED), 0) FROM media_assets WHERE deleted_at IS NULL",
            )
            .fetch_one(&state.pool)
            .await?,
        );
        let cat_rows: Vec<(Option<String>, i64)> = sqlx::query_as(
            "SELECT category, COALESCE(CAST(SUM(size_bytes) AS SIGNED), 0) FROM media_assets WHERE deleted_at IS NULL GROUP BY category",
        )
        .fetch_all(&state.pool)
        .await?;
        let mut cat_map = serde_json::Map::new();
        for (cat, bytes) in cat_rows {
            if let Some(c) = cat {
                cat_map.insert(c, json!(bytes));
            }
        }
        storage_by_cat = Value::Object(cat_map);

        #[derive(FromRow)]
        struct RecentUpload {
            id: u64,
            original_name: String,
            display_name: Option<String>,
            status: String,
            size_bytes: i64,
            created_at: Option<NaiveDateTime>,
        }
        let recents: Vec<RecentUpload> = sqlx::query_as(
            "SELECT id, original_name, display_name, status, size_bytes, created_at \
             FROM media_assets WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 8",
        )
        .fetch_all(&state.pool)
        .await?;
        recent_uploads = json!(recents
            .into_iter()
            .map(|r| json!({
                "id": r.id,
                "original_name": r.original_name,
                "display_name": r.display_name,
                "status": r.status,
                "size_bytes": r.size_bytes,
                "created_at": fmt_dt(r.created_at),
            }))
            .collect::<Vec<_>>());
    }

    let mut job_counts = HashMap::new();
    let mut recent_failures = Value::Null;
    if jobs_avail {
        let jrows: Vec<(String, i64)> =
            sqlx::query_as("SELECT status, COUNT(*) FROM media_processing_jobs GROUP BY status")
                .fetch_all(&state.pool)
                .await?;
        for (st, c) in jrows {
            job_counts.insert(st, c);
        }
        #[derive(FromRow)]
        struct RecentFailure {
            id: u64,
            media_asset_id: u64,
            failure_code: Option<String>,
            updated_at: Option<NaiveDateTime>,
            original_name: String,
            display_name: Option<String>,
        }
        let fails: Vec<RecentFailure> = sqlx::query_as(
            "SELECT jobs.id, jobs.media_asset_id, jobs.failure_code, jobs.updated_at, assets.original_name, assets.display_name \
             FROM media_processing_jobs jobs \
             JOIN media_assets assets ON assets.id = jobs.media_asset_id \
             WHERE jobs.status = 'failed' AND assets.deleted_at IS NULL \
             ORDER BY jobs.updated_at DESC LIMIT 8",
        )
        .fetch_all(&state.pool)
        .await?;
        recent_failures = json!(fails
            .into_iter()
            .map(|f| json!({
                "id": f.id,
                "media_asset_id": f.media_asset_id,
                "failure_code": f.failure_code,
                "updated_at": fmt_dt(f.updated_at),
                "original_name": f.original_name,
                "display_name": f.display_name,
            }))
            .collect::<Vec<_>>());
    }

    let pub_videos: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM videos WHERE status = 1 AND deleted_at IS NULL")
            .fetch_one(&state.pool)
            .await
            .unwrap_or(0);
    let pub_ent: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM entertainments WHERE status = 1 AND deleted_at IS NULL",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);
    let pending_reviews: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM admin_content_review_submissions WHERE status = 'in_review'",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    Ok(Json(json!({
        "data": {
            "published_videos": pub_videos,
            "published_catalog_items": pub_ent,
            "pending_reviews": pending_reviews,
            "total_assets": total_assets,
            "uploaded_assets": if assets_avail { Some(*asset_counts.get("uploaded").unwrap_or(&0)) } else { None },
            "queued_assets": if assets_avail { Some(*asset_counts.get("queued").unwrap_or(&0)) } else { None },
            "processing_assets": if assets_avail { Some(*asset_counts.get("processing").unwrap_or(&0)) } else { None },
            "ready_assets": if assets_avail { Some(*asset_counts.get("ready").unwrap_or(&0)) } else { None },
            "failed_assets": if assets_avail { Some(*asset_counts.get("failed").unwrap_or(&0)) } else { None },
            "awaiting_quality_review": awaiting_qr,
            "archived_assets": archived_assets,
            "active_processing_jobs": if jobs_avail { Some(*job_counts.get("processing").unwrap_or(&0)) } else { None },
            "queued_processing_jobs": if jobs_avail { Some(*job_counts.get("queued").unwrap_or(&0)) } else { None },
            "failed_processing_jobs": if jobs_avail { Some(*job_counts.get("failed").unwrap_or(&0)) } else { None },
            "source_storage_bytes_estimated": total_bytes,
            "storage_by_category_bytes_estimated": storage_by_cat,
            "recent_uploads": recent_uploads,
            "recent_processing_failures": recent_failures,
            "storage_usage_kind": "application metadata estimate; not provider-reported object storage usage",
        }
    })))
}

async fn media_storage(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.storage.view")).await?;
    let total_bytes: i64 = sqlx::query_scalar(
        "SELECT COALESCE(CAST(SUM(size_bytes) AS SIGNED), 0) FROM media_assets WHERE deleted_at IS NULL",
    )
    .fetch_one(&state.pool)
    .await?;

    #[derive(FromRow)]
    struct GroupRow {
        category: Option<String>,
        disk: String,
        bytes: i64,
        asset_count: i64,
    }
    let groups: Vec<GroupRow> = sqlx::query_as(
        "SELECT category, disk, COALESCE(CAST(SUM(size_bytes) AS SIGNED), 0) AS bytes, COUNT(*) AS asset_count \
         FROM media_assets WHERE deleted_at IS NULL GROUP BY category, disk",
    )
    .fetch_all(&state.pool)
    .await?;

    let mut by_cat: HashMap<String, (i64, i64)> = HashMap::new();
    let mut by_prov: HashMap<String, (i64, i64)> = HashMap::new();
    for g in groups {
        let cat = g.category.unwrap_or_else(|| "other".to_owned());
        let ce = by_cat.entry(cat).or_insert((0, 0));
        ce.0 += g.bytes;
        ce.1 += g.asset_count;
        let pe = by_prov.entry(g.disk).or_insert((0, 0));
        pe.0 += g.bytes;
        pe.1 += g.asset_count;
    }

    #[derive(FromRow)]
    struct LargestRow {
        id: u64,
        display_name: Option<String>,
        original_name: String,
        category: Option<String>,
        disk: String,
        size_bytes: i64,
        status: String,
    }
    let largest: Vec<LargestRow> = sqlx::query_as(
        "SELECT id, display_name, original_name, category, disk, size_bytes, status \
         FROM media_assets WHERE deleted_at IS NULL ORDER BY size_bytes DESC LIMIT 10",
    )
    .fetch_all(&state.pool)
    .await?;

    let unattached: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_assets a WHERE a.deleted_at IS NULL \
         AND NOT EXISTS (SELECT 1 FROM entertainments e WHERE e.media_asset_id = a.id AND e.deleted_at IS NULL) \
         AND NOT EXISTS (SELECT 1 FROM episodes ep WHERE ep.media_asset_id = a.id AND ep.deleted_at IS NULL) \
         AND NOT EXISTS (SELECT 1 FROM videos v WHERE v.media_asset_id = a.id AND v.deleted_at IS NULL)",
    )
    .fetch_one(&state.pool)
    .await?;

    let incomplete: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_upload_sessions WHERE status = 'uploading' AND expires_at > UTC_TIMESTAMP()",
    )
    .fetch_one(&state.pool)
    .await?;

    Ok(Json(json!({
        "data": {
            "source_bytes_estimated": total_bytes,
            "by_category": by_cat.into_iter().map(|(k, (b, c))| (k, json!({ "bytes_estimated": b, "assets": c }))).collect::<serde_json::Map<String, Value>>(),
            "by_provider": by_prov.into_iter().map(|(k, (b, c))| (k, json!({ "bytes_estimated": b, "assets": c }))).collect::<serde_json::Map<String, Value>>(),
            "largest_assets": largest.into_iter().map(|l| json!({
                "id": l.id, "display_name": l.display_name, "original_name": l.original_name,
                "category": l.category, "disk": l.disk, "size_bytes": l.size_bytes, "status": l.status,
            })).collect::<Vec<_>>(),
            "unattached_assets": unattached,
            "incomplete_uploads": incomplete,
            "storage_source": "application metadata estimate; provider-reported usage is unavailable",
        }
    })))
}

#[derive(FromRow)]
struct MediaAssetRow {
    id: u64,
    replaces_asset_id: Option<u64>,
    version: i64,
    is_active_version: i8,
    category: Option<String>,
    display_name: Option<String>,
    description: Option<String>,
    original_name: String,
    disk: String,
    source_path: String,
    rendition_path: Option<String>,
    mime_type: Option<String>,
    extension: Option<String>,
    size_bytes: i64,
    sha256: Option<String>,
    status: String,
    upload_status: Option<String>,
    processing_provider: Option<String>,
    delivery_provider: Option<String>,
    provider_video_id: Option<String>,
    provider_library_id: Option<String>,
    provider_status: Option<String>,
    provider_error_code: Option<String>,
    provider_metadata: Option<String>,
    provider_synced_at: Option<NaiveDateTime>,
    metadata: Option<String>,
    tracks: Option<String>,
    quality_status: Option<String>,
    quality_notes: Option<String>,
    quality_reviewed_at: Option<NaiveDateTime>,
    failure_code: Option<String>,
    ready_at: Option<NaiveDateTime>,
    uploaded_by: Option<u64>,
    archived_at: Option<NaiveDateTime>,
    archive_reason: Option<String>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

impl MediaAssetRow {
    fn to_payload(&self, include_preview: bool) -> Value {
        let metadata: Value = self
            .metadata
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!({}));
        let provider_metadata: Value = self
            .provider_metadata
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or(Value::Null);
        let tracks_json: Value = self
            .tracks
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or(Value::Null);

        let proc_provider = self
            .processing_provider
            .as_deref()
            .filter(|s| !s.is_empty())
            .unwrap_or("local");

        let thumb_url = if include_preview && proc_provider == "bunny" && self.status == "ready" {
            self.provider_video_id.as_deref().and_then(|guid| {
                let host = bunny_env("BUNNY_STREAM_CDN_HOSTNAME");
                let key = bunny_env("BUNNY_STREAM_TOKEN_AUTH_KEY");
                if host.is_empty() || key.is_empty() {
                    None
                } else {
                    let ttl = bunny_env("BUNNY_STREAM_PREVIEW_TOKEN_TTL")
                        .parse::<i64>()
                        .unwrap_or(300);
                    let host_clean = host
                        .trim_start_matches("https://")
                        .trim_start_matches("http://");
                    bunny_signed_cdn_url(
                        host_clean,
                        &key,
                        &format!("/{guid}/thumbnail.jpg"),
                        &format!("/{guid}/"),
                        ttl,
                    )["url"]
                        .as_str()
                        .map(str::to_owned)
                }
            })
        } else if include_preview
            && self.disk == "private"
            && self.rendition_path.as_ref().is_some_and(|s| !s.is_empty())
        {
            Some(sign_preview_url(self.id, "poster.jpg", 120))
        } else {
            None
        };

        let streams = metadata.get("Streams").and_then(|v| v.as_array());
        let video_stream = streams.and_then(|arr| {
            arr.iter()
                .find(|s| s.get("codec_type").and_then(|c| c.as_str()) == Some("video"))
        });
        let audio_stream = streams.and_then(|arr| {
            arr.iter()
                .find(|s| s.get("codec_type").and_then(|c| c.as_str()) == Some("audio"))
        });

        let width = video_stream
            .and_then(|s| s.get("width").and_then(|v| v.as_i64()))
            .or_else(|| provider_metadata.get("width").and_then(|v| v.as_i64()))
            .unwrap_or(0);
        let height = video_stream
            .and_then(|s| s.get("height").and_then(|v| v.as_i64()))
            .or_else(|| provider_metadata.get("height").and_then(|v| v.as_i64()))
            .unwrap_or(0);
        let resolution = if width > 0 && height > 0 {
            Some(format!("{width}x{height}"))
        } else {
            None
        };
        let duration_seconds = metadata
            .pointer("/Format/duration")
            .and_then(|v| {
                v.as_f64()
                    .or_else(|| v.as_str().and_then(|s| s.parse().ok()))
            })
            .or_else(|| provider_metadata.get("duration").and_then(|v| v.as_f64()));

        json!({
            "id": self.id,
            "display_name": self.display_name,
            "category": self.category,
            "processing_provider": proc_provider,
            "delivery_provider": self.delivery_provider.as_deref().filter(|s| !s.is_empty()).unwrap_or("local"),
            "provider_video_id": self.provider_video_id,
            "provider_library_id": self.provider_library_id,
            "provider_status": self.provider_status,
            "provider_error_code": self.provider_error_code,
            "provider_metadata": provider_metadata,
            "provider_synced_at": fmt_dt(self.provider_synced_at),
            "upload_status": self.upload_status,
            "description": self.description,
            "original_name": self.original_name,
            "mime_type": self.mime_type,
            "extension": self.extension,
            "size_bytes": self.size_bytes,
            "status": self.status,
            "thumbnail_url": thumb_url,
            "version": self.version,
            "metadata": metadata,
            "tracks": tracks_json,
            "duration_seconds": duration_seconds,
            "resolution": resolution,
            "aspect_ratio": Value::Null,
            "frame_rate": video_stream.and_then(|s| s.get("avg_frame_rate").or_else(|| s.get("r_frame_rate"))).cloned().unwrap_or(Value::Null),
            "codec": video_stream.and_then(|s| s.get("codec_name")).cloned().unwrap_or(Value::Null),
            "audio_codec": audio_stream.and_then(|s| s.get("codec_name")).cloned().unwrap_or(Value::Null),
            "bitrate": metadata.pointer("/Format/bit_rate").cloned().unwrap_or(Value::Null),
            "storage_provider": self.disk,
            "quality_status": self.quality_status,
            "quality_notes": self.quality_notes,
            "quality_reviewed_at": fmt_dt(self.quality_reviewed_at),
            "updated_at": fmt_dt(self.updated_at),
            "archived_at": fmt_dt(self.archived_at),
            "archive_reason": self.archive_reason,
            "is_active_version": self.is_active_version != 0,
            "previous_asset_id": self.replaces_asset_id,
            "failure_code": self.failure_code,
            "ready_at": fmt_dt(self.ready_at),
            "created_at": fmt_dt(self.created_at),
        })
    }
}

const ASSET_SELECT_COLS: &str = "id, replaces_asset_id, version, is_active_version, category, display_name, description, \
    original_name, disk, source_path, rendition_path, mime_type, extension, size_bytes, sha256, status, upload_status, \
    processing_provider, delivery_provider, provider_video_id, provider_library_id, provider_status, provider_error_code, \
    provider_metadata, provider_synced_at, metadata, tracks, quality_status, quality_notes, quality_reviewed_at, \
    failure_code, ready_at, uploaded_by, archived_at, archive_reason, created_at, updated_at";

#[derive(Deserialize)]
struct MediaAssetsQuery {
    status: Option<String>,
    category: Option<String>,
    quality_status: Option<String>,
    search: Option<String>,
    provider: Option<String>,
    sort: Option<String>,
    sort_dir: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

async fn media_assets_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<MediaAssetsQuery>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.view")).await?;
    let can_preview = has_permission(&state.pool, admin.id, "media.preview").await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NULL");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE deleted_at IS NULL"
    ));

    if let Some(ref st) = query.status {
        count_qb.push(" AND status = ").push_bind(st);
        data_qb.push(" AND status = ").push_bind(st);
    }
    if let Some(ref p) = query.provider {
        count_qb.push(" AND processing_provider = ").push_bind(p);
        data_qb.push(" AND processing_provider = ").push_bind(p);
    }
    if let Some(ref c) = query.category {
        count_qb.push(" AND category = ").push_bind(c);
        data_qb.push(" AND category = ").push_bind(c);
    }
    if let Some(ref q) = query.quality_status {
        count_qb.push(" AND quality_status = ").push_bind(q);
        data_qb.push(" AND quality_status = ").push_bind(q);
    }
    if let Some(ref s) = query.search {
        if !s.trim().is_empty() {
            let like = format!("%{}%", s.trim());
            count_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like.clone())
                .push(")");
            data_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like)
                .push(")");
        }
    }

    let sort_col = match query.sort.as_deref() {
        Some("original_name") => "original_name",
        Some("size_bytes") => "size_bytes",
        Some("status") => "status",
        _ => "created_at",
    };
    let sort_dir = match query.sort_dir.as_deref() {
        Some("asc") => "ASC",
        _ => "DESC",
    };
    data_qb
        .push(format!(" ORDER BY {sort_col} {sort_dir} LIMIT "))
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<MediaAssetRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(Json(json!({
        "data": rows.into_iter().map(|r| r.to_payload(can_preview)).collect::<Vec<_>>(),
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    })))
}

#[derive(Deserialize)]
struct ArchivedQuery {
    search: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

async fn media_archived(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ArchivedQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NOT NULL");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE deleted_at IS NOT NULL"
    ));

    if let Some(ref s) = query.search {
        if !s.trim().is_empty() {
            let like = format!("%{}%", s.trim());
            count_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like.clone())
                .push(")");
            data_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like)
                .push(")");
        }
    }
    data_qb
        .push(" ORDER BY archived_at DESC, deleted_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<MediaAssetRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(Json(json!({
        "data": rows.into_iter().map(|r| r.to_payload(false)).collect::<Vec<_>>(),
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    })))
}

#[derive(Deserialize)]
struct ContentOptionsQuery {
    search: Option<String>,
}

async fn media_content_options(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ContentOptionsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    let term = query.search.as_deref().unwrap_or("").trim();
    if term.len() < 2 || term.len() > 120 {
        return Err(ApiError::BadRequest("search must be 2..=120 chars."));
    }
    let like = format!("%{term}%");
    let mut results = Vec::new();

    for (content_type, sql) in [
        ("entertainment", "SELECT CAST(id AS CHAR), name, status FROM entertainments WHERE deleted_at IS NULL AND (name LIKE ? OR name_bn LIKE ?) ORDER BY name ASC LIMIT 20"),
        ("episode", "SELECT CAST(id AS CHAR), name, status FROM episodes WHERE deleted_at IS NULL AND name LIKE ? ORDER BY name ASC LIMIT 20"),
        ("video", "SELECT CAST(id AS CHAR), name, status FROM videos WHERE deleted_at IS NULL AND (name LIKE ? OR name_bn LIKE ?) ORDER BY name ASC LIMIT 20"),
    ] {
        let rows: Vec<(String, String, i8)> = if content_type == "episode" {
            sqlx::query_as(sql).bind(&like).fetch_all(&state.pool).await?
        } else {
            sqlx::query_as(sql).bind(&like).bind(&like).fetch_all(&state.pool).await?
        };
        for (id, title, status) in rows {
            results.push(json!({
                "id": id,
                "title": title,
                "type": content_type,
                "status": if status != 0 { "published" } else { "draft" },
            }));
        }
    }

    Ok(Json(json!({ "data": results })))
}

async fn media_provider_status(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    let enabled = bunny_enabled();
    let lib = bunny_env("BUNNY_STREAM_LIBRARY_ID");
    let api_key = bunny_env("BUNNY_STREAM_API_KEY");
    let cdn = bunny_env("BUNNY_STREAM_CDN_HOSTNAME");
    let token_key = bunny_env("BUNNY_STREAM_TOKEN_AUTH_KEY");
    let wh_secret = bunny_env("BUNNY_STREAM_WEBHOOK_SECRET");
    let ro_key = bunny_env("BUNNY_STREAM_READ_ONLY_API_KEY");
    let res_raw = bunny_env("BUNNY_STREAM_RESOLUTIONS");
    let resolutions: Vec<&str> = res_raw
        .split(',')
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .collect();

    let last_sync: Option<NaiveDateTime> = sqlx::query_scalar(
        "SELECT MAX(provider_synced_at) FROM media_assets WHERE processing_provider = 'bunny' AND deleted_at IS NULL",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(None);

    let last_wh: Option<NaiveDateTime> =
        if table_exists(&state.pool, "media_provider_webhook_events").await {
            sqlx::query_scalar(
            "SELECT MAX(created_at) FROM media_provider_webhook_events WHERE provider = 'bunny'",
        )
        .fetch_one(&state.pool)
        .await
        .unwrap_or(None)
        } else {
            None
        };

    Ok(Json(json!({
        "data": {
            "default_provider": std::env::var("MEDIA_PROVIDER").unwrap_or_else(|_| "local".to_owned()),
            "bunny_enabled": enabled,
            "configured": enabled && !lib.is_empty() && !api_key.is_empty() && !cdn.is_empty() && !token_key.is_empty() && (!wh_secret.is_empty() || !ro_key.is_empty()),
            "library_id": if lib.is_empty() { None } else { Some(lib) },
            "cdn_hostname": if cdn.is_empty() { None } else { Some(cdn) },
            "api_credential_configured": !api_key.is_empty(),
            "webhook_signing_configured": !wh_secret.is_empty() || !ro_key.is_empty(),
            "cdn_token_auth_configured": !token_key.is_empty(),
            "resolutions": resolutions,
            "upload_limit_bytes": MAX_UPLOAD_BYTES,
            "upload_expiry_seconds": bunny_env("BUNNY_STREAM_UPLOAD_EXPIRY_SECONDS").parse::<i64>().unwrap_or(86400),
            "playback_token_ttl": bunny_env("BUNNY_STREAM_PLAYBACK_TOKEN_TTL").parse::<i64>().unwrap_or(300),
            "preview_token_ttl": bunny_env("BUNNY_STREAM_PREVIEW_TOKEN_TTL").parse::<i64>().unwrap_or(300),
            "keep_original": bunny_env("BUNNY_STREAM_KEEP_ORIGINAL") == "true",
            "drm_enabled": bunny_env("BUNNY_STREAM_DRM_ENABLED") == "true",
            "network_tier": "managed in Bunny dashboard; not reported by the current integration",
            "connection_status": "not_checked",
            "last_provider_status_check_at": fmt_dt(last_sync),
            "last_webhook_at": fmt_dt(last_wh),
            "status_source": "environment configuration; provider connectivity not checked",
        }
    })))
}

#[derive(Deserialize)]
struct ProcessingJobsQuery {
    status: Option<String>,
    #[serde(rename = "type")]
    job_type: Option<String>,
    asset_id: Option<u64>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct ProcessingJobJoinRow {
    id: u64,
    media_asset_id: u64,
    asset_name: Option<String>,
    original_name: Option<String>,
    processing_provider: Option<String>,
    provider_status: Option<String>,
    provider_metadata: Option<String>,
    job_type: String,
    status: String,
    stage: Option<String>,
    progress: i32,
    priority: i32,
    worker_name: Option<String>,
    attempts: i32,
    max_attempts: i32,
    failure_code: Option<String>,
    failure_message: Option<String>,
    created_at: Option<NaiveDateTime>,
    started_at: Option<NaiveDateTime>,
    completed_at: Option<NaiveDateTime>,
}

async fn media_processing_jobs(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProcessingJobsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM media_processing_jobs j WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT j.id, j.media_asset_id, a.display_name AS asset_name, a.original_name, \
                a.processing_provider, a.provider_status, a.provider_metadata, \
                j.type AS job_type, j.status, j.stage, j.progress, j.priority, j.worker_name, \
                j.attempts, j.max_attempts, j.failure_code, j.failure_message, \
                j.created_at, j.started_at, j.completed_at \
         FROM media_processing_jobs j \
         LEFT JOIN media_assets a ON a.id = j.media_asset_id \
         WHERE 1=1",
    );

    if let Some(ref st) = query.status {
        count_qb.push(" AND j.status = ").push_bind(st);
        data_qb.push(" AND j.status = ").push_bind(st);
    }
    if let Some(ref t) = query.job_type {
        count_qb.push(" AND j.type = ").push_bind(t);
        data_qb.push(" AND j.type = ").push_bind(t);
    }
    if let Some(aid) = query.asset_id {
        count_qb.push(" AND j.media_asset_id = ").push_bind(aid);
        data_qb.push(" AND j.media_asset_id = ").push_bind(aid);
    }
    data_qb
        .push(" ORDER BY j.created_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<ProcessingJobJoinRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|j| {
            let pmeta: Value = j
                .provider_metadata
                .as_deref()
                .and_then(|s| serde_json::from_str(s).ok())
                .unwrap_or(Value::Null);
            json!({
                "id": j.id,
                "asset_id": j.media_asset_id,
                "asset_name": j.asset_name.or(j.original_name),
                "provider": j.processing_provider.unwrap_or_else(|| "local".to_owned()),
                "provider_status": j.provider_status,
                "provider_metadata": pmeta,
                "type": j.job_type,
                "status": j.status,
                "stage": j.stage,
                "progress": j.progress,
                "priority": j.priority,
                "worker_name": j.worker_name,
                "attempts": j.attempts,
                "max_attempts": j.max_attempts,
                "failure_code": j.failure_code,
                "failure_message": j.failure_message,
                "created_at": fmt_dt(j.created_at),
                "started_at": fmt_dt(j.started_at),
                "completed_at": fmt_dt(j.completed_at),
            })
        })
        .collect();

    Ok(Json(json!({
        "data": items,
        "meta": { "current_page": page, "last_page": last_page, "per_page": per_page, "total": total }
    })))
}

async fn media_drm_config(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.drm.configure")).await?;
    let provider = std::env::var("MEDIA_DRM_PROVIDER").unwrap_or_else(|_| "none".to_owned());
    let license_url = std::env::var("MEDIA_DRM_LICENSE_URL").unwrap_or_default();
    let secret = std::env::var("MEDIA_DRM_SECRET").unwrap_or_default();
    Ok(Json(json!({
        "data": {
            "provider": provider,
            "license_server_configured": !license_url.trim().is_empty(),
            "key_material_configured": !secret.trim().is_empty(),
        }
    })))
}

async fn load_asset(pool: &sqlx::MySqlPool, asset_id: u64) -> Result<MediaAssetRow, ApiError> {
    sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? AND deleted_at IS NULL LIMIT 1"
    ))
    .bind(asset_id)
    .fetch_optional(pool)
    .await?
    .ok_or(ApiError::NotFound)
}

async fn media_asset_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    let can_view = has_permission(&state.pool, admin.id, "media.view").await?;
    let can_preview = has_permission(&state.pool, admin.id, "media.preview").await?;
    if !can_view && !can_preview {
        return Err(ApiError::Forbidden);
    }
    let row = load_asset(&state.pool, asset).await?;
    let mut payload = row.to_payload(can_preview);
    if !can_view {
        if let Some(obj) = payload.as_object() {
            let allowed = [
                "id",
                "display_name",
                "original_name",
                "category",
                "mime_type",
                "extension",
                "size_bytes",
                "status",
                "thumbnail_url",
                "version",
                "duration_seconds",
                "resolution",
                "aspect_ratio",
                "frame_rate",
                "codec",
                "audio_codec",
                "bitrate",
                "quality_status",
                "is_active_version",
                "created_at",
            ];
            let filtered: serde_json::Map<String, Value> = obj
                .iter()
                .filter(|(k, _)| allowed.contains(&k.as_str()))
                .map(|(k, v)| (k.clone(), v.clone()))
                .collect();
            payload = Value::Object(filtered);
        }
    }
    Ok(Json(json!({ "data": payload })))
}

#[derive(Deserialize)]
struct UpdateAssetInput {
    display_name: Option<String>,
    description: Option<Option<String>>,
    category: Option<String>,
}

async fn media_asset_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    Json(input): Json<UpdateAssetInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.update")).await?;
    if input.display_name.is_none() && input.description.is_none() && input.category.is_none() {
        return Err(ApiError::BadRequest(
            "Provide at least one asset field to update.",
        ));
    }
    if let Some(ref dn) = input.display_name {
        if dn.trim().is_empty() || dn.len() > 255 {
            return Err(ApiError::BadRequest("Invalid display_name."));
        }
    }
    if let Some(ref cat) = input.category {
        if !matches!(
            cat.as_str(),
            "movie"
                | "episode"
                | "trailer"
                | "teaser"
                | "standalone_video"
                | "promotional_video"
                | "video"
                | "audio"
                | "subtitle"
                | "poster"
                | "backdrop"
                | "thumbnail"
                | "artwork"
                | "other"
        ) {
            return Err(ApiError::BadRequest("Invalid category."));
        }
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let current = sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(asset)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    let new_dn = input.display_name.or(current.display_name);
    let new_desc = match input.description {
        Some(v) => v,
        None => current.description,
    };
    let new_cat = input.category.or(current.category);

    sqlx::query(
        "UPDATE media_assets SET display_name = ?, description = ?, category = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(&new_dn)
    .bind(&new_desc)
    .bind(&new_cat)
    .bind(asset)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "media.asset.updated",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        &req_id,
        None,
        Some(json!({ "display_name": new_dn, "category": new_cat })),
        "success",
    )
    .await?;
    tx.commit().await?;

    let updated = load_asset(&state.pool, asset).await?;
    Ok(Json(json!({ "data": updated.to_payload(false) })))
}

#[derive(Deserialize)]
struct DestroyAssetInput {
    reason: Option<String>,
}

async fn media_asset_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    body: Option<Json<DestroyAssetInput>>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.delete")).await?;
    let reason = body.and_then(|b| b.0.reason);
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let current = sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(asset)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if !matches!(current.status.as_str(), "ready" | "failed" | "uploaded") {
        return Err(ApiError::Conflict("Processing media cannot be removed."));
    }
    let pub_used: i64 = sqlx::query_scalar(
        "SELECT ( \
            (SELECT COUNT(*) FROM entertainments WHERE media_asset_id = ? AND status = 1 AND deleted_at IS NULL) + \
            (SELECT COUNT(*) FROM episodes WHERE media_asset_id = ? AND status = 1 AND deleted_at IS NULL) + \
            (SELECT COUNT(*) FROM videos WHERE media_asset_id = ? AND status = 1 AND deleted_at IS NULL) \
        )",
    )
    .bind(asset)
    .bind(asset)
    .bind(asset)
    .fetch_one(&mut *tx)
    .await?;
    if pub_used > 0 {
        return Err(ApiError::Conflict(
            "This asset is required by published content. Detach it through the content review workflow before archiving.",
        ));
    }

    sqlx::query(
        "UPDATE media_assets SET archived_at = UTC_TIMESTAMP(), archived_by = ?, archive_reason = ?, deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(admin.id)
    .bind(&reason)
    .bind(asset)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "media.asset.archived",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        &req_id,
        Some(json!({ "status": current.status })),
        Some(json!({ "archived": true, "reason": reason })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": { "archived": true } })))
}

async fn media_asset_preview(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("media.preview")).await?;
    let row = load_asset(&state.pool, asset).await?;
    let proc_provider = row.processing_provider.as_deref().unwrap_or("local");

    if proc_provider == "bunny" {
        if !matches!(row.status.as_str(), "processing" | "ready") {
            return Err(ApiError::Conflict("No provider preview is available."));
        }
        let host = bunny_env("BUNNY_STREAM_CDN_HOSTNAME");
        let key = bunny_env("BUNNY_STREAM_TOKEN_AUTH_KEY");
        let Some(guid) = row.provider_video_id.as_deref() else {
            return Ok((
                StatusCode::SERVICE_UNAVAILABLE,
                Json(json!({ "message": "A protected preview could not be authorized." })),
            ));
        };
        if host.is_empty() || key.is_empty() {
            return Ok((
                StatusCode::SERVICE_UNAVAILABLE,
                Json(json!({ "message": "A protected preview could not be authorized." })),
            ));
        }
        let ttl = bunny_env("BUNNY_STREAM_PREVIEW_TOKEN_TTL")
            .parse::<i64>()
            .unwrap_or(300);
        let host_clean = host
            .trim_start_matches("https://")
            .trim_start_matches("http://");
        let manifest = bunny_signed_cdn_url(
            host_clean,
            &key,
            &format!("/{guid}/playlist.m3u8"),
            &format!("/{guid}/"),
            ttl,
        );
        let thumb = bunny_signed_cdn_url(
            host_clean,
            &key,
            &format!("/{guid}/thumbnail.jpg"),
            &format!("/{guid}/"),
            ttl,
        );
        return Ok((
            StatusCode::OK,
            Json(json!({
                "data": {
                    "manifest_url": manifest["manifest_url"],
                    "poster_url": thumb["url"],
                },
                "expires_in_seconds": manifest["expires_in_seconds"],
            })),
        ));
    }

    if row.disk != "private"
        || !matches!(row.status.as_str(), "ready" | "processing" | "failed")
        || row.rendition_path.as_deref().unwrap_or("").is_empty()
    {
        return Err(ApiError::Conflict("No processed preview is available."));
    }
    let base = row
        .rendition_path
        .as_deref()
        .unwrap_or("")
        .trim_matches('/');
    let root = storage_root("private").join(base);
    let mut urls = serde_json::Map::new();
    if root.join("master.m3u8").is_file() {
        urls.insert(
            "manifest_url".to_owned(),
            json!(sign_preview_url(asset, "master.m3u8", 120)),
        );
    }
    if root.join("poster.jpg").is_file() {
        urls.insert(
            "poster_url".to_owned(),
            json!(sign_preview_url(asset, "poster.jpg", 120)),
        );
    }
    Ok((
        StatusCode::OK,
        Json(json!({ "data": Value::Object(urls), "expires_in_seconds": 120 })),
    ))
}

#[derive(Deserialize)]
struct SignedQuery {
    expires: Option<i64>,
    signature: Option<String>,
}

async fn media_asset_preview_file(
    State(state): State<AppState>,
    Path((asset, file)): Path<(u64, String)>,
    Query(sig_q): Query<SignedQuery>,
) -> Result<Response, ApiError> {
    let expires = sig_q.expires.unwrap_or(0);
    let sig = sig_q.signature.as_deref().unwrap_or("");
    if !verify_signed_preview(asset, &file, expires, sig) {
        return Err(ApiError::Forbidden);
    }

    if file.is_empty()
        || file.contains('\0')
        || file.contains('\\')
        || file.starts_with('/')
        || file
            .split('/')
            .any(|s| s.is_empty() || s == "." || s == "..")
    {
        return Err(ApiError::NotFound);
    }
    let ext = FsPath::new(&file)
        .extension()
        .and_then(|e| e.to_str())
        .unwrap_or("")
        .to_lowercase();
    if !matches!(
        ext.as_str(),
        "m3u8" | "ts" | "m4s" | "mp4" | "m4a" | "aac" | "vtt" | "jpg"
    ) {
        return Err(ApiError::NotFound);
    }

    let row = load_asset(&state.pool, asset).await?;
    if row.disk != "private"
        || !matches!(row.status.as_str(), "ready" | "processing" | "failed")
        || row.rendition_path.as_deref().unwrap_or("").is_empty()
    {
        return Err(ApiError::NotFound);
    }

    let base = row
        .rendition_path
        .as_deref()
        .unwrap_or("")
        .trim_matches('/');
    let root = storage_root("private").join(base);
    let full = root.join(&file);
    let Ok(canon_root) = tokio::fs::canonicalize(&root).await else {
        return Err(ApiError::NotFound);
    };
    let Ok(canon_full) = tokio::fs::canonicalize(&full).await else {
        return Err(ApiError::NotFound);
    };
    if !canon_full.starts_with(&canon_root) || !canon_full.is_file() {
        return Err(ApiError::NotFound);
    }

    if ext == "m3u8" {
        let content = tokio::fs::read_to_string(&canon_full)
            .await
            .map_err(|_| ApiError::NotFound)?;
        let parent = FsPath::new(&file)
            .parent()
            .and_then(|p| p.to_str())
            .unwrap_or("");
        let mut out_lines = Vec::new();
        for line in content.lines() {
            let trimmed = line.trim();
            if !trimmed.is_empty() && !trimmed.starts_with('#') {
                let rel = if parent.is_empty() {
                    trimmed.to_owned()
                } else {
                    format!("{parent}/{trimmed}")
                };
                out_lines.push(sign_preview_url(asset, &rel, 120));
            } else {
                out_lines.push(line.to_owned());
            }
        }
        return Ok((
            StatusCode::OK,
            [
                (header::CONTENT_TYPE, "application/vnd.apple.mpegurl"),
                (header::CACHE_CONTROL, "private, no-store"),
                (header::X_CONTENT_TYPE_OPTIONS, "nosniff"),
            ],
            out_lines.join("\n"),
        )
            .into_response());
    }

    let bytes = tokio::fs::read(&canon_full)
        .await
        .map_err(|_| ApiError::NotFound)?;
    Ok((
        StatusCode::OK,
        [
            (header::CACHE_CONTROL, "private, no-store"),
            (header::X_CONTENT_TYPE_OPTIONS, "nosniff"),
        ],
        bytes,
    )
        .into_response())
}

async fn version_chain_ids(pool: &sqlx::MySqlPool, asset_id: u64) -> Result<Vec<u64>, ApiError> {
    let mut ids = Vec::new();
    let mut seen = HashSet::new();
    let mut cursor: Option<u64> = Some(asset_id);
    while let Some(cid) = cursor {
        if !seen.insert(cid) || ids.len() >= 100 {
            break;
        }
        ids.push(cid);
        let parent: Option<Option<u64>> =
            sqlx::query_scalar("SELECT replaces_asset_id FROM media_assets WHERE id = ? LIMIT 1")
                .bind(cid)
                .fetch_optional(pool)
                .await?;
        cursor = parent.flatten();
    }
    let mut frontier = ids.clone();
    while !frontier.is_empty() && ids.len() < 100 {
        let mut qb: QueryBuilder<MySql> =
            QueryBuilder::new("SELECT id FROM media_assets WHERE replaces_asset_id IN (");
        let mut sep = qb.separated(", ");
        for id in &frontier {
            sep.push_bind(*id);
        }
        sep.push_unseparated(")");
        let children: Vec<u64> = qb.build_query_scalar().fetch_all(pool).await?;
        frontier.clear();
        for ch in children {
            if seen.insert(ch) {
                ids.push(ch);
                frontier.push(ch);
            }
        }
    }
    Ok(ids)
}

async fn media_asset_versions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    let _ = sqlx::query_scalar::<_, u64>("SELECT id FROM media_assets WHERE id = ? LIMIT 1")
        .bind(asset)
        .fetch_optional(&state.pool)
        .await?
        .ok_or(ApiError::NotFound)?;

    let ids = version_chain_ids(&state.pool, asset).await?;
    #[derive(FromRow)]
    struct VersionRow {
        id: u64,
        version: i64,
        status: String,
        quality_status: Option<String>,
        is_active_version: i8,
        deleted_at: Option<NaiveDateTime>,
        original_name: String,
        size_bytes: i64,
        created_at: Option<NaiveDateTime>,
    }
    let mut qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, version, status, quality_status, is_active_version, deleted_at, original_name, size_bytes, created_at \
         FROM media_assets WHERE id IN (",
    );
    let mut sep = qb.separated(", ");
    for id in &ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(") ORDER BY version ASC, id ASC");
    let rows: Vec<VersionRow> = qb.build_query_as().fetch_all(&state.pool).await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|v| {
            json!({
                "id": v.id,
                "version": v.version,
                "status": v.status,
                "quality_status": v.quality_status,
                "is_active": v.is_active_version != 0,
                "archived": v.deleted_at.is_some(),
                "original_name": v.original_name,
                "size_bytes": v.size_bytes,
                "created_at": fmt_dt(v.created_at),
            })
        })
        .collect();

    Ok(Json(json!({ "data": items })))
}

async fn inspect_asset_readiness(pool: &sqlx::MySqlPool, asset: &MediaAssetRow) -> Value {
    if asset.processing_provider.as_deref() == Some("bunny") {
        let pmeta: Value = asset
            .provider_metadata
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!({}));
        let res_ok = pmeta
            .get("available_resolutions")
            .and_then(|v| v.as_array())
            .is_some_and(|a| !a.is_empty());
        let checks = json!({
            "provider_video": asset.provider_video_id.as_ref().is_some_and(|s| !s.is_empty()),
            "provider_processing_complete": pmeta.get("status").and_then(|v| v.as_i64()) == Some(3),
            "available_renditions": res_ok,
            "valid_duration": pmeta.get("duration").and_then(|v| v.as_f64()).unwrap_or(0.0) > 0.0,
            "processing_complete": asset.status == "ready",
        });
        let ready = checks
            .as_object()
            .is_some_and(|m| m.values().all(|v| v.as_bool() == Some(true)));
        return json!({ "ready": ready, "checks": checks });
    }

    let root = storage_root("private");
    let base = asset
        .rendition_path
        .as_deref()
        .unwrap_or("")
        .trim_matches('/');
    let meta: Value = asset
        .metadata
        .as_deref()
        .and_then(|s| serde_json::from_str(s).ok())
        .unwrap_or_else(|| json!({}));
    let has_video = meta
        .get("Streams")
        .and_then(|v| v.as_array())
        .is_some_and(|arr| {
            arr.iter().any(|s| {
                s.get("codec_type").and_then(|c| c.as_str()) == Some("video")
                    && s.get("width").and_then(|w| w.as_i64()).unwrap_or(0) > 0
                    && s.get("height").and_then(|h| h.as_i64()).unwrap_or(0) > 0
            })
        });
    let has_duration = meta
        .pointer("/Format/duration")
        .and_then(|v| {
            v.as_f64()
                .or_else(|| v.as_str().and_then(|s| s.parse().ok()))
        })
        .unwrap_or(0.0)
        > 0.0;
    let track_paths: Vec<String> =
        sqlx::query_scalar("SELECT path FROM media_asset_tracks WHERE media_asset_id = ?")
            .bind(asset.id)
            .fetch_all(pool)
            .await
            .unwrap_or_default();
    let tracks_ok = track_paths.iter().all(|p| root.join(p).is_file());

    let checks = json!({
        "private_source": asset.disk == "private" && root.join(&asset.source_path).is_file(),
        "valid_video_metadata": has_video && has_duration,
        "hls_master": asset.disk == "private" && !base.is_empty() && root.join(base).join("master.m3u8").is_file(),
        "dash_manifest": asset.disk == "private" && !base.is_empty() && root.join(base).join("manifest.mpd").is_file(),
        "poster": asset.disk == "private" && !base.is_empty() && root.join(base).join("poster.jpg").is_file(),
        "tracks": tracks_ok,
        "processing_complete": asset.status == "ready",
    });
    let ready = checks
        .as_object()
        .is_some_and(|m| m.values().all(|v| v.as_bool() == Some(true)));
    json!({ "ready": ready, "checks": checks })
}

async fn media_asset_quality(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    let row = load_asset(&state.pool, asset).await?;
    let readiness = inspect_asset_readiness(&state.pool, &row).await;
    Ok(Json(json!({
        "data": {
            "asset_id": row.id,
            "status": row.status,
            "ready": readiness["ready"],
            "checks": readiness["checks"],
        }
    })))
}

async fn activate_or_rollback_version(
    state: &AppState,
    headers: &HeaderMap,
    admin_id: u64,
    context_id: u64,
    target_id: u64,
    action: &str,
) -> Result<Json<Value>, ApiError> {
    let ids = version_chain_ids(&state.pool, context_id).await?;
    if !ids.contains(&target_id) {
        return Err(ApiError::NotFound);
    }
    let target = load_asset(&state.pool, target_id).await?;
    if target.status != "ready" || target.quality_status.as_deref() != Some("approved") {
        return Err(ApiError::Conflict(
            "Only a ready, quality-approved version can be activated.",
        ));
    }
    let readiness = inspect_asset_readiness(&state.pool, &target).await;
    if readiness["ready"].as_bool() != Some(true) {
        return Err(ApiError::Conflict(
            "The selected version failed technical readiness checks.",
        ));
    }

    let req_id = request_id_from_headers(headers);
    let mut tx = state.pool.begin().await?;
    let mut updated_content = 0i64;

    for table in ["entertainments", "episodes", "videos"] {
        let mut qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
            "SELECT id, status, media_asset_id FROM {table} WHERE media_asset_id IN ("
        ));
        let mut sep = qb.separated(", ");
        for id in &ids {
            sep.push_bind(*id);
        }
        sep.push_unseparated(") AND deleted_at IS NULL FOR UPDATE");
        let rows: Vec<(u64, i8, Option<u64>)> = qb.build_query_as().fetch_all(&mut *tx).await?;
        if rows.iter().any(|(_, st, _)| *st != 0) {
            return Err(ApiError::Conflict(
                "Published titles require the content review and publication workflow before activating a different source version.",
            ));
        }
        for (cid, _, maid) in rows {
            if maid != Some(target_id) {
                sqlx::query(&format!(
                    "UPDATE {table} SET media_asset_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?"
                ))
                .bind(target_id)
                .bind(cid)
                .execute(&mut *tx)
                .await?;
                updated_content += 1;
            }
        }
    }

    let mut clear_qb: QueryBuilder<MySql> =
        QueryBuilder::new("UPDATE media_assets SET is_active_version = 0 WHERE id IN (");
    let mut sep = clear_qb.separated(", ");
    for id in &ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    clear_qb.build().execute(&mut *tx).await?;

    sqlx::query("UPDATE media_assets SET is_active_version = 1 WHERE id = ?")
        .bind(target_id)
        .execute(&mut *tx)
        .await?;

    record_audit(
        &mut tx,
        admin_id,
        action,
        Some("App\\Models\\MediaAsset"),
        Some(&target_id.to_string()),
        &req_id,
        None,
        Some(json!({ "active_version": target_id, "draft_content_updated": updated_content })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({
        "data": { "active_version_id": target_id, "draft_content_updated": updated_content }
    })))
}

async fn media_asset_activate_version(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.version.activate")).await?;
    activate_or_rollback_version(
        &state,
        &headers,
        admin.id,
        asset,
        asset,
        "media.version.activated",
    )
    .await
}

async fn media_asset_rollback_version(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((asset, version)): Path<(u64, u64)>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.version.rollback")).await?;
    activate_or_rollback_version(
        &state,
        &headers,
        admin.id,
        asset,
        version,
        "media.version.rolled_back",
    )
    .await
}

async fn media_asset_refresh_provider(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.processing.manage")).await?;
    let row = load_asset(&state.pool, asset).await?;
    if row.processing_provider.as_deref() != Some("bunny") {
        return Err(ApiError::BadRequest(
            "This media asset is not managed by Bunny Stream.",
        ));
    }
    let guid = row
        .provider_video_id
        .as_deref()
        .ok_or(ApiError::BadRequest("Missing Bunny provider_video_id"))?;
    sync_bunny_asset(&state.pool, asset, guid, None).await?;
    let updated = load_asset(&state.pool, asset).await?;
    Ok(Json(json!({ "data": updated.to_payload(false) })))
}

#[derive(Deserialize)]
struct ReviewQualityInput {
    decision: String,
    notes: String,
}

async fn media_asset_review_quality(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    Json(input): Json<ReviewQualityInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.quality.review")).await?;
    let decision = match input.decision.as_str() {
        "approve" => "approved",
        "reject" => "rejected",
        "reprocess" => "reprocessing_required",
        _ => return Err(ApiError::BadRequest("Invalid quality review decision.")),
    };
    if input.notes.trim().len() < 3 || input.notes.len() > 2000 {
        return Err(ApiError::BadRequest("notes must be 3..=2000 chars."));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let locked = sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(asset)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if locked.status != "ready" {
        return Err(ApiError::Conflict(
            "Quality decisions require a ready asset.",
        ));
    }
    if locked.uploaded_by == Some(admin.id) {
        return Err(ApiError::Conflict(
            "A different administrator must perform the quality review.",
        ));
    }
    if input.decision == "approve" {
        let r = inspect_asset_readiness(&state.pool, &locked).await;
        if r["ready"].as_bool() != Some(true) {
            return Err(ApiError::Conflict(
                "Technical validation must pass before manual approval.",
            ));
        }
    }

    sqlx::query(
        "UPDATE media_assets SET quality_status = ?, quality_notes = ?, quality_reviewed_by = ?, \
         quality_reviewed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(decision)
    .bind(&input.notes)
    .bind(admin.id)
    .bind(asset)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "media.quality.reviewed",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        &req_id,
        Some(json!({ "quality_status": locked.quality_status })),
        Some(json!({ "quality_status": decision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(
        json!({ "data": { "asset_id": asset, "quality_status": decision } }),
    ))
}

async fn media_asset_restore(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.archive.restore")).await?;
    let row = sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? LIMIT 1"
    ))
    .bind(asset)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    if row.archived_at.is_none() {
        return Err(ApiError::Conflict("This asset is not archived."));
    }
    let root = storage_root(&row.disk);
    if !root.join(&row.source_path).is_file() {
        return Err(ApiError::Conflict(
            "The retained source is missing; this asset cannot be restored.",
        ));
    }
    if row.status == "ready" {
        let base = row
            .rendition_path
            .as_deref()
            .unwrap_or("")
            .trim_matches('/');
        if base.is_empty() || !root.join(base).join("master.m3u8").is_file() {
            return Err(ApiError::Conflict(
                "The active rendition is missing; restore is unavailable.",
            ));
        }
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    sqlx::query(
        "UPDATE media_assets SET archived_at = NULL, archived_by = NULL, archive_reason = NULL, \
         deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(asset)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "media.asset.restored",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        &req_id,
        Some(json!({ "archived": true })),
        Some(json!({ "archived": false })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(
        json!({ "data": { "id": asset, "restored": true, "published": false } }),
    ))
}

async fn media_asset_retry(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.transcode.retry")).await?;
    let row = load_asset(&state.pool, asset).await?;
    if row.processing_provider.as_deref() == Some("bunny") {
        return Ok((
            StatusCode::NOT_IMPLEMENTED,
            Json(json!({
                "message": "Bunny Stream owns this processing job. Refresh provider status or complete the provider-side recovery workflow instead of queueing a local transcode."
            })),
        ));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let locked = sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(asset)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if !matches!(locked.status.as_str(), "failed" | "ready") {
        return Err(ApiError::Conflict(
            "Only failed processing on an idle asset can be retried.",
        ));
    }

    let prev_job: Option<(u64, String, i32)> = sqlx::query_as(
        "SELECT id, status, max_attempts FROM media_processing_jobs \
         WHERE media_asset_id = ? AND type = 'transcode' ORDER BY id DESC LIMIT 1 FOR UPDATE",
    )
    .bind(asset)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((_, prev_status, max_attempts)) = prev_job else {
        return Err(ApiError::NotFound);
    };
    if prev_status != "failed" {
        return Err(ApiError::Conflict(
            "The latest processing attempt is not failed.",
        ));
    }
    let attempts_used: i64 = sqlx::query_scalar(
        "SELECT COALESCE(SUM(attempts), 0) FROM media_processing_jobs WHERE media_asset_id = ? AND type = 'transcode'",
    )
    .bind(asset)
    .fetch_one(&mut *tx)
    .await?;
    if attempts_used >= max_attempts as i64 {
        return Err(ApiError::Conflict(
            "Media job retry limit has been reached.",
        ));
    }
    let retry_num: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_processing_jobs WHERE media_asset_id = ? AND type = 'transcode'",
    )
    .bind(asset)
    .fetch_one(&mut *tx)
    .await?;
    let idem_key = hex::encode(Sha256::digest(
        format!("transcode:{asset}:retry:{retry_num}").as_bytes(),
    ));

    let res = sqlx::query(
        "INSERT INTO media_processing_jobs \
         (media_asset_id, type, status, attempts, max_attempts, idempotency_key, created_at, updated_at) \
         VALUES (?, 'transcode', 'queued', 0, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(asset)
    .bind(max_attempts)
    .bind(&idem_key)
    .execute(&mut *tx)
    .await?;
    let job_id = res.last_insert_id();

    let preserve = locked.status == "ready"
        && locked
            .rendition_path
            .as_ref()
            .is_some_and(|s| !s.is_empty());
    if !preserve {
        sqlx::query("UPDATE media_assets SET status = 'queued', failure_code = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(asset)
            .execute(&mut *tx)
            .await?;
    }

    record_audit(
        &mut tx,
        admin.id,
        "media.transcode.retry_requested",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        &req_id,
        Some(json!({ "status": locked.status })),
        Some(json!({ "job_id": job_id, "preserving_active_rendition": preserve })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::ACCEPTED,
        Json(json!({
            "data": { "job_id": job_id, "status": "queued", "queue_available": true }
        })),
    ))
}

async fn media_asset_add_track(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    let row = load_asset(&state.pool, asset).await?;

    let mut kind = String::new();
    let mut language = String::new();
    let mut display_name: Option<String> = None;
    let mut role = "main".to_owned();
    let mut is_default = false;
    let mut is_forced = false;
    let mut is_accessibility = false;
    let mut is_original = false;
    let mut is_dubbed = false;
    let mut sort_order: i32 = 0;
    let mut file_bytes: Option<Vec<u8>> = None;
    let mut file_name = String::new();
    let mut mime_type = "application/octet-stream".to_owned();

    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        let name = field.name().unwrap_or("").to_owned();
        if name == "file" {
            file_name = field.file_name().unwrap_or("track.vtt").to_owned();
            if let Some(ct) = field.content_type() {
                mime_type = ct.to_owned();
            }
            let bytes = field
                .bytes()
                .await
                .map_err(|_| ApiError::BadRequest("Failed to read track file."))?;
            if bytes.len() > 51200 * 1024 {
                return Err(ApiError::BadRequest("Track file exceeds 50MB limit."));
            }
            file_bytes = Some(bytes.to_vec());
        } else if let Ok(txt) = field.text().await {
            match name.as_str() {
                "kind" => kind = txt,
                "language" => language = txt.to_lowercase(),
                "display_name" => display_name = Some(txt),
                "role" => role = txt,
                "is_default" => is_default = txt == "1" || txt == "true",
                "is_forced" => is_forced = txt == "1" || txt == "true",
                "is_accessibility" => is_accessibility = txt == "1" || txt == "true",
                "is_original" => is_original = txt == "1" || txt == "true",
                "is_dubbed" => is_dubbed = txt == "1" || txt == "true",
                "sort_order" => sort_order = txt.parse().unwrap_or(0),
                _ => {}
            }
        }
    }

    if !matches!(kind.as_str(), "subtitle" | "audio") {
        return Err(ApiError::BadRequest("Invalid track kind."));
    }
    let perm = if kind == "subtitle" {
        "media.subtitles.manage"
    } else {
        "media.audio.manage"
    };
    if !has_permission(&state.pool, admin.id, perm).await? {
        return Err(ApiError::Forbidden);
    }
    if row.processing_provider.as_deref() == Some("bunny") {
        return Ok((
            StatusCode::NOT_IMPLEMENTED,
            Json(json!({
                "message": "Track upload to Bunny Stream is not supported by the current provider adapter. No local-only track was created."
            })),
        ));
    }
    if language.len() < 2 || language.len() > 12 {
        return Err(ApiError::BadRequest("Invalid language code."));
    }
    let Some(bytes) = file_bytes else {
        return Err(ApiError::BadRequest("Track file is required."));
    };
    if !matches!(row.status.as_str(), "uploaded" | "ready" | "failed") {
        return Err(ApiError::Conflict(
            "Wait for current media processing to finish before changing tracks.",
        ));
    }

    let safe_name = FsPath::new(&file_name)
        .file_name()
        .and_then(|s| s.to_str())
        .unwrap_or("track")
        .to_owned();
    let ext = FsPath::new(&safe_name)
        .extension()
        .and_then(|e| e.to_str())
        .unwrap_or("bin")
        .to_lowercase();
    let rel_path = format!("media/tracks/{asset}/{}.{ext}", Uuid::new_v4());
    let dest = storage_root("private").join(&rel_path);
    if let Some(parent) = dest.parent() {
        tokio::fs::create_dir_all(parent)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to create track directory."))?;
    }
    tokio::fs::write(&dest, &bytes)
        .await
        .map_err(|_| ApiError::BadRequest("Unable to store uploaded track."))?;

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let dup: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_asset_tracks WHERE media_asset_id = ? AND kind = ? AND language = ? AND role = ?",
    )
    .bind(asset)
    .bind(&kind)
    .bind(&language)
    .bind(&role)
    .fetch_one(&mut *tx)
    .await?;
    if dup > 0 {
        let _ = tokio::fs::remove_file(&dest).await;
        return Err(ApiError::Conflict(
            "This track role and language already exists.",
        ));
    }
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_asset_tracks WHERE media_asset_id = ? AND kind = ?",
    )
    .bind(asset)
    .bind(&kind)
    .fetch_one(&mut *tx)
    .await?;
    if count >= 8 {
        let _ = tokio::fs::remove_file(&dest).await;
        return Err(ApiError::BadRequest(
            "The maximum number of tracks for this type has been reached.",
        ));
    }

    if is_default {
        sqlx::query(
            "UPDATE media_asset_tracks SET is_default = 0 WHERE media_asset_id = ? AND kind = ?",
        )
        .bind(asset)
        .bind(&kind)
        .execute(&mut *tx)
        .await?;
    }

    let dn = display_name.unwrap_or_else(|| {
        FsPath::new(&safe_name)
            .file_stem()
            .and_then(|s| s.to_str())
            .unwrap_or(&safe_name)
            .to_owned()
    });
    let res = sqlx::query(
        "INSERT INTO media_asset_tracks \
         (media_asset_id, uploaded_by, kind, language, display_name, role, is_default, is_forced, is_accessibility, is_original, is_dubbed, sort_order, original_name, disk, path, mime_type, size_bytes, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'private', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(asset)
    .bind(admin.id)
    .bind(&kind)
    .bind(&language)
    .bind(&dn)
    .bind(&role)
    .bind(is_default as i8)
    .bind(is_forced as i8)
    .bind(is_accessibility as i8)
    .bind(is_original as i8)
    .bind(is_dubbed as i8)
    .bind(sort_order)
    .bind(&safe_name)
    .bind(&rel_path)
    .bind(&mime_type)
    .bind(bytes.len() as i64)
    .execute(&mut *tx)
    .await?;
    let track_id = res.last_insert_id();

    record_audit(
        &mut tx,
        admin.id,
        "media.track.added",
        Some("App\\Models\\MediaAssetTrack"),
        Some(&track_id.to_string()),
        &req_id,
        None,
        Some(json!({ "media_asset_id": asset, "kind": kind, "language": language })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "id": track_id,
                "kind": kind,
                "language": language,
                "display_name": dn,
                "original_name": safe_name,
                "mime_type": mime_type,
                "size_bytes": bytes.len(),
                "is_default": is_default,
                "is_forced": is_forced,
                "is_accessibility": is_accessibility,
                "is_original": is_original,
                "is_dubbed": is_dubbed,
                "sort_order": sort_order,
                "processing_queue": "not_required",
            }
        })),
    ))
}

async fn media_asset_delete_track(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((asset, track)): Path<(u64, u64)>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    let row = load_asset(&state.pool, asset).await?;
    let t_row: Option<(String, String, String)> = sqlx::query_as(
        "SELECT kind, language, role FROM media_asset_tracks WHERE id = ? AND media_asset_id = ? LIMIT 1",
    )
    .bind(track)
    .bind(asset)
    .fetch_optional(&state.pool)
    .await?;
    let Some((kind, language, role)) = t_row else {
        return Err(ApiError::NotFound);
    };
    let perm = if kind == "subtitle" {
        "media.subtitles.manage"
    } else {
        "media.audio.manage"
    };
    if !has_permission(&state.pool, admin.id, perm).await? {
        return Err(ApiError::Forbidden);
    }
    if row.processing_provider.as_deref() == Some("bunny") {
        return Ok((
            StatusCode::NOT_IMPLEMENTED,
            Json(json!({
                "message": "Track removal from Bunny Stream is not supported by the current provider adapter."
            })),
        ));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    sqlx::query("DELETE FROM media_asset_tracks WHERE id = ? AND media_asset_id = ?")
        .bind(track)
        .bind(asset)
        .execute(&mut *tx)
        .await?;
    record_audit(
        &mut tx,
        admin.id,
        "media.track.removed",
        Some("App\\Models\\MediaAssetTrack"),
        Some(&track.to_string()),
        &req_id,
        Some(json!({ "media_asset_id": asset, "kind": kind, "language": language, "role": role })),
        None,
        "success",
    )
    .await?;
    tx.commit().await?;

    let was_ready =
        row.status == "ready" && row.rendition_path.as_ref().is_some_and(|s| !s.is_empty());
    Ok((
        StatusCode::OK,
        Json(json!({
            "data": {
                "deleted": true,
                "active_rendition_preserved": was_ready,
                "processing_queue": "not_required",
            }
        })),
    ))
}

#[derive(Deserialize)]
struct AttachContentInput {
    content_type: Option<String>,
    content_id: String,
}

async fn media_asset_attach_content(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    Json(input): Json<AttachContentInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.update")).await?;
    if !has_permission(&state.pool, admin.id, "content.update").await? {
        return Err(ApiError::Forbidden);
    }
    let ctype = input.content_type.as_deref().unwrap_or("entertainment");
    let table = match ctype {
        "entertainment" => "entertainments",
        "episode" => "episodes",
        "video" => "videos",
        _ => return Err(ApiError::BadRequest("Invalid content_type.")),
    };
    if input.content_id.is_empty() || input.content_id.len() > 64 {
        return Err(ApiError::BadRequest("Invalid content_id."));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let a_status: Option<String> = sqlx::query_scalar(
        "SELECT status FROM media_assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(asset)
    .fetch_optional(&mut *tx)
    .await?;
    let Some(ast) = a_status else {
        return Err(ApiError::NotFound);
    };
    if !matches!(ast.as_str(), "queued" | "processing" | "ready" | "failed") {
        return Err(ApiError::Conflict(
            "Asset cannot be attached in its current state.",
        ));
    }

    let content_row: Option<(i8, Option<u64>)> = sqlx::query_as(&format!(
        "SELECT status, media_asset_id FROM {table} WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(&input.content_id)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((c_status, before_maid)) = content_row else {
        return Err(ApiError::NotFound);
    };
    if c_status != 0 {
        return Err(ApiError::Conflict(
            "Published content must use the reviewed replacement workflow.",
        ));
    }

    sqlx::query(&format!(
        "UPDATE {table} SET media_asset_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?"
    ))
    .bind(asset)
    .bind(&input.content_id)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "media.asset.attached",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        &req_id,
        Some(json!({ "content_type": ctype, "content_id": input.content_id, "media_asset_id": before_maid })),
        Some(json!({ "content_type": ctype, "content_id": input.content_id, "media_asset_id": asset })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({
        "data": { "media_asset_id": asset, "content_type": ctype, "content_id": input.content_id }
    })))
}

async fn media_cancel_processing_job(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(job): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.processing.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let row: Option<(u64, String, Option<String>)> = sqlx::query_as(
        "SELECT j.media_asset_id, j.status, a.processing_provider \
         FROM media_processing_jobs j \
         LEFT JOIN media_assets a ON a.id = j.media_asset_id \
         WHERE j.id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(job)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((asset_id, j_status, provider)) = row else {
        return Err(ApiError::NotFound);
    };
    if provider.as_deref() == Some("bunny") {
        return Ok((
            StatusCode::NOT_IMPLEMENTED,
            Json(json!({
                "message": "Bunny Stream processing cannot be cancelled from this application. The provider continues encoding independently."
            })),
        ));
    }
    if !matches!(j_status.as_str(), "queued" | "processing") {
        return Err(ApiError::Conflict(
            "Only active processing jobs can be cancelled.",
        ));
    }

    sqlx::query(
        "UPDATE media_processing_jobs SET status = 'cancelled', failure_code = 'processing_cancelled', \
         failure_message = 'Cancelled by an authorized administrator.', completed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(job)
    .execute(&mut *tx)
    .await?;

    sqlx::query(
        "UPDATE media_assets SET status = 'failed', failure_code = 'processing_cancelled', updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND status != 'ready' AND (rendition_path IS NULL OR rendition_path = '')",
    )
    .bind(asset_id)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "media.processing.cancelled",
        Some("App\\Models\\MediaProcessingJob"),
        Some(&job.to_string()),
        &req_id,
        Some(json!({ "status": j_status })),
        Some(json!({ "status": "cancelled" })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::OK,
        Json(json!({ "data": { "id": job, "status": "cancelled" } })),
    ))
}

// ---------------------------------------------------------------------------
// Chunked Uploads
// ---------------------------------------------------------------------------

#[derive(Deserialize)]
struct BeginUploadInput {
    file_name: String,
    size_bytes: u64,
    sha256: Option<String>,
    session_id: Option<String>,
    replaces_asset_id: Option<u64>,
    category: Option<String>,
    display_name: Option<String>,
}

#[derive(FromRow)]
struct UploadSessionRow {
    id: String,
    user_id: u64,
    media_asset_id: Option<u64>,
    provider: Option<String>,
    provider_video_id: Option<String>,
    original_name: String,
    display_name: String,
    category: String,
    total_size: i64,
    chunk_size: i64,
    chunk_count: i64,
    chunk_checksums: Option<String>,
    expected_sha256: Option<String>,
    replaces_asset_id: Option<u64>,
    status: String,
    expires_at: NaiveDateTime,
}

async fn media_begin_upload(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<BeginUploadInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    if input.size_bytes == 0 || input.size_bytes > MAX_UPLOAD_BYTES {
        return Err(ApiError::BadRequest("Invalid size_bytes."));
    }
    let clean_name = FsPath::new(&input.file_name)
        .file_name()
        .and_then(|s| s.to_str())
        .unwrap_or("")
        .to_owned();
    if clean_name != input.file_name || clean_name.is_empty() || clean_name.len() > 255 {
        return Err(ApiError::BadRequest("Invalid media filename."));
    }
    let ext = FsPath::new(&clean_name)
        .extension()
        .and_then(|e| e.to_str())
        .unwrap_or("")
        .to_lowercase();
    if !matches!(
        ext.as_str(),
        "mp4" | "mov" | "mkv" | "webm" | "m4v" | "avi" | "mpg" | "mpeg"
    ) {
        return Err(ApiError::BadRequest("Unsupported video extension."));
    }

    if let Some(rep_id) = input.replaces_asset_id {
        if !has_permission(&state.pool, admin.id, "media.update").await? {
            return Err(ApiError::Forbidden);
        }
        let prev = load_asset(&state.pool, rep_id).await?;
        if !matches!(prev.status.as_str(), "ready" | "failed") {
            return Err(ApiError::Conflict(
                "Only idle media assets can be replaced.",
            ));
        }
    }

    let category = input.category.unwrap_or_else(|| "video".to_owned());
    let display_name = input
        .display_name
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_owned)
        .unwrap_or_else(|| {
            FsPath::new(&clean_name)
                .file_stem()
                .and_then(|s| s.to_str())
                .unwrap_or(&clean_name)
                .to_owned()
        });

    let chunk_count = (input.size_bytes + CHUNK_SIZE_BYTES - 1) / CHUNK_SIZE_BYTES;
    if chunk_count > 2048 {
        return Err(ApiError::BadRequest(
            "Media file has too many upload parts.",
        ));
    }

    if let Some(ref sid) = input.session_id {
        let sess: UploadSessionRow = sqlx::query_as(
            "SELECT id, user_id, media_asset_id, provider, provider_video_id, original_name, display_name, category, \
                    total_size, chunk_size, chunk_count, chunk_checksums, expected_sha256, replaces_asset_id, status, expires_at \
             FROM media_upload_sessions WHERE id = ? AND user_id = ? LIMIT 1",
        )
        .bind(sid)
        .bind(admin.id)
        .fetch_optional(&state.pool)
        .await?
        .ok_or(ApiError::NotFound)?;
        if sess.status != "uploading"
            || sess.expires_at < Utc::now().naive_utc()
            || sess.original_name != clean_name
            || sess.total_size != input.size_bytes as i64
            || sess.replaces_asset_id != input.replaces_asset_id
            || sess.category != category
            || sess.display_name != display_name
        {
            return Err(ApiError::Conflict(
                "Upload session cannot be resumed for this file.",
            ));
        }
        let checksums: Value = sess
            .chunk_checksums
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!({}));
        return Ok((
            StatusCode::OK,
            Json(json!({
                "data": {
                    "id": sess.id,
                    "chunk_size": sess.chunk_size,
                    "chunk_count": sess.chunk_count,
                    "received_chunks": [],
                    "chunk_checksums": checksums,
                    "category": sess.category,
                    "display_name": sess.display_name,
                    "replaces_asset_id": sess.replaces_asset_id,
                    "expires_at": fmt_dt(Some(sess.expires_at)),
                }
            })),
        ));
    }

    let sid = Uuid::new_v4().to_string();
    let expected_sha = input.sha256.map(|s| s.to_lowercase());
    let mut tx = state.pool.begin().await?;
    sqlx::query(
        "INSERT INTO media_upload_sessions \
         (id, user_id, provider, original_name, display_name, category, total_size, chunk_size, chunk_count, expected_sha256, replaces_asset_id, status, expires_at, created_at, updated_at) \
         VALUES (?, ?, 'local', ?, ?, ?, ?, ?, ?, ?, ?, 'uploading', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&sid)
    .bind(admin.id)
    .bind(&clean_name)
    .bind(&display_name)
    .bind(&category)
    .bind(input.size_bytes as i64)
    .bind(CHUNK_SIZE_BYTES as i64)
    .bind(chunk_count as i64)
    .bind(&expected_sha)
    .bind(input.replaces_asset_id)
    .execute(&mut *tx)
    .await?;

    let expires_at: NaiveDateTime =
        sqlx::query_scalar("SELECT expires_at FROM media_upload_sessions WHERE id = ?")
            .bind(&sid)
            .fetch_one(&mut *tx)
            .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "id": sid,
                "chunk_size": CHUNK_SIZE_BYTES,
                "chunk_count": chunk_count,
                "received_chunks": [],
                "chunk_checksums": {},
                "category": category,
                "display_name": display_name,
                "replaces_asset_id": input.replaces_asset_id,
                "expires_at": fmt_dt(Some(expires_at)),
            }
        })),
    ))
}

async fn media_cancel_upload(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(session): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let row: Option<(String, Option<String>)> = sqlx::query_as(
        "SELECT status, provider FROM media_upload_sessions WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(&session)
    .bind(admin.id)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((st, _provider)) = row else {
        return Err(ApiError::NotFound);
    };
    if !matches!(st.as_str(), "cancelled" | "expired") {
        if !matches!(st.as_str(), "uploading" | "assembling") {
            return Err(ApiError::Conflict("Completed uploads cannot be cancelled."));
        }
        sqlx::query("UPDATE media_upload_sessions SET status = 'cancelled', updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(&session)
            .execute(&mut *tx)
            .await?;
        record_audit(
            &mut tx,
            admin.id,
            "media.upload.cancelled",
            Some("App\\Models\\MediaUploadSession"),
            Some(&session),
            &req_id,
            Some(json!({ "status": st })),
            Some(json!({ "status": "cancelled" })),
            "success",
        )
        .await?;
    }
    tx.commit().await?;

    let dir = storage_root("private").join("media/uploads").join(&session);
    let _ = tokio::fs::remove_dir_all(&dir).await;

    Ok(Json(
        json!({ "data": { "id": session, "cancelled": true } }),
    ))
}

async fn media_upload_chunk(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((session_id, index)): Path<(String, u64)>,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    let mut chunk_bytes: Option<Vec<u8>> = None;
    let mut chunk_sha: Option<String> = None;

    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        let name = field.name().unwrap_or("").to_owned();
        if name == "chunk" {
            chunk_bytes = Some(
                field
                    .bytes()
                    .await
                    .map_err(|_| ApiError::BadRequest("Failed to read chunk."))?
                    .to_vec(),
            );
        } else if name == "chunk_sha256" {
            if let Ok(s) = field.text().await {
                chunk_sha = Some(s.to_lowercase());
            }
        }
    }
    let bytes = chunk_bytes.ok_or(ApiError::BadRequest("chunk is required."))?;
    let actual_sha = hex::encode(Sha256::digest(&bytes));
    if let Some(ref expected) = chunk_sha {
        if !constant_time_eq(expected.as_bytes(), actual_sha.as_bytes()) {
            return Err(ApiError::BadRequest("Chunk checksum verification failed."));
        }
    }

    let mut tx = state.pool.begin().await?;
    let sess: UploadSessionRow = sqlx::query_as(
        "SELECT id, user_id, media_asset_id, provider, provider_video_id, original_name, display_name, category, \
                total_size, chunk_size, chunk_count, chunk_checksums, expected_sha256, replaces_asset_id, status, expires_at \
         FROM media_upload_sessions \
         WHERE id = ? AND user_id = ? AND status = 'uploading' AND expires_at > UTC_TIMESTAMP() FOR UPDATE",
    )
    .bind(&session_id)
    .bind(admin.id)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if index as i64 >= sess.chunk_count {
        return Err(ApiError::BadRequest("Chunk index is out of range."));
    }
    let expected_bytes = if (index as i64) == sess.chunk_count - 1 {
        sess.total_size - (index as i64 * sess.chunk_size)
    } else {
        sess.chunk_size
    };
    if bytes.len() as i64 != expected_bytes {
        return Err(ApiError::BadRequest(
            "Chunk size does not match the upload session.",
        ));
    }

    let part_path = storage_root("private")
        .join("media/uploads")
        .join(&sess.id)
        .join(format!("{index}.part"));
    if let Some(parent) = part_path.parent() {
        tokio::fs::create_dir_all(parent)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to create upload dir."))?;
    }
    let created = if part_path.is_file() {
        let existing = tokio::fs::read(&part_path)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to read existing chunk."))?;
        let ex_sha = hex::encode(Sha256::digest(&existing));
        if !constant_time_eq(ex_sha.as_bytes(), actual_sha.as_bytes()) {
            return Err(ApiError::Conflict(
                "Chunk index already contains different data.",
            ));
        }
        false
    } else {
        tokio::fs::write(&part_path, &bytes)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to store uploaded chunk."))?;
        true
    };

    let mut checksums: serde_json::Map<String, Value> = sess
        .chunk_checksums
        .as_deref()
        .and_then(|s| serde_json::from_str(s).ok())
        .unwrap_or_default();
    checksums.insert(index.to_string(), json!(actual_sha));
    sqlx::query("UPDATE media_upload_sessions SET chunk_checksums = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(Value::Object(checksums).to_string())
        .bind(&sess.id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    Ok((
        if created {
            StatusCode::CREATED
        } else {
            StatusCode::OK
        },
        Json(json!({ "data": { "index": index, "sha256": actual_sha, "received": true } })),
    ))
}

async fn media_complete_upload(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(session_id): Path<String>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let sess: UploadSessionRow = sqlx::query_as(
        "SELECT id, user_id, media_asset_id, provider, provider_video_id, original_name, display_name, category, \
                total_size, chunk_size, chunk_count, chunk_checksums, expected_sha256, replaces_asset_id, status, expires_at \
         FROM media_upload_sessions WHERE id = ? AND user_id = ? FOR UPDATE",
    )
    .bind(&session_id)
    .bind(admin.id)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if sess.status != "uploading" || sess.expires_at < Utc::now().naive_utc() {
        return Err(ApiError::Conflict("Upload session is no longer active."));
    }
    sqlx::query("UPDATE media_upload_sessions SET status = 'assembling', updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(&session_id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    let ext = FsPath::new(&sess.original_name)
        .extension()
        .and_then(|e| e.to_str())
        .unwrap_or("mp4")
        .to_lowercase();
    let asset_dir = Uuid::new_v4().to_string();
    let source_rel = format!("media/originals/{asset_dir}/source.{ext}");
    let source_abs = storage_root("private").join(&source_rel);
    if let Some(parent) = source_abs.parent() {
        tokio::fs::create_dir_all(parent)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to prepare media directory."))?;
    }

    let mut out = tokio::fs::File::create(&source_abs)
        .await
        .map_err(|_| ApiError::BadRequest("Unable to create assembled file."))?;
    let mut hasher = Sha256::new();
    let mut total_written: i64 = 0;
    let upload_dir = storage_root("private").join("media/uploads").join(&sess.id);

    for idx in 0..sess.chunk_count {
        let part = upload_dir.join(format!("{idx}.part"));
        let Ok(bytes) = tokio::fs::read(&part).await else {
            let _ = tokio::fs::remove_file(&source_abs).await;
            sqlx::query("UPDATE media_upload_sessions SET status = 'uploading' WHERE id = ?")
                .bind(&session_id)
                .execute(&state.pool)
                .await?;
            return Err(ApiError::Conflict("Upload is missing a chunk."));
        };
        total_written += bytes.len() as i64;
        hasher.update(&bytes);
        out.write_all(&bytes)
            .await
            .map_err(|_| ApiError::BadRequest("Failed writing assembled file."))?;
    }
    let sha = hex::encode(hasher.finalize());
    if total_written != sess.total_size {
        let _ = tokio::fs::remove_file(&source_abs).await;
        return Err(ApiError::BadRequest(
            "Assembled size does not match the upload declaration.",
        ));
    }
    if let Some(ref exp) = sess.expected_sha256 {
        if !constant_time_eq(exp.as_bytes(), sha.as_bytes()) {
            let _ = tokio::fs::remove_file(&source_abs).await;
            return Err(ApiError::BadRequest("Media checksum verification failed."));
        }
    }

    let dup_id: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM media_assets WHERE sha256 = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(&sha)
    .fetch_optional(&state.pool)
    .await?;
    if let Some(existing_id) = dup_id {
        let _ = tokio::fs::remove_file(&source_abs).await;
        let _ = tokio::fs::remove_dir_all(&upload_dir).await;
        sqlx::query("UPDATE media_upload_sessions SET status = 'duplicate' WHERE id = ?")
            .bind(&session_id)
            .execute(&state.pool)
            .await?;
        return Ok((
            StatusCode::CONFLICT,
            Json(json!({
                "data": {
                    "upload_complete": false,
                    "duplicate": true,
                    "existing_asset_id": existing_id,
                    "message": "This exact source file is already in the media library.",
                }
            })),
        ));
    }

    let mut tx2 = state.pool.begin().await?;
    let prev_version: i64 = if let Some(rep_id) = sess.replaces_asset_id {
        sqlx::query_scalar("SELECT version FROM media_assets WHERE id = ? FOR UPDATE")
            .bind(rep_id)
            .fetch_optional(&mut *tx2)
            .await?
            .unwrap_or(0)
    } else {
        0
    };
    let version = prev_version + 1;
    let is_active = if sess.replaces_asset_id.is_none() {
        1i8
    } else {
        0i8
    };
    let res = sqlx::query(
        "INSERT INTO media_assets \
         (replaces_asset_id, version, is_active_version, category, display_name, quality_status, uploaded_by, original_name, disk, source_path, mime_type, extension, size_bytes, sha256, status, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'pending_inspection', ?, ?, 'private', ?, 'video/mp4', ?, ?, ?, 'queued', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(sess.replaces_asset_id)
    .bind(version)
    .bind(is_active)
    .bind(&sess.category)
    .bind(&sess.display_name)
    .bind(admin.id)
    .bind(&sess.original_name)
    .bind(&source_rel)
    .bind(&ext)
    .bind(total_written)
    .bind(&sha)
    .execute(&mut *tx2)
    .await?;
    let asset_id = res.last_insert_id();

    let idem = hex::encode(Sha256::digest(
        format!("transcode:{asset_id}:v{version}").as_bytes(),
    ));
    sqlx::query(
        "INSERT INTO media_processing_jobs (media_asset_id, type, status, idempotency_key, created_at, updated_at) \
         VALUES (?, 'transcode', 'queued', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(asset_id)
    .bind(&idem)
    .execute(&mut *tx2)
    .await?;

    sqlx::query("UPDATE media_upload_sessions SET status = 'completed', updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(&session_id)
        .execute(&mut *tx2)
        .await?;

    record_audit(
        &mut tx2,
        admin.id,
        "media.upload.completed",
        Some("App\\Models\\MediaAsset"),
        Some(&asset_id.to_string()),
        &req_id,
        None,
        Some(json!({ "version": version, "size_bytes": total_written })),
        "success",
    )
    .await?;
    tx2.commit().await?;

    let _ = tokio::fs::remove_dir_all(&upload_dir).await;
    let created = load_asset(&state.pool, asset_id).await?;
    let mut payload = created.to_payload(false);
    if let Some(m) = payload.as_object_mut() {
        m.insert("upload_complete".to_owned(), json!(true));
        m.insert("processing_queue".to_owned(), json!("queued"));
    }
    Ok((StatusCode::CREATED, Json(json!({ "data": payload }))))
}

// ---------------------------------------------------------------------------
// 3. Video Catalog
// ---------------------------------------------------------------------------

#[derive(Deserialize)]
struct VideosIndexQuery {
    search: Option<String>,
    status: Option<String>,
    access: Option<String>,
    media_source: Option<String>,
    artwork: Option<String>,
    review_status: Option<String>,
    sort_by: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct VideoRow {
    id: u64,
    name: String,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    short_desc: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    thumbnail_url: Option<String>,
    duration: Option<String>,
    release_date: Option<NaiveDate>,
    access: Option<String>,
    plan_id: Option<u64>,
    plan_name: Option<String>,
    plan_level: Option<i64>,
    imdb_rating: Option<f64>,
    content_rating: Option<String>,
    is_restricted: i8,
    price: Option<f64>,
    purchase_type: Option<String>,
    access_duration: Option<i64>,
    discount: Option<f64>,
    available_for: Option<i64>,
    status: i8,
    media_asset_id: Option<u64>,
    updated_at: Option<NaiveDateTime>,
}

impl VideoRow {
    fn to_json(&self) -> Value {
        let plan = self.plan_id.map(|pid| {
            json!({
                "id": pid,
                "name": self.plan_name,
                "level": self.plan_level,
            })
        });
        json!({
            "id": self.id.to_string(),
            "name": self.name,
            "name_bn": self.name_bn,
            "slug": self.slug,
            "description": self.description,
            "description_bn": self.description_bn,
            "short_desc": self.short_desc,
            "poster_url": self.poster_url,
            "poster_tv_url": self.poster_tv_url,
            "thumbnail_url": self.thumbnail_url,
            "duration": self.duration,
            "release_date": fmt_date(self.release_date),
            "access": self.access.as_deref().filter(|s| !s.is_empty()).unwrap_or("free"),
            "plan_id": self.plan_id,
            "plan": plan,
            "IMDb_rating": self.imdb_rating,
            "content_rating": self.content_rating,
            "is_restricted": self.is_restricted != 0,
            "price": self.price,
            "purchase_type": self.purchase_type,
            "access_duration": self.access_duration,
            "discount": self.discount,
            "available_for": self.available_for,
            "status": if self.status != 0 { "published" } else { "draft" },
            "media_asset_id": self.media_asset_id,
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}

const VIDEO_SELECT_COLS: &str = "v.id, v.name, v.name_bn, v.slug, v.description, v.description_bn, v.short_desc, \
    v.poster_url, v.poster_tv_url, v.thumbnail_url, v.duration, v.release_date, v.access, v.plan_id, \
    p.name AS plan_name, p.level AS plan_level, v.IMDb_rating AS imdb_rating, v.content_rating, \
    v.is_restricted, v.price, v.purchase_type, v.access_duration, v.discount, v.available_for, \
    v.status, v.media_asset_id, v.updated_at";

async fn videos_upload_artwork(
    State(state): State<AppState>,
    headers: HeaderMap,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    let can_create = has_permission(&state.pool, admin.id, "content.create").await?;
    let can_update = has_permission(&state.pool, admin.id, "content.update").await?;
    if !can_create && !can_update {
        return Err(ApiError::Forbidden);
    }

    let mut img_bytes: Option<Vec<u8>> = None;
    let mut ext = "jpg".to_owned();
    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        if field.name() == Some("image") {
            let fname = field.file_name().unwrap_or("artwork.jpg").to_owned();
            ext = FsPath::new(&fname)
                .extension()
                .and_then(|e| e.to_str())
                .unwrap_or("jpg")
                .to_lowercase();
            let bytes = field
                .bytes()
                .await
                .map_err(|_| ApiError::BadRequest("Failed to read artwork image."))?;
            if bytes.len() > 5120 * 1024 {
                return Err(ApiError::BadRequest("Artwork exceeds 5MB limit."));
            }
            img_bytes = Some(bytes.to_vec());
        }
    }
    if !matches!(ext.as_str(), "jpg" | "jpeg" | "png" | "webp") {
        return Err(ApiError::BadRequest("Unsupported artwork image format."));
    }
    let Some(bytes) = img_bytes else {
        return Err(ApiError::BadRequest("image is required."));
    };
    let rel = format!("video-artwork/{}.{ext}", Uuid::new_v4());
    let dest = storage_root("public").join(&rel);
    if let Some(parent) = dest.parent() {
        tokio::fs::create_dir_all(parent)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to store artwork."))?;
    }
    tokio::fs::write(&dest, &bytes)
        .await
        .map_err(|_| ApiError::BadRequest("The artwork image could not be stored."))?;

    let url = format!("{}/storage/{rel}", app_url().trim_end_matches('/'));
    Ok((StatusCode::CREATED, Json(json!({ "data": { "url": url } }))))
}

async fn videos_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<VideosIndexQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let mut count_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT COUNT(*) FROM videos v WHERE v.type = 'video' AND v.deleted_at IS NULL",
    );
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
         WHERE v.type = 'video' AND v.deleted_at IS NULL"
    ));

    if let Some(ref s) = query.search {
        if !s.trim().is_empty() {
            let like = format!("%{}%", s.trim());
            count_qb
                .push(" AND (v.name LIKE ")
                .push_bind(like.clone())
                .push(" OR v.name_bn LIKE ")
                .push_bind(like.clone())
                .push(" OR v.slug LIKE ")
                .push_bind(like.clone())
                .push(")");
            data_qb
                .push(" AND (v.name LIKE ")
                .push_bind(like.clone())
                .push(" OR v.name_bn LIKE ")
                .push_bind(like.clone())
                .push(" OR v.slug LIKE ")
                .push_bind(like)
                .push(")");
        }
    }
    if let Some(ref st) = query.status {
        let flag = if st == "published" { 1i8 } else { 0i8 };
        count_qb.push(" AND v.status = ").push_bind(flag);
        data_qb.push(" AND v.status = ").push_bind(flag);
    }
    if let Some(ref acc) = query.access {
        count_qb.push(" AND v.access = ").push_bind(acc);
        data_qb.push(" AND v.access = ").push_bind(acc);
    }
    if let Some(ref ms) = query.media_source {
        if ms == "linked" {
            count_qb.push(" AND v.media_asset_id IS NOT NULL");
            data_qb.push(" AND v.media_asset_id IS NOT NULL");
        } else if ms == "missing" {
            count_qb.push(" AND v.media_asset_id IS NULL");
            data_qb.push(" AND v.media_asset_id IS NULL");
        }
    }
    if let Some(ref art) = query.artwork {
        if art == "missing" {
            count_qb.push(
                " AND v.poster_url IS NULL AND v.poster_tv_url IS NULL AND v.thumbnail_url IS NULL",
            );
            data_qb.push(
                " AND v.poster_url IS NULL AND v.poster_tv_url IS NULL AND v.thumbnail_url IS NULL",
            );
        } else if art == "complete" {
            count_qb.push(" AND (v.poster_url IS NOT NULL OR v.poster_tv_url IS NOT NULL OR v.thumbnail_url IS NOT NULL)");
            data_qb.push(" AND (v.poster_url IS NOT NULL OR v.poster_tv_url IS NOT NULL OR v.thumbnail_url IS NOT NULL)");
        }
    }
    if let Some(ref rs) = query.review_status {
        if rs == "not_submitted" {
            let clause = " AND NOT EXISTS (SELECT 1 FROM admin_content_review_submissions lr WHERE lr.content_type = 'video' AND lr.content_id = CAST(v.id AS CHAR))";
            count_qb.push(clause);
            data_qb.push(clause);
        } else {
            let clause = " AND EXISTS (SELECT 1 FROM admin_content_review_submissions lr WHERE lr.content_type = 'video' AND lr.content_id = CAST(v.id AS CHAR) AND lr.status = ";
            count_qb.push(clause).push_bind(rs).push(")");
            data_qb.push(clause).push_bind(rs).push(")");
        }
    }

    let order_clause = match query.sort_by.as_deref() {
        Some("oldest_updated") => " ORDER BY v.updated_at ASC, v.id ASC",
        Some("title_asc") => " ORDER BY v.name ASC, v.updated_at DESC, v.id ASC",
        Some("title_desc") => " ORDER BY v.name DESC, v.updated_at DESC, v.id ASC",
        Some("release_newest") => " ORDER BY v.release_date DESC, v.updated_at DESC, v.id ASC",
        Some("release_oldest") => " ORDER BY v.release_date ASC, v.updated_at DESC, v.id ASC",
        _ => " ORDER BY v.updated_at DESC, v.id ASC",
    };
    data_qb
        .push(order_clause)
        .push(" LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<VideoRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let plans: Vec<(u64, String, Option<i64>)> = sqlx::query_as(
        "SELECT id, name, level FROM plan WHERE status = 1 AND deleted_at IS NULL ORDER BY level ASC",
    )
    .fetch_all(&state.pool)
    .await?;

    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;
    Ok(Json(json!({
        "data": rows.into_iter().map(|r| r.to_json()).collect::<Vec<_>>(),
        "plans": plans.into_iter().map(|(id, name, level)| json!({ "id": id, "name": name, "level": level })).collect::<Vec<_>>(),
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    })))
}

#[derive(Deserialize)]
struct VideoInput {
    name: Option<String>,
    name_bn: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    short_desc: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    thumbnail_url: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    access: Option<String>,
    plan_id: Option<u64>,
    #[serde(rename = "IMDb_rating")]
    imdb_rating: Option<f64>,
    content_rating: Option<String>,
    is_restricted: Option<bool>,
    price: Option<f64>,
    purchase_type: Option<String>,
    access_duration: Option<i64>,
    discount: Option<f64>,
    available_for: Option<i64>,
}

async fn videos_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<VideoInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.create")).await?;
    let name = input
        .name
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .ok_or(ApiError::BadRequest("name is required."))?;
    let access = input
        .access
        .as_deref()
        .ok_or(ApiError::BadRequest("access is required."))?;
    if !matches!(access, "free" | "paid" | "pay-per-view") {
        return Err(ApiError::BadRequest("Invalid access."));
    }
    if access == "paid" && input.plan_id.is_none() {
        return Err(ApiError::BadRequest(
            "Choose an active subscription plan for paid access.",
        ));
    }
    if access == "pay-per-view"
        && (input.price.is_none()
            || !matches!(input.purchase_type.as_deref(), Some("rental" | "onetime"))
            || input.available_for.unwrap_or(0) <= 0
            || (input.purchase_type.as_deref() == Some("rental")
                && input.access_duration.unwrap_or(0) <= 0))
    {
        return Err(ApiError::BadRequest(
            "Pay-per-view videos need a price, purchase type, availability window, and rental duration when applicable.",
        ));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO videos \
         (name, name_bn, description, description_bn, short_desc, poster_url, poster_tv_url, thumbnail_url, \
          duration, release_date, access, plan_id, IMDb_rating, content_rating, is_restricted, price, purchase_type, \
          access_duration, discount, available_for, type, status, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'video', 0, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(name)
    .bind(&input.name_bn)
    .bind(&input.description)
    .bind(&input.description_bn)
    .bind(&input.short_desc)
    .bind(&input.poster_url)
    .bind(&input.poster_tv_url)
    .bind(&input.thumbnail_url)
    .bind(&input.duration)
    .bind(&input.release_date)
    .bind(access)
    .bind(input.plan_id)
    .bind(input.imdb_rating)
    .bind(&input.content_rating)
    .bind(input.is_restricted.unwrap_or(false) as i8)
    .bind(input.price)
    .bind(&input.purchase_type)
    .bind(input.access_duration)
    .bind(input.discount)
    .bind(input.available_for)
    .bind(admin.id)
    .bind(admin.id)
    .execute(&mut *tx)
    .await?;
    let vid = res.last_insert_id();

    record_audit(
        &mut tx,
        admin.id,
        "video.draft.created",
        Some("Modules\\Video\\Models\\Video"),
        Some(&vid.to_string()),
        &req_id,
        None,
        Some(json!({ "name": name, "access": access, "status": false })),
        "success",
    )
    .await?;
    let row: VideoRow = sqlx::query_as(&format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id WHERE v.id = ?"
    ))
    .bind(vid)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok((StatusCode::CREATED, Json(json!({ "data": row.to_json() }))))
}

async fn videos_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(video): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    let row: VideoRow = sqlx::query_as(&format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
         WHERE v.id = ? AND v.type = 'video' AND v.deleted_at IS NULL LIMIT 1"
    ))
    .bind(video)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    Ok(Json(json!({ "data": row.to_json() })))
}

async fn videos_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(video): Path<u64>,
    Json(input): Json<VideoInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.update")).await?;
    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let locked: VideoRow = sqlx::query_as(&format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
         WHERE v.id = ? AND v.type = 'video' AND v.deleted_at IS NULL FOR UPDATE"
    ))
    .bind(video)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if locked.status != 0 {
        return Err(ApiError::Conflict(
            "Published videos must be changed through a reviewed content revision.",
        ));
    }
    let rev_status: Option<String> = sqlx::query_scalar(
        "SELECT status FROM admin_content_review_submissions WHERE content_type = 'video' AND content_id = ? ORDER BY revision DESC LIMIT 1",
    )
    .bind(video.to_string())
    .fetch_optional(&mut *tx)
    .await?;
    if matches!(rev_status.as_deref(), Some("in_review" | "approved")) {
        return Err(ApiError::Conflict(
            "This video is locked while it is awaiting review or publication.",
        ));
    }

    let new_name = input.name.unwrap_or(locked.name);
    let new_access = input
        .access
        .or(locked.access)
        .unwrap_or_else(|| "free".to_owned());
    let new_plan_id = input.plan_id.or(locked.plan_id);
    sqlx::query(
        "UPDATE videos SET name = ?, name_bn = ?, description = ?, description_bn = ?, short_desc = ?, \
         poster_url = ?, poster_tv_url = ?, thumbnail_url = ?, duration = ?, access = ?, plan_id = ?, \
         IMDb_rating = ?, content_rating = ?, is_restricted = ?, price = ?, purchase_type = ?, \
         access_duration = ?, discount = ?, available_for = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&new_name)
    .bind(input.name_bn.or(locked.name_bn))
    .bind(input.description.or(locked.description))
    .bind(input.description_bn.or(locked.description_bn))
    .bind(input.short_desc.or(locked.short_desc))
    .bind(input.poster_url.or(locked.poster_url))
    .bind(input.poster_tv_url.or(locked.poster_tv_url))
    .bind(input.thumbnail_url.or(locked.thumbnail_url))
    .bind(input.duration.or(locked.duration))
    .bind(&new_access)
    .bind(new_plan_id)
    .bind(input.imdb_rating.or(locked.imdb_rating))
    .bind(input.content_rating.or(locked.content_rating))
    .bind(
        input
            .is_restricted
            .map(|b| b as i8)
            .unwrap_or(locked.is_restricted),
    )
    .bind(input.price.or(locked.price))
    .bind(input.purchase_type.or(locked.purchase_type))
    .bind(input.access_duration.or(locked.access_duration))
    .bind(input.discount.or(locked.discount))
    .bind(input.available_for.or(locked.available_for))
    .bind(admin.id)
    .bind(video)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "video.draft.updated",
        Some("Modules\\Video\\Models\\Video"),
        Some(&video.to_string()),
        &req_id,
        None,
        Some(json!({ "name": new_name, "access": new_access })),
        "success",
    )
    .await?;
    let updated: VideoRow = sqlx::query_as(&format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id WHERE v.id = ?"
    ))
    .bind(video)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": updated.to_json() })))
}

async fn videos_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(video): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.delete")).await?;
    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let row: Option<(i8, Option<u64>)> = sqlx::query_as(
        "SELECT status, media_asset_id FROM videos WHERE id = ? AND type = 'video' AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(video)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((status, maid)) = row else {
        return Err(ApiError::NotFound);
    };
    if status != 0 {
        return Err(ApiError::Conflict(
            "Published videos cannot be deleted from the draft catalog.",
        ));
    }
    let rev_status: Option<String> = sqlx::query_scalar(
        "SELECT status FROM admin_content_review_submissions WHERE content_type = 'video' AND content_id = ? ORDER BY revision DESC LIMIT 1",
    )
    .bind(video.to_string())
    .fetch_optional(&mut *tx)
    .await?;
    if matches!(rev_status.as_deref(), Some("in_review" | "approved")) {
        return Err(ApiError::Conflict(
            "Videos awaiting review or publication cannot be deleted.",
        ));
    }

    sqlx::query(
        "UPDATE videos SET deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(video)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "video.draft.deleted",
        Some("Modules\\Video\\Models\\Video"),
        Some(&video.to_string()),
        &req_id,
        None,
        Some(json!({ "deleted": true })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(
        json!({ "data": { "deleted": true, "retained_media_asset_id": maid } }),
    ))
}

// ---------------------------------------------------------------------------
// 4. Content Review Workflow
// ---------------------------------------------------------------------------

#[derive(Deserialize)]
struct ReviewQueueQuery {
    status: Option<String>,
    content_type: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct SubmissionRow {
    id: u64,
    content_type: String,
    content_id: String,
    revision: i64,
    status: String,
    submitted_by: Option<u64>,
    review_note: Option<String>,
    snapshot_hash: String,
    submitted_at: Option<NaiveDateTime>,
    reviewed_at: Option<NaiveDateTime>,
    submitter_first: Option<String>,
    submitter_last: Option<String>,
    submitter_email: Option<String>,
}

async fn content_review_queue(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ReviewQueueQuery>,
) -> Result<Json<Value>, ApiError> {
    let status = query.status.as_deref().unwrap_or("in_review");
    let ctype = query.content_type.as_deref().unwrap_or("entertainment");
    if !matches!(status, "in_review" | "approved") || !matches!(ctype, "entertainment" | "video") {
        return Err(ApiError::BadRequest("Invalid review queue filter."));
    }
    let perm = if status == "approved" {
        "content.publish"
    } else {
        "content.review"
    };
    require_admin_permission(&state, &headers, Some(perm)).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM admin_content_review_submissions WHERE content_type = ? AND status = ?",
    )
    .bind(ctype)
    .bind(status)
    .fetch_one(&state.pool)
    .await?;

    let rows: Vec<SubmissionRow> = sqlx::query_as(
        "SELECT s.id, s.content_type, s.content_id, s.revision, s.status, s.submitted_by, s.review_note, \
                s.snapshot_hash, s.submitted_at, s.reviewed_at, \
                u.first_name AS submitter_first, u.last_name AS submitter_last, u.email AS submitter_email \
         FROM admin_content_review_submissions s \
         LEFT JOIN users u ON u.id = s.submitted_by \
         WHERE s.content_type = ? AND s.status = ? \
         ORDER BY s.submitted_at DESC LIMIT ? OFFSET ?",
    )
    .bind(ctype)
    .bind(status)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;
    let items: Vec<Value> = rows
        .into_iter()
        .map(|s| {
            let submitter = s.submitted_by.map(|uid| {
                let full = format!(
                    "{} {}",
                    s.submitter_first.as_deref().unwrap_or(""),
                    s.submitter_last.as_deref().unwrap_or("")
                )
                .trim()
                .to_owned();
                let name = if !full.is_empty() {
                    full
                } else {
                    s.submitter_email.unwrap_or_default()
                };
                json!({ "id": uid, "name": name })
            });
            json!({
                "id": s.id,
                "content_id": s.content_id,
                "revision": s.revision,
                "status": s.status,
                "submitted_by": submitter,
                "submitted_at": fmt_dt(s.submitted_at),
            })
        })
        .collect();

    Ok(Json(json!({
        "data": items,
        "meta": { "current_page": page, "last_page": last_page, "per_page": per_page, "total": total }
    })))
}

#[derive(Deserialize)]
struct SubmitContentInput {
    content_type: Option<String>,
}

async fn content_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(content): Path<String>,
    body: Option<Json<SubmitContentInput>>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.submit")).await?;
    let ctype = body
        .and_then(|b| b.0.content_type)
        .unwrap_or_else(|| "entertainment".to_owned());
    let table = match ctype.as_str() {
        "entertainment" => "entertainments",
        "video" => "videos",
        _ => return Err(ApiError::NotFound),
    };

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let item: Option<(String, Option<String>, i8, Option<String>, Option<u64>)> = sqlx::query_as(
        &format!(
            "SELECT name, type, status, poster_url, media_asset_id FROM {table} WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
        ),
    )
    .bind(&content)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((name, item_type, status, poster_url, media_asset_id)) = item else {
        return Err(ApiError::NotFound);
    };
    if ctype == "video" {
        if item_type.as_deref() != Some("video") {
            return Err(ApiError::NotFound);
        }
        if status != 0 {
            return Err(ApiError::Conflict(
                "Published standalone videos cannot be submitted through the draft workflow.",
            ));
        }
    }

    let latest: Option<(i64, String)> = sqlx::query_as(
        "SELECT revision, status FROM admin_content_review_submissions \
         WHERE content_type = ? AND content_id = ? ORDER BY revision DESC LIMIT 1 FOR UPDATE",
    )
    .bind(&ctype)
    .bind(&content)
    .fetch_optional(&mut *tx)
    .await?;
    if let Some((_, ref lst)) = latest {
        if lst == "in_review" {
            return Err(ApiError::Conflict(
                "This content already has a pending review.",
            ));
        }
    }
    let next_rev = latest.map(|(r, _)| r).unwrap_or(0) + 1;
    let snapshot = json!({
        "name": name,
        "type": item_type,
        "poster_url": poster_url,
        "media_asset_id": media_asset_id,
    });
    let snap_str = snapshot.to_string();
    let snap_hash = hex::encode(Sha256::digest(snap_str.as_bytes()));

    let res = sqlx::query(
        "INSERT INTO admin_content_review_submissions \
         (content_type, content_id, revision, status, submitted_by, snapshot, snapshot_hash, submitted_at, created_at, updated_at) \
         VALUES (?, ?, ?, 'in_review', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&ctype)
    .bind(&content)
    .bind(next_rev)
    .bind(admin.id)
    .bind(&snap_str)
    .bind(&snap_hash)
    .execute(&mut *tx)
    .await?;
    let sub_id = res.last_insert_id();

    record_audit(
        &mut tx,
        admin.id,
        "content.submitted",
        Some("content_review_submission"),
        Some(&sub_id.to_string()),
        &req_id,
        None,
        Some(json!({ "revision": next_rev, "status": "in_review" })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "id": sub_id,
                "content_id": content,
                "revision": next_rev,
                "status": "in_review",
                "note": Value::Null,
                "submitted_at": Utc::now().to_rfc3339(),
                "reviewed_at": Value::Null,
                "content": {
                    "id": content,
                    "name": name,
                    "type": if ctype == "video" { Value::String("Standalone video".to_owned()) } else { json!(item_type) },
                    "poster_url": poster_url,
                    "is_published": status != 0,
                }
            }
        })),
    ))
}

#[derive(Deserialize)]
struct ReviewDecisionInput {
    note: Option<String>,
}

async fn content_approve(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(submission): Path<u64>,
    body: Option<Json<ReviewDecisionInput>>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.approve")).await?;
    let note = body.and_then(|b| b.0.note);
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let sub: SubmissionRow = sqlx::query_as(
        "SELECT id, content_type, content_id, revision, status, submitted_by, review_note, snapshot_hash, submitted_at, reviewed_at, \
                NULL AS submitter_first, NULL AS submitter_last, NULL AS submitter_email \
         FROM admin_content_review_submissions WHERE id = ? FOR UPDATE",
    )
    .bind(submission)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if sub.status != "in_review" {
        return Err(ApiError::Conflict(
            "Only pending submissions can be approved.",
        ));
    }
    if sub.submitted_by == Some(admin.id) {
        return Err(ApiError::Forbidden);
    }

    sqlx::query(
        "UPDATE admin_content_review_submissions \
         SET status = 'approved', reviewed_by = ?, review_note = ?, reviewed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(admin.id)
    .bind(&note)
    .bind(submission)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "content.approved",
        Some("content_review_submission"),
        Some(&submission.to_string()),
        &req_id,
        Some(json!({ "status": "in_review" })),
        Some(json!({ "status": "approved", "revision": sub.revision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({
        "data": {
            "id": sub.id,
            "content_id": sub.content_id,
            "revision": sub.revision,
            "status": "approved",
            "note": note,
            "submitted_at": fmt_dt(sub.submitted_at),
            "reviewed_at": Utc::now().to_rfc3339(),
        }
    })))
}

async fn content_reject(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(submission): Path<u64>,
    Json(input): Json<ReviewDecisionInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.reject")).await?;
    let note = input
        .note
        .as_deref()
        .map(str::trim)
        .filter(|s| s.len() >= 3 && s.len() <= 2000)
        .ok_or(ApiError::BadRequest("note must be 3..=2000 chars."))?;
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let sub: SubmissionRow = sqlx::query_as(
        "SELECT id, content_type, content_id, revision, status, submitted_by, review_note, snapshot_hash, submitted_at, reviewed_at, \
                NULL AS submitter_first, NULL AS submitter_last, NULL AS submitter_email \
         FROM admin_content_review_submissions WHERE id = ? FOR UPDATE",
    )
    .bind(submission)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if sub.status != "in_review" {
        return Err(ApiError::Conflict(
            "Only pending submissions can be rejected.",
        ));
    }
    if sub.submitted_by == Some(admin.id) {
        return Err(ApiError::Forbidden);
    }

    sqlx::query(
        "UPDATE admin_content_review_submissions \
         SET status = 'rejected', reviewed_by = ?, review_note = ?, reviewed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(admin.id)
    .bind(note)
    .bind(submission)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "content.rejected",
        Some("content_review_submission"),
        Some(&submission.to_string()),
        &req_id,
        Some(json!({ "status": "in_review" })),
        Some(json!({ "status": "rejected", "revision": sub.revision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({
        "data": {
            "id": sub.id,
            "content_id": sub.content_id,
            "revision": sub.revision,
            "status": "rejected",
            "note": note,
            "submitted_at": fmt_dt(sub.submitted_at),
            "reviewed_at": Utc::now().to_rfc3339(),
        }
    })))
}

async fn content_publish(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(submission): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.publish")).await?;
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let sub: SubmissionRow = sqlx::query_as(
        "SELECT id, content_type, content_id, revision, status, submitted_by, review_note, snapshot_hash, submitted_at, reviewed_at, \
                NULL AS submitter_first, NULL AS submitter_last, NULL AS submitter_email \
         FROM admin_content_review_submissions WHERE id = ? FOR UPDATE",
    )
    .bind(submission)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if sub.status != "approved" {
        return Err(ApiError::Conflict(
            "Only approved submissions can be published.",
        ));
    }
    let table = match sub.content_type.as_str() {
        "entertainment" => "entertainments",
        "video" => "videos",
        _ => {
            return Err(ApiError::Conflict(
                "This content type cannot be published through this workflow.",
            ))
        }
    };
    sqlx::query(&format!(
        "UPDATE {table} SET status = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?"
    ))
    .bind(&sub.content_id)
    .execute(&mut *tx)
    .await?;

    sqlx::query(
        "UPDATE admin_content_review_submissions SET status = 'published', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(submission)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "content.published",
        Some("content_review_submission"),
        Some(&submission.to_string()),
        &req_id,
        Some(json!({ "status": "approved" })),
        Some(json!({ "status": "published", "revision": sub.revision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({
        "data": {
            "id": sub.id,
            "content_id": sub.content_id,
            "revision": sub.revision,
            "status": "published",
            "note": sub.review_note,
            "submitted_at": fmt_dt(sub.submitted_at),
            "reviewed_at": fmt_dt(sub.reviewed_at),
        }
    })))
}

// ---------------------------------------------------------------------------
// 5. Content Licensing
// ---------------------------------------------------------------------------

fn content_table(content_type: &str) -> Option<&'static str> {
    match content_type {
        "entertainment" => Some("entertainments"),
        "episode" => Some("episodes"),
        "video" => Some("videos"),
        _ => None,
    }
}

async fn ensure_content_exists(
    pool: &sqlx::MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<&'static str, ApiError> {
    if content_id.is_empty() || content_id.len() > 64 {
        return Err(ApiError::NotFound);
    }
    let table = content_table(content_type).ok_or(ApiError::NotFound)?;
    let exists: i64 = sqlx::query_scalar(&format!(
        "SELECT COUNT(*) FROM {table} WHERE id = ? AND deleted_at IS NULL"
    ))
    .bind(content_id)
    .fetch_one(pool)
    .await?;
    if exists == 0 {
        return Err(ApiError::NotFound);
    }
    Ok(table)
}

async fn license_payload(
    pool: &sqlx::MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Value, ApiError> {
    let win: Option<(Option<NaiveDateTime>, Option<NaiveDateTime>)> = sqlx::query_as(
        "SELECT starts_at, ends_at FROM content_license_windows WHERE content_type = ? AND content_id = ? LIMIT 1",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_optional(pool)
    .await?;
    let countries: Vec<String> = sqlx::query_scalar(
        "SELECT country_code FROM content_license_territories WHERE content_type = ? AND content_id = ? ORDER BY country_code ASC",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_all(pool)
    .await?;

    Ok(json!({
        "starts_at": fmt_dt(win.as_ref().and_then(|w| w.0)),
        "ends_at": fmt_dt(win.as_ref().and_then(|w| w.1)),
        "allowed_country_codes": countries,
    }))
}

async fn license_window_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((content_type, content_id)): Path<(String, String)>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    ensure_content_exists(&state.pool, &content_type, &content_id).await?;
    let payload = license_payload(&state.pool, &content_type, &content_id).await?;
    Ok(Json(json!({ "data": payload })))
}

#[derive(Deserialize)]
struct LicenseWindowInput {
    starts_at: Option<Option<String>>,
    ends_at: Option<Option<String>>,
    allowed_country_codes: Option<Vec<String>>,
}

async fn license_window_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((content_type, content_id)): Path<(String, String)>,
    Json(input): Json<LicenseWindowInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    let _ = ensure_content_exists(&state.pool, &content_type, &content_id).await?;

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let existing: Option<(u64, Option<NaiveDateTime>, Option<NaiveDateTime>)> = sqlx::query_as(
        "SELECT id, starts_at, ends_at FROM content_license_windows WHERE content_type = ? AND content_id = ? FOR UPDATE",
    )
    .bind(&content_type)
    .bind(&content_id)
    .fetch_optional(&mut *tx)
    .await?;

    let starts_at: Option<NaiveDateTime> = match input.starts_at {
        Some(Some(ref s)) => Some(
            DateTime::parse_from_rfc3339(s)
                .map(|d| d.naive_utc())
                .or_else(|_| NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S"))
                .map_err(|_| ApiError::BadRequest("Invalid starts_at date."))?,
        ),
        Some(None) => None,
        None => existing.as_ref().and_then(|e| e.1),
    };
    let ends_at: Option<NaiveDateTime> = match input.ends_at {
        Some(Some(ref s)) => Some(
            DateTime::parse_from_rfc3339(s)
                .map(|d| d.naive_utc())
                .or_else(|_| NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S"))
                .map_err(|_| ApiError::BadRequest("Invalid ends_at date."))?,
        ),
        Some(None) => None,
        None => existing.as_ref().and_then(|e| e.2),
    };

    if let (Some(s), Some(e)) = (starts_at, ends_at) {
        if e <= s {
            return Err(ApiError::BadRequest(
                "The licensing window end must be later than its start.",
            ));
        }
    }

    if starts_at.is_none() && ends_at.is_none() {
        sqlx::query(
            "DELETE FROM content_license_windows WHERE content_type = ? AND content_id = ?",
        )
        .bind(&content_type)
        .bind(&content_id)
        .execute(&mut *tx)
        .await?;
    } else if let Some((wid, _, _)) = existing {
        sqlx::query(
            "UPDATE content_license_windows SET starts_at = ?, ends_at = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(starts_at)
        .bind(ends_at)
        .bind(admin.id)
        .bind(wid)
        .execute(&mut *tx)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO content_license_windows (content_type, content_id, starts_at, ends_at, created_by, updated_by, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(&content_type)
        .bind(&content_id)
        .bind(starts_at)
        .bind(ends_at)
        .bind(admin.id)
        .bind(admin.id)
        .execute(&mut *tx)
        .await?;
    }

    if let Some(ref codes) = input.allowed_country_codes {
        sqlx::query(
            "DELETE FROM content_license_territories WHERE content_type = ? AND content_id = ?",
        )
        .bind(&content_type)
        .bind(&content_id)
        .execute(&mut *tx)
        .await?;
        for raw_code in codes {
            let code = raw_code.trim().to_uppercase();
            if code.len() != 2 || !code.bytes().all(|b| b.is_ascii_uppercase()) {
                return Err(ApiError::BadRequest("Invalid country code."));
            }
            sqlx::query(
                "INSERT INTO content_license_territories (content_type, content_id, country_code, created_by, updated_by, created_at, updated_at) \
                 VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            )
            .bind(&content_type)
            .bind(&content_id)
            .bind(&code)
            .bind(admin.id)
            .bind(admin.id)
            .execute(&mut *tx)
            .await?;
        }
    }

    record_audit(
        &mut tx,
        admin.id,
        "content.license_window.updated",
        Some("content_license_window"),
        Some(&content_id),
        &req_id,
        None,
        Some(json!({ "starts_at": fmt_dt(starts_at), "ends_at": fmt_dt(ends_at) })),
        "success",
    )
    .await?;
    tx.commit().await?;

    let payload = license_payload(&state.pool, &content_type, &content_id).await?;
    Ok(Json(json!({ "data": payload })))
}

// ---------------------------------------------------------------------------
// 6. Content Rights Contracts
// ---------------------------------------------------------------------------

#[derive(Deserialize)]
struct ContractsQuery {
    content_type: Option<String>,
    content_id: Option<String>,
    expiring_days: Option<i64>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct ContractRow {
    id: u64,
    content_type: String,
    content_id: String,
    licensor: String,
    contract_reference: String,
    rights_start_date: Option<NaiveDate>,
    rights_end_date: Option<NaiveDate>,
    territory_codes: String,
    document_path: Option<String>,
    status: String,
    notes: Option<String>,
    created_at: Option<NaiveDateTime>,
}

impl ContractRow {
    fn to_json(&self) -> Value {
        let territories: Value = serde_json::from_str(&self.territory_codes).unwrap_or(json!([]));
        json!({
            "id": self.id,
            "content_type": self.content_type,
            "content_id": self.content_id,
            "licensor": self.licensor,
            "contract_reference": self.contract_reference,
            "rights_start_date": fmt_date(self.rights_start_date),
            "rights_end_date": fmt_date(self.rights_end_date),
            "territory_codes": territories,
            "document_attached": self.document_path.as_ref().is_some_and(|s| !s.is_empty()),
            "status": self.status,
            "notes": self.notes,
            "created_at": fmt_dt(self.created_at),
        })
    }
}

async fn contracts_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ContractsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 50);

    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM content_rights_contracts WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, content_type, content_id, licensor, contract_reference, rights_start_date, \
                rights_end_date, territory_codes, document_path, status, notes, created_at \
         FROM content_rights_contracts WHERE 1=1",
    );

    if let Some(ref ct) = query.content_type {
        count_qb.push(" AND content_type = ").push_bind(ct);
        data_qb.push(" AND content_type = ").push_bind(ct);
    }
    if let Some(ref cid) = query.content_id {
        count_qb.push(" AND content_id = ").push_bind(cid);
        data_qb.push(" AND content_id = ").push_bind(cid);
    }
    if let Some(days) = query.expiring_days {
        count_qb
            .push(" AND status = 'active' AND rights_end_date IS NOT NULL AND rights_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ")
            .push_bind(days)
            .push(" DAY)");
        data_qb
            .push(" AND status = 'active' AND rights_end_date IS NOT NULL AND rights_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ")
            .push_bind(days)
            .push(" DAY)");
    }
    data_qb
        .push(" ORDER BY rights_end_date ASC, id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<ContractRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(Json(json!({
        "data": rows.into_iter().map(|r| r.to_json()).collect::<Vec<_>>(),
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

#[derive(Deserialize)]
struct ContractInput {
    content_type: String,
    content_id: String,
    licensor: String,
    contract_reference: String,
    rights_start_date: Option<String>,
    rights_end_date: Option<String>,
    territory_codes: Vec<String>,
    notes: Option<String>,
}

async fn contracts_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<ContractInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    ensure_content_exists(&state.pool, &input.content_type, &input.content_id).await?;
    if input.territory_codes.is_empty() {
        return Err(ApiError::BadRequest("territory_codes cannot be empty."));
    }
    if let (Some(ref s), Some(ref e)) = (&input.rights_start_date, &input.rights_end_date) {
        if e < s {
            return Err(ApiError::BadRequest(
                "The rights end date must be on or after the start date.",
            ));
        }
    }
    let terr_json =
        serde_json::to_string(&input.territory_codes).unwrap_or_else(|_| "[]".to_owned());
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO content_rights_contracts \
         (content_type, content_id, licensor, contract_reference, rights_start_date, rights_end_date, territory_codes, notes, status, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&input.content_type)
    .bind(&input.content_id)
    .bind(&input.licensor)
    .bind(&input.contract_reference)
    .bind(&input.rights_start_date)
    .bind(&input.rights_end_date)
    .bind(&terr_json)
    .bind(&input.notes)
    .bind(admin.id)
    .bind(admin.id)
    .execute(&mut *tx)
    .await?;
    let id = res.last_insert_id();

    let row: ContractRow = sqlx::query_as(
        "SELECT id, content_type, content_id, licensor, contract_reference, rights_start_date, \
                rights_end_date, territory_codes, document_path, status, notes, created_at \
         FROM content_rights_contracts WHERE id = ?",
    )
    .bind(id)
    .fetch_one(&mut *tx)
    .await?;
    let payload = row.to_json();
    record_audit(
        &mut tx,
        admin.id,
        "content.rights_contract.created",
        Some("content_rights_contract"),
        Some(&id.to_string()),
        &req_id,
        None,
        Some(payload.clone()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok((StatusCode::CREATED, Json(json!({ "data": payload }))))
}

async fn contracts_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(contract): Path<u64>,
    Json(input): Json<ContractInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    ensure_content_exists(&state.pool, &input.content_type, &input.content_id).await?;
    if input.territory_codes.is_empty() {
        return Err(ApiError::BadRequest("territory_codes cannot be empty."));
    }
    let terr_json =
        serde_json::to_string(&input.territory_codes).unwrap_or_else(|_| "[]".to_owned());
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let before_row: ContractRow = sqlx::query_as(
        "SELECT id, content_type, content_id, licensor, contract_reference, rights_start_date, \
                rights_end_date, territory_codes, document_path, status, notes, created_at \
         FROM content_rights_contracts WHERE id = ? FOR UPDATE",
    )
    .bind(contract)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    sqlx::query(
        "UPDATE content_rights_contracts \
         SET content_type = ?, content_id = ?, licensor = ?, contract_reference = ?, \
             rights_start_date = ?, rights_end_date = ?, territory_codes = ?, notes = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&input.content_type)
    .bind(&input.content_id)
    .bind(&input.licensor)
    .bind(&input.contract_reference)
    .bind(&input.rights_start_date)
    .bind(&input.rights_end_date)
    .bind(&terr_json)
    .bind(&input.notes)
    .bind(admin.id)
    .bind(contract)
    .execute(&mut *tx)
    .await?;

    let after_row: ContractRow = sqlx::query_as(
        "SELECT id, content_type, content_id, licensor, contract_reference, rights_start_date, \
                rights_end_date, territory_codes, document_path, status, notes, created_at \
         FROM content_rights_contracts WHERE id = ?",
    )
    .bind(contract)
    .fetch_one(&mut *tx)
    .await?;
    let after_json = after_row.to_json();
    record_audit(
        &mut tx,
        admin.id,
        "content.rights_contract.updated",
        Some("content_rights_contract"),
        Some(&contract.to_string()),
        &req_id,
        Some(before_row.to_json()),
        Some(after_json.clone()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": after_json })))
}

async fn contracts_upload_document(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(contract): Path<u64>,
    mut multipart: Multipart,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    let old_path: Option<Option<String>> = sqlx::query_scalar(
        "SELECT document_path FROM content_rights_contracts WHERE id = ? LIMIT 1",
    )
    .bind(contract)
    .fetch_optional(&state.pool)
    .await?;
    let Some(old_doc) = old_path else {
        return Err(ApiError::NotFound);
    };

    let mut doc_bytes: Option<Vec<u8>> = None;
    let mut ext = "pdf".to_owned();
    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        if field.name() == Some("document") {
            let fname = field.file_name().unwrap_or("contract.pdf").to_owned();
            ext = FsPath::new(&fname)
                .extension()
                .and_then(|e| e.to_str())
                .unwrap_or("pdf")
                .to_lowercase();
            let bytes = field
                .bytes()
                .await
                .map_err(|_| ApiError::BadRequest("Failed to read document."))?;
            if bytes.len() > 25600 * 1024 {
                return Err(ApiError::BadRequest("Document exceeds 25MB limit."));
            }
            doc_bytes = Some(bytes.to_vec());
        }
    }
    if !matches!(ext.as_str(), "pdf" | "doc" | "docx") {
        return Err(ApiError::BadRequest("Unsupported document extension."));
    }
    let Some(bytes) = doc_bytes else {
        return Err(ApiError::BadRequest("document is required."));
    };

    let rel = format!("content-rights-contracts/{}.{ext}", Uuid::new_v4());
    let dest = storage_root("private").join(&rel);
    if let Some(parent) = dest.parent() {
        tokio::fs::create_dir_all(parent)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to store document."))?;
    }
    tokio::fs::write(&dest, &bytes)
        .await
        .map_err(|_| ApiError::BadRequest("Unable to write document."))?;

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    sqlx::query(
        "UPDATE content_rights_contracts SET document_path = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(&rel)
    .bind(admin.id)
    .bind(contract)
    .execute(&mut *tx)
    .await?;
    record_audit(
        &mut tx,
        admin.id,
        "content.rights_contract.document_uploaded",
        Some("content_rights_contract"),
        Some(&contract.to_string()),
        &req_id,
        Some(json!({ "document_attached": old_doc.is_some() })),
        Some(json!({ "document_attached": true })),
        "success",
    )
    .await?;
    tx.commit().await?;

    if let Some(old) = old_doc {
        let _ = tokio::fs::remove_file(storage_root("private").join(old)).await;
    }

    Ok(Json(
        json!({ "data": { "id": contract, "document_attached": true } }),
    ))
}

async fn contracts_download_document(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(contract): Path<u64>,
) -> Result<Response, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.view")).await?;
    let doc_path: Option<Option<String>> = sqlx::query_scalar(
        "SELECT document_path FROM content_rights_contracts WHERE id = ? LIMIT 1",
    )
    .bind(contract)
    .fetch_optional(&state.pool)
    .await?;
    let Some(Some(rel)) = doc_path else {
        return Err(ApiError::NotFound);
    };
    let full = storage_root("private").join(&rel);
    let Ok(bytes) = tokio::fs::read(&full).await else {
        return Err(ApiError::NotFound);
    };
    let ext = FsPath::new(&rel)
        .extension()
        .and_then(|e| e.to_str())
        .unwrap_or("pdf");
    let disp = format!("attachment; filename=\"rights-contract-{contract}.{ext}\"");

    let req_id = request_id_from_headers(&headers);
    let mut conn = state.pool.acquire().await?;
    let _ = record_audit(
        &mut conn,
        admin.id,
        "content.rights_contract.document_viewed",
        Some("content_rights_contract"),
        Some(&contract.to_string()),
        &req_id,
        None,
        Some(json!({ "document_downloaded": true })),
        "success",
    )
    .await;

    Ok((StatusCode::OK, [(header::CONTENT_DISPOSITION, disp)], bytes).into_response())
}

// ---------------------------------------------------------------------------
// 7. Live TV Operations
// ---------------------------------------------------------------------------

#[derive(FromRow)]
struct LiveChannelRow {
    id: u64,
    name: String,
    name_bn: Option<String>,
    status: i8,
    category_id: Option<u64>,
    poster_url: Option<String>,
    stream_configured: i64,
    schedule_count: i64,
}

async fn livetv_channels(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.livetv.view")).await?;
    let rows: Vec<LiveChannelRow> = sqlx::query_as(
        "SELECT c.id, c.name, c.name_bn, c.status, c.category_id, c.poster_url, \
                EXISTS(SELECT 1 FROM tv_channel_stream_content_mappings m WHERE m.tv_channel_id = c.id AND (m.server_url IS NOT NULL OR m.embedded IS NOT NULL)) AS stream_configured, \
                (SELECT COUNT(*) FROM live_tv_program_schedules s WHERE s.channel_id = CAST(c.id AS CHAR) AND s.ends_at >= UTC_TIMESTAMP()) AS schedule_count \
         FROM live_tv_channel c WHERE c.deleted_at IS NULL ORDER BY c.name ASC",
    )
    .fetch_all(&state.pool)
    .await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|c| {
            json!({
                "id": c.id.to_string(),
                "name": c.name,
                "name_bn": c.name_bn,
                "status": c.status != 0,
                "category_id": c.category_id,
                "poster_url": c.poster_url,
                "stream_configured": c.stream_configured != 0,
                "schedule_count": c.schedule_count,
            })
        })
        .collect();

    Ok(Json(json!({ "data": items })))
}

#[derive(Deserialize)]
struct SchedulesQuery {
    channel_id: Option<String>,
    from: Option<String>,
    to: Option<String>,
    status: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct ScheduleRow {
    id: u64,
    channel_id: String,
    channel_name: Option<String>,
    title: String,
    title_bn: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    program_type: String,
    status: String,
    starts_at: NaiveDateTime,
    ends_at: NaiveDateTime,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

impl ScheduleRow {
    fn to_json(&self) -> Value {
        json!({
            "id": self.id,
            "channel_id": self.channel_id,
            "channel_name": self.channel_name,
            "title": self.title,
            "title_bn": self.title_bn,
            "description": self.description,
            "description_bn": self.description_bn,
            "program_type": self.program_type,
            "status": self.status,
            "starts_at": fmt_dt(Some(self.starts_at)),
            "ends_at": fmt_dt(Some(self.ends_at)),
            "created_at": fmt_dt(self.created_at),
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}

async fn livetv_schedules(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<SchedulesQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.livetv.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 50);

    let mut count_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT COUNT(*) FROM live_tv_program_schedules s \
         JOIN live_tv_channel c ON c.id = s.channel_id WHERE c.deleted_at IS NULL",
    );
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT s.id, s.channel_id, c.name AS channel_name, s.title, s.title_bn, s.description, \
                s.description_bn, s.program_type, s.status, s.starts_at, s.ends_at, s.created_at, s.updated_at \
         FROM live_tv_program_schedules s \
         JOIN live_tv_channel c ON c.id = s.channel_id WHERE c.deleted_at IS NULL",
    );

    if let Some(ref cid) = query.channel_id {
        count_qb.push(" AND s.channel_id = ").push_bind(cid);
        data_qb.push(" AND s.channel_id = ").push_bind(cid);
    }
    if let Some(ref f) = query.from {
        count_qb.push(" AND s.ends_at >= ").push_bind(f);
        data_qb.push(" AND s.ends_at >= ").push_bind(f);
    }
    if let Some(ref t) = query.to {
        count_qb.push(" AND s.starts_at <= ").push_bind(t);
        data_qb.push(" AND s.starts_at <= ").push_bind(t);
    }
    if let Some(ref st) = query.status {
        count_qb.push(" AND s.status = ").push_bind(st);
        data_qb.push(" AND s.status = ").push_bind(st);
    }

    data_qb
        .push(" ORDER BY s.starts_at ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<ScheduleRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(Json(json!({
        "data": rows.into_iter().map(|r| r.to_json()).collect::<Vec<_>>(),
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

#[derive(Deserialize)]
struct ScheduleInput {
    channel_id: String,
    title: String,
    title_bn: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    program_type: String,
    starts_at: String,
    ends_at: String,
}

fn parse_dt(s: &str) -> Result<NaiveDateTime, ApiError> {
    DateTime::parse_from_rfc3339(s)
        .map(|d| d.naive_utc())
        .or_else(|_| NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S"))
        .map_err(|_| ApiError::BadRequest("Invalid datetime format."))
}

async fn livetv_create_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<ScheduleInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.livetv.schedule.manage"))
            .await?;
    if !matches!(
        input.program_type.as_str(),
        "program" | "prayer" | "news" | "event" | "break"
    ) {
        return Err(ApiError::BadRequest("Invalid program_type."));
    }
    let starts = parse_dt(&input.starts_at)?;
    let ends = parse_dt(&input.ends_at)?;
    if ends <= starts || (ends - starts).num_seconds() > 86400 {
        return Err(ApiError::BadRequest(
            "An EPG entry must have ends_at > starts_at and cannot exceed 24 hours.",
        ));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let ch_exists: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM live_tv_channel WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(&input.channel_id)
    .fetch_optional(&mut *tx)
    .await?;
    if ch_exists.is_none() {
        return Err(ApiError::NotFound);
    }

    let overlap: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM live_tv_program_schedules \
         WHERE channel_id = ? AND status != 'cancelled' AND starts_at < ? AND ends_at > ?",
    )
    .bind(&input.channel_id)
    .bind(ends)
    .bind(starts)
    .fetch_one(&mut *tx)
    .await?;
    if overlap > 0 {
        return Err(ApiError::BadRequest(
            "This channel already has a scheduled program during that time.",
        ));
    }

    let res = sqlx::query(
        "INSERT INTO live_tv_program_schedules \
         (channel_id, title, title_bn, description, description_bn, program_type, starts_at, ends_at, status, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'scheduled', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&input.channel_id)
    .bind(&input.title)
    .bind(&input.title_bn)
    .bind(&input.description)
    .bind(&input.description_bn)
    .bind(&input.program_type)
    .bind(starts)
    .bind(ends)
    .bind(admin.id)
    .bind(admin.id)
    .execute(&mut *tx)
    .await?;
    let id = res.last_insert_id();

    let row: ScheduleRow = sqlx::query_as(
        "SELECT id, channel_id, NULL AS channel_name, title, title_bn, description, description_bn, program_type, status, starts_at, ends_at, created_at, updated_at \
         FROM live_tv_program_schedules WHERE id = ?",
    )
    .bind(id)
    .fetch_one(&mut *tx)
    .await?;
    record_audit(
        &mut tx,
        admin.id,
        "livetv.schedule.created",
        Some("live_tv_program_schedule"),
        Some(&id.to_string()),
        &req_id,
        None,
        Some(row.to_json()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok((StatusCode::CREATED, Json(json!({ "data": row.to_json() }))))
}

async fn livetv_update_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(schedule): Path<u64>,
    Json(input): Json<ScheduleInput>,
) -> Result<Json<Value>, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.livetv.schedule.manage"))
            .await?;
    if !matches!(
        input.program_type.as_str(),
        "program" | "prayer" | "news" | "event" | "break"
    ) {
        return Err(ApiError::BadRequest("Invalid program_type."));
    }
    let starts = parse_dt(&input.starts_at)?;
    let ends = parse_dt(&input.ends_at)?;
    if ends <= starts || (ends - starts).num_seconds() > 86400 {
        return Err(ApiError::BadRequest(
            "An EPG entry must have ends_at > starts_at and cannot exceed 24 hours.",
        ));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let before: ScheduleRow = sqlx::query_as(
        "SELECT id, channel_id, NULL AS channel_name, title, title_bn, description, description_bn, program_type, status, starts_at, ends_at, created_at, updated_at \
         FROM live_tv_program_schedules WHERE id = ? FOR UPDATE",
    )
    .bind(schedule)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if !matches!(before.status.as_str(), "scheduled" | "live") {
        return Err(ApiError::Conflict(
            "Completed or cancelled EPG entries are immutable.",
        ));
    }

    let overlap: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM live_tv_program_schedules \
         WHERE channel_id = ? AND status != 'cancelled' AND id != ? AND starts_at < ? AND ends_at > ?",
    )
    .bind(&input.channel_id)
    .bind(schedule)
    .bind(ends)
    .bind(starts)
    .fetch_one(&mut *tx)
    .await?;
    if overlap > 0 {
        return Err(ApiError::BadRequest(
            "This channel already has a scheduled program during that time.",
        ));
    }

    sqlx::query(
        "UPDATE live_tv_program_schedules \
         SET channel_id = ?, title = ?, title_bn = ?, description = ?, description_bn = ?, \
             program_type = ?, starts_at = ?, ends_at = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&input.channel_id)
    .bind(&input.title)
    .bind(&input.title_bn)
    .bind(&input.description)
    .bind(&input.description_bn)
    .bind(&input.program_type)
    .bind(starts)
    .bind(ends)
    .bind(admin.id)
    .bind(schedule)
    .execute(&mut *tx)
    .await?;

    let after: ScheduleRow = sqlx::query_as(
        "SELECT id, channel_id, NULL AS channel_name, title, title_bn, description, description_bn, program_type, status, starts_at, ends_at, created_at, updated_at \
         FROM live_tv_program_schedules WHERE id = ?",
    )
    .bind(schedule)
    .fetch_one(&mut *tx)
    .await?;
    record_audit(
        &mut tx,
        admin.id,
        "livetv.schedule.updated",
        Some("live_tv_program_schedule"),
        Some(&schedule.to_string()),
        &req_id,
        Some(before.to_json()),
        Some(after.to_json()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": after.to_json() })))
}

#[derive(Deserialize)]
struct TransitionScheduleInput {
    status: String,
    reason: Option<String>,
}

async fn livetv_transition_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(schedule): Path<u64>,
    Json(input): Json<TransitionScheduleInput>,
) -> Result<Json<Value>, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.livetv.schedule.manage"))
            .await?;
    if !matches!(input.status.as_str(), "live" | "completed" | "cancelled") {
        return Err(ApiError::BadRequest("Invalid schedule status."));
    }
    if input.status == "cancelled" && input.reason.as_deref().map(str::trim).unwrap_or("").len() < 5
    {
        return Err(ApiError::BadRequest("Provide a cancellation reason."));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let current_status: Option<String> =
        sqlx::query_scalar("SELECT status FROM live_tv_program_schedules WHERE id = ? FOR UPDATE")
            .bind(schedule)
            .fetch_optional(&mut *tx)
            .await?;
    let Some(curr) = current_status else {
        return Err(ApiError::NotFound);
    };
    let allowed = match curr.as_str() {
        "scheduled" => matches!(input.status.as_str(), "live" | "cancelled"),
        "live" => matches!(input.status.as_str(), "completed" | "cancelled"),
        _ => false,
    };
    if !allowed {
        return Err(ApiError::Conflict(
            "That program status transition is not allowed.",
        ));
    }

    sqlx::query(
        "UPDATE live_tv_program_schedules SET status = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(&input.status)
    .bind(admin.id)
    .bind(schedule)
    .execute(&mut *tx)
    .await?;

    let after: ScheduleRow = sqlx::query_as(
        "SELECT id, channel_id, NULL AS channel_name, title, title_bn, description, description_bn, program_type, status, starts_at, ends_at, created_at, updated_at \
         FROM live_tv_program_schedules WHERE id = ?",
    )
    .bind(schedule)
    .fetch_one(&mut *tx)
    .await?;
    record_audit(
        &mut tx,
        admin.id,
        "livetv.schedule.status_changed",
        Some("live_tv_program_schedule"),
        Some(&schedule.to_string()),
        &req_id,
        Some(json!({ "status": curr })),
        Some(json!({ "status": input.status, "reason": input.reason })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": after.to_json() })))
}

#[derive(Deserialize)]
struct UpdateChannelStatusInput {
    status: bool,
    reason: String,
}

async fn livetv_update_channel_status(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(channel): Path<String>,
    Json(input): Json<UpdateChannelStatusInput>,
) -> Result<Json<Value>, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.livetv.takedown")).await?;
    if input.reason.trim().len() < 8 || input.reason.len() > 500 {
        return Err(ApiError::BadRequest("reason must be 8..=500 chars."));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let before: Option<i8> = sqlx::query_scalar(
        "SELECT status FROM live_tv_channel WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(&channel)
    .fetch_optional(&mut *tx)
    .await?;
    let Some(prev) = before else {
        return Err(ApiError::NotFound);
    };

    sqlx::query(
        "UPDATE live_tv_channel SET status = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(input.status as i8)
    .bind(admin.id)
    .bind(&channel)
    .execute(&mut *tx)
    .await?;

    let action = if input.status {
        "livetv.channel.restored"
    } else {
        "livetv.channel.emergency_takedown"
    };
    record_audit(
        &mut tx,
        admin.id,
        action,
        Some("Modules\\LiveTV\\Models\\LiveTvChannel"),
        Some(&channel),
        &req_id,
        Some(json!({ "status": prev != 0 })),
        Some(json!({ "status": input.status, "reason": input.reason })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(Json(
        json!({ "data": { "id": channel, "status": input.status } }),
    ))
}
