use std::{
    collections::{HashMap, HashSet},
    path::{Path as FsPath, PathBuf},
};

use chrono::{DateTime, NaiveDateTime, Utc};
use hmac::{Hmac, Mac};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::MySqlPool;
use tokio::io::AsyncWriteExt;
use uuid::Uuid;

use crate::{
    shared::{has_permission, pagination_bounds},
    ApiError,
};

use super::{
    models::{
        app_url, bunny_enabled, bunny_env, bunny_signed_cdn_url, fmt_dt, sign_preview_url,
        ArchivedQuery, ArtworkUploadData, AttachContentInput, BeginUploadInput, BlurHashQuery,
        BunnyWebhookHeaders, ChunkUploadData, ContentOptionsQuery, ContractDocumentData,
        ContractDownloadOutput, ContractInput, ContractsQuery, DestroyAssetInput,
        LicenseWindowInput, MediaAssetRow, MediaAssetsQuery, PreviewFileOutput,
        ProcessingJobsQuery, ReviewDecisionInput, ReviewQualityInput, ReviewQueueQuery,
        ScheduleInput, SchedulesQuery, ServiceOutcome, SignedQuery, SubmitContentInput,
        TrackUploadData, TransitionScheduleInput, UpdateAssetInput, UpdateChannelStatusInput,
        VideoInput, VideosIndexQuery,
    },
    repository,
};

type HmacSha256 = Hmac<Sha256>;

pub const MAX_UPLOAD_BYTES: u64 = 10 * 1024 * 1024 * 1024;
const CHUNK_SIZE_BYTES: u64 = 8 * 1024 * 1024;

// ---------------------------------------------------------------------------
// Internal helpers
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
    pool: &MySqlPool,
    asset_id: u64,
    provider_video_id: &str,
    event_timestamp: Option<&str>,
) -> Result<(), ApiError> {
    repository::mark_bunny_sync_attempted(pool, asset_id).await?;

    let (http_status, remote) = bunny_fetch_video(provider_video_id).await?;
    if http_status == 404 {
        repository::mark_bunny_asset_missing(pool, asset_id).await?;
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

    repository::update_bunny_asset_sync(
        pool,
        asset_id,
        mapped,
        &metadata.to_string(),
        new_status,
        ready,
        failure,
        rendition_path.as_deref(),
        job_status,
        progress,
    )
    .await?;
    Ok(())
}

async fn load_asset(pool: &MySqlPool, asset_id: u64) -> Result<MediaAssetRow, ApiError> {
    repository::find_active_asset(pool, asset_id)
        .await?
        .ok_or(ApiError::NotFound)
}

async fn version_chain_ids(pool: &MySqlPool, asset_id: u64) -> Result<Vec<u64>, ApiError> {
    let mut ids = Vec::new();
    let mut seen = HashSet::new();
    let mut cursor: Option<u64> = Some(asset_id);
    while let Some(cid) = cursor {
        if !seen.insert(cid) || ids.len() >= 100 {
            break;
        }
        ids.push(cid);
        let parent = repository::find_replaces_asset_id(pool, cid).await?;
        cursor = parent.flatten();
    }
    let mut frontier = ids.clone();
    while !frontier.is_empty() && ids.len() < 100 {
        let children = repository::find_child_asset_ids(pool, &frontier).await?;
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

async fn inspect_asset_readiness(pool: &MySqlPool, asset: &MediaAssetRow) -> Value {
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
    let track_paths = repository::find_track_paths(pool, asset.id)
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

fn content_table(content_type: &str) -> Option<&'static str> {
    match content_type {
        "entertainment" => Some("entertainments"),
        "episode" => Some("episodes"),
        "video" => Some("videos"),
        _ => None,
    }
}

async fn ensure_content_exists(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<&'static str, ApiError> {
    if content_id.is_empty() || content_id.len() > 64 {
        return Err(ApiError::NotFound);
    }
    let table = content_table(content_type).ok_or(ApiError::NotFound)?;
    let exists = repository::count_content_row(pool, table, content_id).await?;
    if exists == 0 {
        return Err(ApiError::NotFound);
    }
    Ok(table)
}

async fn license_payload(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Value, ApiError> {
    let win = repository::find_license_window(pool, content_type, content_id).await?;
    let countries = repository::find_license_territories(pool, content_type, content_id).await?;

    Ok(json!({
        "starts_at": fmt_dt(win.as_ref().and_then(|w| w.0)),
        "ends_at": fmt_dt(win.as_ref().and_then(|w| w.1)),
        "allowed_country_codes": countries,
    }))
}

fn parse_dt(s: &str) -> Result<NaiveDateTime, ApiError> {
    DateTime::parse_from_rfc3339(s)
        .map(|d| d.naive_utc())
        .or_else(|_| NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S"))
        .map_err(|_| ApiError::BadRequest("Invalid datetime format."))
}

// ---------------------------------------------------------------------------
// 1. Bunny Stream Webhook & Image BlurHash
// ---------------------------------------------------------------------------

pub async fn bunny_stream_webhook(
    pool: &MySqlPool,
    hdrs: &BunnyWebhookHeaders,
    body: &[u8],
) -> Result<ServiceOutcome<Value>, ApiError> {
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
        return Ok(ServiceOutcome::StatusJson {
            status_code: 503,
            body: json!({ "message": "Bunny webhook verification is not configured." }),
        });
    }

    if hdrs.signature_version.as_deref() != Some("v1")
        || hdrs.signature_algorithm.as_deref() != Some("hmac-sha256")
    {
        return Err(ApiError::Unauthorized);
    }

    let sig = hdrs.signature.to_lowercase();
    if sig.len() != 64 || !sig.bytes().all(|b| b.is_ascii_hexdigit()) {
        return Err(ApiError::Unauthorized);
    }
    let mut mac =
        HmacSha256::new_from_slice(secret.as_bytes()).map_err(|_| ApiError::Unauthorized)?;
    mac.update(body);
    let expected = hex::encode(mac.finalize().into_bytes());
    if !constant_time_eq(expected.as_bytes(), sig.as_bytes()) {
        return Err(ApiError::Unauthorized);
    }

    let event: Value = serde_json::from_slice(body)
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
    let ins =
        repository::insert_bunny_webhook_event(pool, &event_id, &video_guid, provider_ts).await;

    if let Err(sqlx::Error::Database(db_err)) = ins {
        if db_err.code().as_deref() == Some("23000") {
            return Ok(ServiceOutcome::Ok(
                json!({ "received": true, "duplicate": true }),
            ));
        }
        return Err(ApiError::Database(sqlx::Error::Database(db_err)));
    } else if let Err(e) = ins {
        return Err(ApiError::Database(e));
    }

    let asset_id = repository::find_bunny_asset_id(pool, &lib_id, &video_guid).await?;

    let Some(aid) = asset_id else {
        repository::update_bunny_webhook_outcome(pool, &event_id, "unmatched").await?;
        return Ok(ServiceOutcome::Ok(
            json!({ "received": true, "matched": false }),
        ));
    };

    if sync_bunny_asset(pool, aid, &video_guid, provider_ts)
        .await
        .is_err()
    {
        repository::update_bunny_webhook_outcome(pool, &event_id, "retry").await?;
        return Ok(ServiceOutcome::StatusJson {
            status_code: 503,
            body: json!({ "received": true, "synchronization": "pending" }),
        });
    }

    repository::update_bunny_webhook_outcome(pool, &event_id, "synchronized").await?;
    Ok(ServiceOutcome::Ok(json!({ "received": true })))
}

pub async fn image_blurhash(query: &BlurHashQuery) -> (u16, Value) {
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
        return (
            404,
            json!({ "message": "Only public storage images are supported." }),
        );
    };
    if rel.is_empty() || rel.contains('\0') || rel.split('/').any(|seg| seg == "." || seg == "..") {
        return (404, json!({ "message": "Invalid image path." }));
    }
    let full_path = storage_root("public").join(rel);
    let Ok(meta) = tokio::fs::metadata(&full_path).await else {
        return (404, json!({ "message": "Image not found." }));
    };
    if !meta.is_file() || meta.len() > 30 * 1024 * 1024 {
        return (404, json!({ "message": "Image not found." }));
    }

    // Image decoding + BlurHash encoding requires image/blurhash crates not present in Cargo.toml.
    (
        422,
        json!({ "message": "Could not create image placeholder." }),
    )
}

// ---------------------------------------------------------------------------
// 2. Media Administration
// ---------------------------------------------------------------------------

pub async fn media_overview(pool: &MySqlPool) -> Result<Value, ApiError> {
    let assets_avail = repository::table_exists(pool, "media_assets").await;
    let jobs_avail = repository::table_exists(pool, "media_processing_jobs").await;

    let mut asset_counts = HashMap::new();
    let mut total_assets = None;
    let mut awaiting_qr = None;
    let mut archived_assets = None;
    let mut total_bytes = None;
    let mut storage_by_cat = Value::Null;
    let mut recent_uploads = Value::Null;

    if assets_avail {
        for (st, c) in repository::count_assets_by_status(pool).await? {
            asset_counts.insert(st, c);
        }
        total_assets = Some(repository::count_total_assets(pool).await?);
        awaiting_qr = Some(
            repository::count_awaiting_quality_review(pool)
                .await
                .unwrap_or(0),
        );
        archived_assets = Some(repository::count_archived_assets(pool).await?);
        total_bytes = Some(repository::sum_active_asset_bytes(pool).await?);

        let mut cat_map = serde_json::Map::new();
        for (cat, bytes) in repository::sum_asset_bytes_by_category(pool).await? {
            if let Some(c) = cat {
                cat_map.insert(c, json!(bytes));
            }
        }
        storage_by_cat = Value::Object(cat_map);

        let recents = repository::find_recent_uploads(pool).await?;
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
        for (st, c) in repository::count_jobs_by_status(pool).await? {
            job_counts.insert(st, c);
        }
        let fails = repository::find_recent_failures(pool).await?;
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

    let pub_videos = repository::count_published_videos(pool).await.unwrap_or(0);
    let pub_ent = repository::count_published_entertainments(pool)
        .await
        .unwrap_or(0);
    let pending_reviews = repository::count_pending_reviews(pool).await.unwrap_or(0);

    Ok(json!({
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
    }))
}

pub async fn media_storage(pool: &MySqlPool) -> Result<Value, ApiError> {
    let total_bytes = repository::sum_active_asset_bytes(pool).await?;
    let groups = repository::find_storage_groups(pool).await?;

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

    let largest = repository::find_largest_assets(pool).await?;
    let unattached = repository::count_unattached_assets(pool).await?;
    let incomplete = repository::count_incomplete_uploads(pool).await?;

    Ok(json!({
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
    }))
}

pub async fn media_assets_index(
    pool: &MySqlPool,
    admin_id: u64,
    query: &MediaAssetsQuery,
) -> Result<Value, ApiError> {
    let can_preview = has_permission(pool, admin_id, "media.preview").await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let (total, rows) = repository::list_media_assets(pool, query, per_page, offset).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(json!({
        "data": rows.into_iter().map(|r| r.to_payload(can_preview)).collect::<Vec<_>>(),
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

pub async fn media_archived(pool: &MySqlPool, query: &ArchivedQuery) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let (total, rows) = repository::list_archived_assets(pool, query, per_page, offset).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(json!({
        "data": rows.into_iter().map(|r| r.to_payload(false)).collect::<Vec<_>>(),
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

pub async fn media_content_options(
    pool: &MySqlPool,
    query: &ContentOptionsQuery,
) -> Result<Value, ApiError> {
    let term = query.search.as_deref().unwrap_or("").trim();
    if term.len() < 2 || term.len() > 120 {
        return Err(ApiError::BadRequest("search must be 2..=120 chars."));
    }
    let like = format!("%{term}%");
    let mut results = Vec::new();

    for content_type in ["entertainment", "episode", "video"] {
        let rows = repository::search_content_options(pool, content_type, &like).await?;
        for (id, title, status) in rows {
            results.push(json!({
                "id": id,
                "title": title,
                "type": content_type,
                "status": if status != 0 { "published" } else { "draft" },
            }));
        }
    }

    Ok(json!({ "data": results }))
}

pub async fn media_provider_status(pool: &MySqlPool) -> Result<Value, ApiError> {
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

    let last_sync = repository::find_last_bunny_sync(pool).await.unwrap_or(None);

    let last_wh = if repository::table_exists(pool, "media_provider_webhook_events").await {
        repository::find_last_bunny_webhook(pool)
            .await
            .unwrap_or(None)
    } else {
        None
    };

    Ok(json!({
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
    }))
}

pub async fn media_processing_jobs(
    pool: &MySqlPool,
    query: &ProcessingJobsQuery,
) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let (total, rows) = repository::list_processing_jobs(pool, query, per_page, offset).await?;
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

    Ok(json!({
        "data": items,
        "meta": { "current_page": page, "last_page": last_page, "per_page": per_page, "total": total }
    }))
}

pub fn media_drm_config() -> Value {
    let provider = std::env::var("MEDIA_DRM_PROVIDER").unwrap_or_else(|_| "none".to_owned());
    let license_url = std::env::var("MEDIA_DRM_LICENSE_URL").unwrap_or_default();
    let secret = std::env::var("MEDIA_DRM_SECRET").unwrap_or_default();
    json!({
        "data": {
            "provider": provider,
            "license_server_configured": !license_url.trim().is_empty(),
            "key_material_configured": !secret.trim().is_empty(),
        }
    })
}

pub async fn media_asset_show(
    pool: &MySqlPool,
    admin_id: u64,
    asset: u64,
) -> Result<Value, ApiError> {
    let can_view = has_permission(pool, admin_id, "media.view").await?;
    let can_preview = has_permission(pool, admin_id, "media.preview").await?;
    if !can_view && !can_preview {
        return Err(ApiError::Forbidden);
    }
    let row = load_asset(pool, asset).await?;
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
    Ok(json!({ "data": payload }))
}

pub async fn media_asset_update(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
    input: UpdateAssetInput,
) -> Result<Value, ApiError> {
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

    let mut tx = pool.begin().await?;
    let current = repository::lock_active_asset(&mut tx, asset)
        .await?
        .ok_or(ApiError::NotFound)?;

    let new_dn = input.display_name.or(current.display_name);
    let new_desc = match input.description {
        Some(v) => v,
        None => current.description,
    };
    let new_cat = input.category.or(current.category);

    repository::update_asset_metadata(&mut tx, asset, &new_dn, &new_desc, &new_cat).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.asset.updated",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        req_id,
        None,
        Some(json!({ "display_name": new_dn, "category": new_cat })),
        "success",
    )
    .await?;
    tx.commit().await?;

    let updated = load_asset(pool, asset).await?;
    Ok(json!({ "data": updated.to_payload(false) }))
}

pub async fn media_asset_destroy(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
    input: Option<DestroyAssetInput>,
) -> Result<Value, ApiError> {
    let reason = input.and_then(|b| b.reason);

    let mut tx = pool.begin().await?;
    let current = repository::lock_active_asset(&mut tx, asset)
        .await?
        .ok_or(ApiError::NotFound)?;

    if !matches!(current.status.as_str(), "ready" | "failed" | "uploaded") {
        return Err(ApiError::Conflict("Processing media cannot be removed."));
    }
    let pub_used = repository::count_published_content_using_asset(&mut tx, asset).await?;
    if pub_used > 0 {
        return Err(ApiError::Conflict(
            "This asset is required by published content. Detach it through the content review workflow before archiving.",
        ));
    }

    repository::archive_asset(&mut tx, asset, admin_id, &reason).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.asset.archived",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        req_id,
        Some(json!({ "status": current.status })),
        Some(json!({ "archived": true, "reason": reason })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": { "archived": true } }))
}

pub async fn media_asset_preview(
    pool: &MySqlPool,
    asset: u64,
) -> Result<ServiceOutcome<Value>, ApiError> {
    let row = load_asset(pool, asset).await?;
    let proc_provider = row.processing_provider.as_deref().unwrap_or("local");

    if proc_provider == "bunny" {
        if !matches!(row.status.as_str(), "processing" | "ready") {
            return Err(ApiError::Conflict("No provider preview is available."));
        }
        let host = bunny_env("BUNNY_STREAM_CDN_HOSTNAME");
        let key = bunny_env("BUNNY_STREAM_TOKEN_AUTH_KEY");
        let Some(guid) = row.provider_video_id.as_deref() else {
            return Ok(ServiceOutcome::StatusJson {
                status_code: 503,
                body: json!({ "message": "A protected preview could not be authorized." }),
            });
        };
        if host.is_empty() || key.is_empty() {
            return Ok(ServiceOutcome::StatusJson {
                status_code: 503,
                body: json!({ "message": "A protected preview could not be authorized." }),
            });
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
        return Ok(ServiceOutcome::Ok(json!({
            "data": {
                "manifest_url": manifest["manifest_url"],
                "poster_url": thumb["url"],
            },
            "expires_in_seconds": manifest["expires_in_seconds"],
        })));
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
    Ok(ServiceOutcome::Ok(
        json!({ "data": Value::Object(urls), "expires_in_seconds": 120 }),
    ))
}

pub async fn media_asset_preview_file(
    pool: &MySqlPool,
    asset: u64,
    file: &str,
    sig_q: &SignedQuery,
) -> Result<PreviewFileOutput, ApiError> {
    let expires = sig_q.expires.unwrap_or(0);
    let sig = sig_q.signature.as_deref().unwrap_or("");
    if !verify_signed_preview(asset, file, expires, sig) {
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
    let ext = FsPath::new(file)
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

    let row = load_asset(pool, asset).await?;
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
    let full = root.join(file);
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
        let parent = FsPath::new(file)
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
        return Ok(PreviewFileOutput::Playlist(out_lines.join("\n")));
    }

    let bytes = tokio::fs::read(&canon_full)
        .await
        .map_err(|_| ApiError::NotFound)?;
    Ok(PreviewFileOutput::Bytes(bytes))
}

pub async fn media_asset_versions(pool: &MySqlPool, asset: u64) -> Result<Value, ApiError> {
    if !repository::asset_id_exists(pool, asset).await? {
        return Err(ApiError::NotFound);
    }

    let ids = version_chain_ids(pool, asset).await?;
    let rows = repository::list_asset_versions(pool, &ids).await?;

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

    Ok(json!({ "data": items }))
}

pub async fn media_asset_quality(pool: &MySqlPool, asset: u64) -> Result<Value, ApiError> {
    let row = load_asset(pool, asset).await?;
    let readiness = inspect_asset_readiness(pool, &row).await;
    Ok(json!({
        "data": {
            "asset_id": row.id,
            "status": row.status,
            "ready": readiness["ready"],
            "checks": readiness["checks"],
        }
    }))
}

pub async fn activate_or_rollback_version(
    pool: &MySqlPool,
    req_id: &str,
    admin_id: u64,
    context_id: u64,
    target_id: u64,
    action: &str,
) -> Result<Value, ApiError> {
    let ids = version_chain_ids(pool, context_id).await?;
    if !ids.contains(&target_id) {
        return Err(ApiError::NotFound);
    }
    let target = load_asset(pool, target_id).await?;
    if target.status != "ready" || target.quality_status.as_deref() != Some("approved") {
        return Err(ApiError::Conflict(
            "Only a ready, quality-approved version can be activated.",
        ));
    }
    let readiness = inspect_asset_readiness(pool, &target).await;
    if readiness["ready"].as_bool() != Some(true) {
        return Err(ApiError::Conflict(
            "The selected version failed technical readiness checks.",
        ));
    }

    let mut tx = pool.begin().await?;
    let mut updated_content = 0i64;

    for table in ["entertainments", "episodes", "videos"] {
        let rows = repository::lock_content_for_asset_ids(&mut tx, table, &ids).await?;
        if rows.iter().any(|(_, st, _)| *st != 0) {
            return Err(ApiError::Conflict(
                "Published titles require the content review and publication workflow before activating a different source version.",
            ));
        }
        for (cid, _, maid) in rows {
            if maid != Some(target_id) {
                repository::update_content_media_asset(&mut tx, table, cid, target_id).await?;
                updated_content += 1;
            }
        }
    }

    repository::set_active_version_in_chain(&mut tx, &ids, target_id).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        action,
        Some("App\\Models\\MediaAsset"),
        Some(&target_id.to_string()),
        req_id,
        None,
        Some(json!({ "active_version": target_id, "draft_content_updated": updated_content })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
        "data": { "active_version_id": target_id, "draft_content_updated": updated_content }
    }))
}

pub async fn media_asset_refresh_provider(pool: &MySqlPool, asset: u64) -> Result<Value, ApiError> {
    let row = load_asset(pool, asset).await?;
    if row.processing_provider.as_deref() != Some("bunny") {
        return Err(ApiError::BadRequest(
            "This media asset is not managed by Bunny Stream.",
        ));
    }
    let guid = row
        .provider_video_id
        .as_deref()
        .ok_or(ApiError::BadRequest("Missing Bunny provider_video_id"))?;
    sync_bunny_asset(pool, asset, guid, None).await?;
    let updated = load_asset(pool, asset).await?;
    Ok(json!({ "data": updated.to_payload(false) }))
}

pub async fn media_asset_review_quality(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
    input: &ReviewQualityInput,
) -> Result<Value, ApiError> {
    let decision = match input.decision.as_str() {
        "approve" => "approved",
        "reject" => "rejected",
        "reprocess" => "reprocessing_required",
        _ => return Err(ApiError::BadRequest("Invalid quality review decision.")),
    };
    if input.notes.trim().len() < 3 || input.notes.len() > 2000 {
        return Err(ApiError::BadRequest("notes must be 3..=2000 chars."));
    }

    let mut tx = pool.begin().await?;
    let locked = repository::lock_active_asset(&mut tx, asset)
        .await?
        .ok_or(ApiError::NotFound)?;

    if locked.status != "ready" {
        return Err(ApiError::Conflict(
            "Quality decisions require a ready asset.",
        ));
    }
    if locked.uploaded_by == Some(admin_id) {
        return Err(ApiError::Conflict(
            "A different administrator must perform the quality review.",
        ));
    }
    if input.decision == "approve" {
        let r = inspect_asset_readiness(pool, &locked).await;
        if r["ready"].as_bool() != Some(true) {
            return Err(ApiError::Conflict(
                "Technical validation must pass before manual approval.",
            ));
        }
    }

    repository::update_asset_quality_review(&mut tx, asset, decision, &input.notes, admin_id)
        .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.quality.reviewed",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        req_id,
        Some(json!({ "quality_status": locked.quality_status })),
        Some(json!({ "quality_status": decision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": { "asset_id": asset, "quality_status": decision } }))
}

pub async fn media_asset_restore(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
) -> Result<Value, ApiError> {
    let row = repository::find_any_asset(pool, asset)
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

    let mut tx = pool.begin().await?;
    repository::restore_archived_asset(&mut tx, asset).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.asset.restored",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        req_id,
        Some(json!({ "archived": true })),
        Some(json!({ "archived": false })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": { "id": asset, "restored": true, "published": false } }))
}

pub async fn media_asset_retry(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
) -> Result<ServiceOutcome<Value>, ApiError> {
    let row = load_asset(pool, asset).await?;
    if row.processing_provider.as_deref() == Some("bunny") {
        return Ok(ServiceOutcome::StatusJson {
            status_code: 501,
            body: json!({
                "message": "Bunny Stream owns this processing job. Refresh provider status or complete the provider-side recovery workflow instead of queueing a local transcode."
            }),
        });
    }

    let mut tx = pool.begin().await?;
    let locked = repository::lock_active_asset(&mut tx, asset)
        .await?
        .ok_or(ApiError::NotFound)?;

    if !matches!(locked.status.as_str(), "failed" | "ready") {
        return Err(ApiError::Conflict(
            "Only failed processing on an idle asset can be retried.",
        ));
    }

    let prev_job = repository::lock_latest_transcode_job(&mut tx, asset).await?;
    let Some((_, prev_status, max_attempts)) = prev_job else {
        return Err(ApiError::NotFound);
    };
    if prev_status != "failed" {
        return Err(ApiError::Conflict(
            "The latest processing attempt is not failed.",
        ));
    }
    let attempts_used = repository::sum_transcode_attempts(&mut tx, asset).await?;
    if attempts_used >= max_attempts as i64 {
        return Err(ApiError::Conflict(
            "Media job retry limit has been reached.",
        ));
    }
    let retry_num = repository::count_transcode_jobs(&mut tx, asset).await?;
    let idem_key = hex::encode(Sha256::digest(
        format!("transcode:{asset}:retry:{retry_num}").as_bytes(),
    ));

    let job_id =
        repository::insert_queued_transcode_job(&mut tx, asset, max_attempts, &idem_key).await?;

    let preserve = locked.status == "ready"
        && locked
            .rendition_path
            .as_ref()
            .is_some_and(|s| !s.is_empty());
    if !preserve {
        repository::requeue_asset(&mut tx, asset).await?;
    }

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.transcode.retry_requested",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        req_id,
        Some(json!({ "status": locked.status })),
        Some(json!({ "job_id": job_id, "preserving_active_rendition": preserve })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(ServiceOutcome::Ok(json!({
        "data": { "job_id": job_id, "status": "queued", "queue_available": true }
    })))
}

pub async fn media_asset_add_track(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
    data: TrackUploadData,
) -> Result<ServiceOutcome<Value>, ApiError> {
    let row = load_asset(pool, asset).await?;

    if !matches!(data.kind.as_str(), "subtitle" | "audio") {
        return Err(ApiError::BadRequest("Invalid track kind."));
    }
    let perm = if data.kind == "subtitle" {
        "media.subtitles.manage"
    } else {
        "media.audio.manage"
    };
    if !has_permission(pool, admin_id, perm).await? {
        return Err(ApiError::Forbidden);
    }
    if row.processing_provider.as_deref() == Some("bunny") {
        return Ok(ServiceOutcome::StatusJson {
            status_code: 501,
            body: json!({
                "message": "Track upload to Bunny Stream is not supported by the current provider adapter. No local-only track was created."
            }),
        });
    }
    if data.language.len() < 2 || data.language.len() > 12 {
        return Err(ApiError::BadRequest("Invalid language code."));
    }
    let Some(bytes) = data.file_bytes else {
        return Err(ApiError::BadRequest("Track file is required."));
    };
    if !matches!(row.status.as_str(), "uploaded" | "ready" | "failed") {
        return Err(ApiError::Conflict(
            "Wait for current media processing to finish before changing tracks.",
        ));
    }

    let safe_name = FsPath::new(&data.file_name)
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

    let mut tx = pool.begin().await?;
    let dup =
        repository::count_duplicate_track(&mut tx, asset, &data.kind, &data.language, &data.role)
            .await?;
    if dup > 0 {
        let _ = tokio::fs::remove_file(&dest).await;
        return Err(ApiError::Conflict(
            "This track role and language already exists.",
        ));
    }
    let count = repository::count_tracks_by_kind(&mut tx, asset, &data.kind).await?;
    if count >= 8 {
        let _ = tokio::fs::remove_file(&dest).await;
        return Err(ApiError::BadRequest(
            "The maximum number of tracks for this type has been reached.",
        ));
    }

    if data.is_default {
        repository::clear_default_tracks(&mut tx, asset, &data.kind).await?;
    }

    let dn = data.display_name.unwrap_or_else(|| {
        FsPath::new(&safe_name)
            .file_stem()
            .and_then(|s| s.to_str())
            .unwrap_or(&safe_name)
            .to_owned()
    });
    let track_id = repository::insert_media_track(
        &mut tx,
        asset,
        admin_id,
        &data.kind,
        &data.language,
        &dn,
        &data.role,
        data.is_default,
        data.is_forced,
        data.is_accessibility,
        data.is_original,
        data.is_dubbed,
        data.sort_order,
        &safe_name,
        &rel_path,
        &data.mime_type,
        bytes.len() as i64,
    )
    .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.track.added",
        Some("App\\Models\\MediaAssetTrack"),
        Some(&track_id.to_string()),
        req_id,
        None,
        Some(json!({ "media_asset_id": asset, "kind": data.kind, "language": data.language })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(ServiceOutcome::Ok(json!({
        "data": {
            "id": track_id,
            "kind": data.kind,
            "language": data.language,
            "display_name": dn,
            "original_name": safe_name,
            "mime_type": data.mime_type,
            "size_bytes": bytes.len(),
            "is_default": data.is_default,
            "is_forced": data.is_forced,
            "is_accessibility": data.is_accessibility,
            "is_original": data.is_original,
            "is_dubbed": data.is_dubbed,
            "sort_order": data.sort_order,
            "processing_queue": "not_required",
        }
    })))
}

pub async fn media_asset_delete_track(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
    track: u64,
) -> Result<ServiceOutcome<Value>, ApiError> {
    let row = load_asset(pool, asset).await?;
    let Some((kind, language, role)) =
        repository::find_track_for_delete(pool, track, asset).await?
    else {
        return Err(ApiError::NotFound);
    };
    let perm = if kind == "subtitle" {
        "media.subtitles.manage"
    } else {
        "media.audio.manage"
    };
    if !has_permission(pool, admin_id, perm).await? {
        return Err(ApiError::Forbidden);
    }
    if row.processing_provider.as_deref() == Some("bunny") {
        return Ok(ServiceOutcome::StatusJson {
            status_code: 501,
            body: json!({
                "message": "Track removal from Bunny Stream is not supported by the current provider adapter."
            }),
        });
    }

    let mut tx = pool.begin().await?;
    repository::delete_track(&mut tx, track, asset).await?;
    repository::record_audit(
        &mut tx,
        admin_id,
        "media.track.removed",
        Some("App\\Models\\MediaAssetTrack"),
        Some(&track.to_string()),
        req_id,
        Some(json!({ "media_asset_id": asset, "kind": kind, "language": language, "role": role })),
        None,
        "success",
    )
    .await?;
    tx.commit().await?;

    let was_ready =
        row.status == "ready" && row.rendition_path.as_ref().is_some_and(|s| !s.is_empty());
    Ok(ServiceOutcome::Ok(json!({
        "data": {
            "deleted": true,
            "active_rendition_preserved": was_ready,
            "processing_queue": "not_required",
        }
    })))
}

pub async fn media_asset_attach_content(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    asset: u64,
    input: &AttachContentInput,
) -> Result<Value, ApiError> {
    if !has_permission(pool, admin_id, "content.update").await? {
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

    let mut tx = pool.begin().await?;
    let Some(ast) = repository::lock_asset_status(&mut tx, asset).await? else {
        return Err(ApiError::NotFound);
    };
    if !matches!(ast.as_str(), "queued" | "processing" | "ready" | "failed") {
        return Err(ApiError::Conflict(
            "Asset cannot be attached in its current state.",
        ));
    }

    let Some((c_status, before_maid)) =
        repository::lock_content_status_and_asset(&mut tx, table, &input.content_id).await?
    else {
        return Err(ApiError::NotFound);
    };
    if c_status != 0 {
        return Err(ApiError::Conflict(
            "Published content must use the reviewed replacement workflow.",
        ));
    }

    repository::attach_asset_to_content(&mut tx, table, asset, &input.content_id).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.asset.attached",
        Some("App\\Models\\MediaAsset"),
        Some(&asset.to_string()),
        req_id,
        Some(json!({ "content_type": ctype, "content_id": input.content_id, "media_asset_id": before_maid })),
        Some(json!({ "content_type": ctype, "content_id": input.content_id, "media_asset_id": asset })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
        "data": { "media_asset_id": asset, "content_type": ctype, "content_id": input.content_id }
    }))
}

pub async fn media_cancel_processing_job(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    job: u64,
) -> Result<ServiceOutcome<Value>, ApiError> {
    let mut tx = pool.begin().await?;
    let Some((asset_id, j_status, provider)) =
        repository::lock_processing_job_for_cancel(&mut tx, job).await?
    else {
        return Err(ApiError::NotFound);
    };
    if provider.as_deref() == Some("bunny") {
        return Ok(ServiceOutcome::StatusJson {
            status_code: 501,
            body: json!({
                "message": "Bunny Stream processing cannot be cancelled from this application. The provider continues encoding independently."
            }),
        });
    }
    if !matches!(j_status.as_str(), "queued" | "processing") {
        return Err(ApiError::Conflict(
            "Only active processing jobs can be cancelled.",
        ));
    }

    repository::cancel_processing_job_row(&mut tx, job, asset_id).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "media.processing.cancelled",
        Some("App\\Models\\MediaProcessingJob"),
        Some(&job.to_string()),
        req_id,
        Some(json!({ "status": j_status })),
        Some(json!({ "status": "cancelled" })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(ServiceOutcome::Ok(
        json!({ "data": { "id": job, "status": "cancelled" } }),
    ))
}

// ---------------------------------------------------------------------------
// Chunked Uploads
// ---------------------------------------------------------------------------

pub async fn media_begin_upload(
    pool: &MySqlPool,
    admin_id: u64,
    input: BeginUploadInput,
) -> Result<(u16, Value), ApiError> {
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
        if !has_permission(pool, admin_id, "media.update").await? {
            return Err(ApiError::Forbidden);
        }
        let prev = load_asset(pool, rep_id).await?;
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
        let sess = repository::find_upload_session(pool, sid, admin_id)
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
            200,
            json!({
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
            }),
        ));
    }

    let sid = Uuid::new_v4().to_string();
    let expected_sha = input.sha256.map(|s| s.to_lowercase());
    let expires_at = repository::create_upload_session(
        pool,
        &sid,
        admin_id,
        &clean_name,
        &display_name,
        &category,
        input.size_bytes as i64,
        CHUNK_SIZE_BYTES as i64,
        chunk_count as i64,
        &expected_sha,
        input.replaces_asset_id,
    )
    .await?;

    Ok((
        201,
        json!({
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
        }),
    ))
}

pub async fn media_cancel_upload(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    session: &str,
) -> Result<Value, ApiError> {
    let mut tx = pool.begin().await?;
    let Some((st, _provider)) =
        repository::lock_upload_session_for_cancel(&mut tx, session, admin_id).await?
    else {
        return Err(ApiError::NotFound);
    };
    if !matches!(st.as_str(), "cancelled" | "expired") {
        if !matches!(st.as_str(), "uploading" | "assembling") {
            return Err(ApiError::Conflict("Completed uploads cannot be cancelled."));
        }
        repository::mark_upload_session_cancelled(&mut tx, session).await?;
        repository::record_audit(
            &mut tx,
            admin_id,
            "media.upload.cancelled",
            Some("App\\Models\\MediaUploadSession"),
            Some(session),
            req_id,
            Some(json!({ "status": st })),
            Some(json!({ "status": "cancelled" })),
            "success",
        )
        .await?;
    }
    tx.commit().await?;

    let dir = storage_root("private").join("media/uploads").join(session);
    let _ = tokio::fs::remove_dir_all(&dir).await;

    Ok(json!({ "data": { "id": session, "cancelled": true } }))
}

pub async fn media_upload_chunk(
    pool: &MySqlPool,
    admin_id: u64,
    session_id: &str,
    index: u64,
    data: ChunkUploadData,
) -> Result<(u16, Value), ApiError> {
    let bytes = data
        .chunk_bytes
        .ok_or(ApiError::BadRequest("chunk is required."))?;
    let actual_sha = hex::encode(Sha256::digest(&bytes));
    if let Some(ref expected) = data.chunk_sha {
        if !constant_time_eq(expected.as_bytes(), actual_sha.as_bytes()) {
            return Err(ApiError::BadRequest("Chunk checksum verification failed."));
        }
    }

    let mut tx = pool.begin().await?;
    let sess = repository::lock_active_upload_session(&mut tx, session_id, admin_id)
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
    repository::update_upload_chunk_checksums(
        &mut tx,
        &sess.id,
        &Value::Object(checksums).to_string(),
    )
    .await?;
    tx.commit().await?;

    Ok((
        if created { 201 } else { 200 },
        json!({ "data": { "index": index, "sha256": actual_sha, "received": true } }),
    ))
}

pub async fn media_complete_upload(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    session_id: &str,
) -> Result<ServiceOutcome<Value>, ApiError> {
    let mut tx = pool.begin().await?;
    let sess = repository::lock_upload_session_for_complete(&mut tx, session_id, admin_id)
        .await?
        .ok_or(ApiError::NotFound)?;

    if sess.status != "uploading" || sess.expires_at < Utc::now().naive_utc() {
        return Err(ApiError::Conflict("Upload session is no longer active."));
    }
    repository::set_upload_session_status_tx(&mut tx, session_id, "assembling").await?;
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
            repository::set_upload_session_status(pool, session_id, "uploading").await?;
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

    if let Some(existing_id) = repository::find_duplicate_asset_by_sha256(pool, &sha).await? {
        let _ = tokio::fs::remove_file(&source_abs).await;
        let _ = tokio::fs::remove_dir_all(&upload_dir).await;
        repository::set_upload_session_status(pool, session_id, "duplicate").await?;
        return Ok(ServiceOutcome::StatusJson {
            status_code: 409,
            body: json!({
                "data": {
                    "upload_complete": false,
                    "duplicate": true,
                    "existing_asset_id": existing_id,
                    "message": "This exact source file is already in the media library.",
                }
            }),
        });
    }

    let mut tx2 = pool.begin().await?;
    let prev_version: i64 = if let Some(rep_id) = sess.replaces_asset_id {
        repository::lock_asset_version_for_replace(&mut tx2, rep_id)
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
    let asset_id = repository::insert_uploaded_media_asset(
        &mut tx2,
        sess.replaces_asset_id,
        version,
        is_active,
        &sess.category,
        &sess.display_name,
        admin_id,
        &sess.original_name,
        &source_rel,
        &ext,
        total_written,
        &sha,
    )
    .await?;

    let idem = hex::encode(Sha256::digest(
        format!("transcode:{asset_id}:v{version}").as_bytes(),
    ));
    repository::insert_initial_transcode_job(&mut tx2, asset_id, &idem).await?;
    repository::set_upload_session_status_tx(&mut tx2, session_id, "completed").await?;

    repository::record_audit(
        &mut tx2,
        admin_id,
        "media.upload.completed",
        Some("App\\Models\\MediaAsset"),
        Some(&asset_id.to_string()),
        req_id,
        None,
        Some(json!({ "version": version, "size_bytes": total_written })),
        "success",
    )
    .await?;
    tx2.commit().await?;

    let _ = tokio::fs::remove_dir_all(&upload_dir).await;
    let created = load_asset(pool, asset_id).await?;
    let mut payload = created.to_payload(false);
    if let Some(m) = payload.as_object_mut() {
        m.insert("upload_complete".to_owned(), json!(true));
        m.insert("processing_queue".to_owned(), json!("queued"));
    }
    Ok(ServiceOutcome::Ok(json!({ "data": payload })))
}

// ---------------------------------------------------------------------------
// 3. Video Catalog
// ---------------------------------------------------------------------------

pub async fn videos_upload_artwork(
    pool: &MySqlPool,
    admin_id: u64,
    data: ArtworkUploadData,
) -> Result<Value, ApiError> {
    let can_create = has_permission(pool, admin_id, "content.create").await?;
    let can_update = has_permission(pool, admin_id, "content.update").await?;
    if !can_create && !can_update {
        return Err(ApiError::Forbidden);
    }

    if !matches!(data.ext.as_str(), "jpg" | "jpeg" | "png" | "webp") {
        return Err(ApiError::BadRequest("Unsupported artwork image format."));
    }
    let Some(bytes) = data.img_bytes else {
        return Err(ApiError::BadRequest("image is required."));
    };
    let rel = format!("video-artwork/{}.{ext}", Uuid::new_v4(), ext = data.ext);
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
    Ok(json!({ "data": { "url": url } }))
}

pub async fn videos_index(pool: &MySqlPool, query: &VideosIndexQuery) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let (total, rows) = repository::list_videos(pool, query, per_page, offset).await?;
    let plans = repository::list_active_plans(pool).await?;

    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;
    Ok(json!({
        "data": rows.into_iter().map(|r| r.to_json()).collect::<Vec<_>>(),
        "plans": plans.into_iter().map(|(id, name, level)| json!({ "id": id, "name": name, "level": level })).collect::<Vec<_>>(),
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

pub async fn videos_store(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    input: &VideoInput,
) -> Result<Value, ApiError> {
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

    let mut tx = pool.begin().await?;
    let vid = repository::insert_video(&mut tx, name, access, input, admin_id).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "video.draft.created",
        Some("Modules\\Video\\Models\\Video"),
        Some(&vid.to_string()),
        req_id,
        None,
        Some(json!({ "name": name, "access": access, "status": false })),
        "success",
    )
    .await?;
    let row = repository::find_video_by_id_tx(&mut tx, vid).await?;
    tx.commit().await?;

    Ok(json!({ "data": row.to_json() }))
}

pub async fn videos_show(pool: &MySqlPool, video: u64) -> Result<Value, ApiError> {
    let row = repository::find_video_by_id(pool, video)
        .await?
        .ok_or(ApiError::NotFound)?;
    Ok(json!({ "data": row.to_json() }))
}

pub async fn videos_update(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    video: u64,
    input: VideoInput,
) -> Result<Value, ApiError> {
    let mut tx = pool.begin().await?;
    let locked = repository::lock_video_for_update(&mut tx, video)
        .await?
        .ok_or(ApiError::NotFound)?;

    if locked.status != 0 {
        return Err(ApiError::Conflict(
            "Published videos must be changed through a reviewed content revision.",
        ));
    }
    let rev_status =
        repository::find_latest_review_status(&mut tx, "video", &video.to_string()).await?;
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
    repository::update_video_row(
        &mut tx,
        video,
        &new_name,
        &input.name_bn.or(locked.name_bn),
        &input.description.or(locked.description),
        &input.description_bn.or(locked.description_bn),
        &input.short_desc.or(locked.short_desc),
        &input.poster_url.or(locked.poster_url),
        &input.poster_tv_url.or(locked.poster_tv_url),
        &input.thumbnail_url.or(locked.thumbnail_url),
        &input.duration.or(locked.duration),
        &new_access,
        new_plan_id,
        input.imdb_rating.or(locked.imdb_rating),
        &input.content_rating.or(locked.content_rating),
        input
            .is_restricted
            .map(|b| b as i8)
            .unwrap_or(locked.is_restricted),
        input.price.or(locked.price),
        &input.purchase_type.or(locked.purchase_type),
        input.access_duration.or(locked.access_duration),
        input.discount.or(locked.discount),
        input.available_for.or(locked.available_for),
        admin_id,
    )
    .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "video.draft.updated",
        Some("Modules\\Video\\Models\\Video"),
        Some(&video.to_string()),
        req_id,
        None,
        Some(json!({ "name": new_name, "access": new_access })),
        "success",
    )
    .await?;
    let updated = repository::find_video_by_id_tx(&mut tx, video).await?;
    tx.commit().await?;

    Ok(json!({ "data": updated.to_json() }))
}

pub async fn videos_destroy(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    video: u64,
) -> Result<Value, ApiError> {
    let mut tx = pool.begin().await?;
    let Some((status, maid)) = repository::lock_video_status_for_delete(&mut tx, video).await?
    else {
        return Err(ApiError::NotFound);
    };
    if status != 0 {
        return Err(ApiError::Conflict(
            "Published videos cannot be deleted from the draft catalog.",
        ));
    }
    let rev_status =
        repository::find_latest_review_status(&mut tx, "video", &video.to_string()).await?;
    if matches!(rev_status.as_deref(), Some("in_review" | "approved")) {
        return Err(ApiError::Conflict(
            "Videos awaiting review or publication cannot be deleted.",
        ));
    }

    repository::soft_delete_video(&mut tx, video).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "video.draft.deleted",
        Some("Modules\\Video\\Models\\Video"),
        Some(&video.to_string()),
        req_id,
        None,
        Some(json!({ "deleted": true })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": { "deleted": true, "retained_media_asset_id": maid } }))
}

// ---------------------------------------------------------------------------
// 4. Content Review Workflow
// ---------------------------------------------------------------------------

pub async fn content_review_queue(
    pool: &MySqlPool,
    query: &ReviewQueueQuery,
) -> Result<Value, ApiError> {
    let status = query.status.as_deref().unwrap_or("in_review");
    let ctype = query.content_type.as_deref().unwrap_or("entertainment");
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let total = repository::count_review_submissions(pool, ctype, status).await?;
    let rows = repository::list_review_submissions(pool, ctype, status, per_page, offset).await?;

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

    Ok(json!({
        "data": items,
        "meta": { "current_page": page, "last_page": last_page, "per_page": per_page, "total": total }
    }))
}

pub async fn content_submit(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    content: &str,
    input: Option<SubmitContentInput>,
) -> Result<Value, ApiError> {
    let ctype = input
        .and_then(|b| b.content_type)
        .unwrap_or_else(|| "entertainment".to_owned());
    let table = match ctype.as_str() {
        "entertainment" => "entertainments",
        "video" => "videos",
        _ => return Err(ApiError::NotFound),
    };

    let mut tx = pool.begin().await?;
    let Some((name, item_type, status, poster_url, media_asset_id)) =
        repository::lock_content_for_submit(&mut tx, table, content).await?
    else {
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

    let latest = repository::lock_latest_submission_revision(&mut tx, &ctype, content).await?;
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

    let sub_id = repository::insert_review_submission(
        &mut tx, &ctype, content, next_rev, admin_id, &snap_str, &snap_hash,
    )
    .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "content.submitted",
        Some("content_review_submission"),
        Some(&sub_id.to_string()),
        req_id,
        None,
        Some(json!({ "revision": next_rev, "status": "in_review" })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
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
    }))
}

pub async fn content_approve(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    submission: u64,
    input: Option<ReviewDecisionInput>,
) -> Result<Value, ApiError> {
    let note = input.and_then(|b| b.note);

    let mut tx = pool.begin().await?;
    let sub = repository::lock_submission_for_update(&mut tx, submission)
        .await?
        .ok_or(ApiError::NotFound)?;

    if sub.status != "in_review" {
        return Err(ApiError::Conflict(
            "Only pending submissions can be approved.",
        ));
    }
    if sub.submitted_by == Some(admin_id) {
        return Err(ApiError::Forbidden);
    }

    repository::update_submission_decision(
        &mut tx,
        submission,
        "approved",
        admin_id,
        note.as_deref(),
    )
    .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "content.approved",
        Some("content_review_submission"),
        Some(&submission.to_string()),
        req_id,
        Some(json!({ "status": "in_review" })),
        Some(json!({ "status": "approved", "revision": sub.revision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
        "data": {
            "id": sub.id,
            "content_id": sub.content_id,
            "revision": sub.revision,
            "status": "approved",
            "note": note,
            "submitted_at": fmt_dt(sub.submitted_at),
            "reviewed_at": Utc::now().to_rfc3339(),
        }
    }))
}

pub async fn content_reject(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    submission: u64,
    input: &ReviewDecisionInput,
) -> Result<Value, ApiError> {
    let note = input
        .note
        .as_deref()
        .map(str::trim)
        .filter(|s| s.len() >= 3 && s.len() <= 2000)
        .ok_or(ApiError::BadRequest("note must be 3..=2000 chars."))?;

    let mut tx = pool.begin().await?;
    let sub = repository::lock_submission_for_update(&mut tx, submission)
        .await?
        .ok_or(ApiError::NotFound)?;

    if sub.status != "in_review" {
        return Err(ApiError::Conflict(
            "Only pending submissions can be rejected.",
        ));
    }
    if sub.submitted_by == Some(admin_id) {
        return Err(ApiError::Forbidden);
    }

    repository::update_submission_decision(&mut tx, submission, "rejected", admin_id, Some(note))
        .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "content.rejected",
        Some("content_review_submission"),
        Some(&submission.to_string()),
        req_id,
        Some(json!({ "status": "in_review" })),
        Some(json!({ "status": "rejected", "revision": sub.revision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
        "data": {
            "id": sub.id,
            "content_id": sub.content_id,
            "revision": sub.revision,
            "status": "rejected",
            "note": note,
            "submitted_at": fmt_dt(sub.submitted_at),
            "reviewed_at": Utc::now().to_rfc3339(),
        }
    }))
}

pub async fn content_publish(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    submission: u64,
) -> Result<Value, ApiError> {
    let mut tx = pool.begin().await?;
    let sub = repository::lock_submission_for_update(&mut tx, submission)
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
    repository::publish_content_row(&mut tx, table, &sub.content_id, submission).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "content.published",
        Some("content_review_submission"),
        Some(&submission.to_string()),
        req_id,
        Some(json!({ "status": "approved" })),
        Some(json!({ "status": "published", "revision": sub.revision })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
        "data": {
            "id": sub.id,
            "content_id": sub.content_id,
            "revision": sub.revision,
            "status": "published",
            "note": sub.review_note,
            "submitted_at": fmt_dt(sub.submitted_at),
            "reviewed_at": fmt_dt(sub.reviewed_at),
        }
    }))
}

// ---------------------------------------------------------------------------
// 5. Content Licensing
// ---------------------------------------------------------------------------

pub async fn license_window_show(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Value, ApiError> {
    ensure_content_exists(pool, content_type, content_id).await?;
    let payload = license_payload(pool, content_type, content_id).await?;
    Ok(json!({ "data": payload }))
}

pub async fn license_window_update(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    content_type: &str,
    content_id: &str,
    input: &LicenseWindowInput,
) -> Result<Value, ApiError> {
    let _ = ensure_content_exists(pool, content_type, content_id).await?;

    let mut tx = pool.begin().await?;
    let existing = repository::lock_license_window(&mut tx, content_type, content_id).await?;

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
        repository::delete_license_window(&mut tx, content_type, content_id).await?;
    } else if let Some((wid, _, _)) = existing {
        repository::update_license_window_row(&mut tx, wid, starts_at, ends_at, admin_id).await?;
    } else {
        repository::insert_license_window_row(
            &mut tx,
            content_type,
            content_id,
            starts_at,
            ends_at,
            admin_id,
        )
        .await?;
    }

    if let Some(ref codes) = input.allowed_country_codes {
        repository::delete_license_territories(&mut tx, content_type, content_id).await?;
        for raw_code in codes {
            let code = raw_code.trim().to_uppercase();
            if code.len() != 2 || !code.bytes().all(|b| b.is_ascii_uppercase()) {
                return Err(ApiError::BadRequest("Invalid country code."));
            }
            repository::insert_license_territory(
                &mut tx,
                content_type,
                content_id,
                &code,
                admin_id,
            )
            .await?;
        }
    }

    repository::record_audit(
        &mut tx,
        admin_id,
        "content.license_window.updated",
        Some("content_license_window"),
        Some(content_id),
        req_id,
        None,
        Some(json!({ "starts_at": fmt_dt(starts_at), "ends_at": fmt_dt(ends_at) })),
        "success",
    )
    .await?;
    tx.commit().await?;

    let payload = license_payload(pool, content_type, content_id).await?;
    Ok(json!({ "data": payload }))
}

// ---------------------------------------------------------------------------
// 6. Content Rights Contracts
// ---------------------------------------------------------------------------

pub async fn contracts_index(pool: &MySqlPool, query: &ContractsQuery) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 50);

    let (total, rows) = repository::list_contracts(pool, query, per_page, offset).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(json!({
        "data": rows.into_iter().map(|r| r.to_json()).collect::<Vec<_>>(),
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

pub async fn contracts_store(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    input: &ContractInput,
) -> Result<Value, ApiError> {
    ensure_content_exists(pool, &input.content_type, &input.content_id).await?;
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

    let mut tx = pool.begin().await?;
    let id = repository::insert_contract(&mut tx, input, &terr_json, admin_id).await?;
    let row = repository::find_contract_by_id_tx(&mut tx, id).await?;
    let payload = row.to_json();
    repository::record_audit(
        &mut tx,
        admin_id,
        "content.rights_contract.created",
        Some("content_rights_contract"),
        Some(&id.to_string()),
        req_id,
        None,
        Some(payload.clone()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": payload }))
}

pub async fn contracts_update(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    contract: u64,
    input: &ContractInput,
) -> Result<Value, ApiError> {
    ensure_content_exists(pool, &input.content_type, &input.content_id).await?;
    if input.territory_codes.is_empty() {
        return Err(ApiError::BadRequest("territory_codes cannot be empty."));
    }
    let terr_json =
        serde_json::to_string(&input.territory_codes).unwrap_or_else(|_| "[]".to_owned());

    let mut tx = pool.begin().await?;
    let before_row = repository::lock_contract_for_update(&mut tx, contract)
        .await?
        .ok_or(ApiError::NotFound)?;

    repository::update_contract_row(&mut tx, contract, input, &terr_json, admin_id).await?;
    let after_row = repository::find_contract_by_id_tx(&mut tx, contract).await?;
    let after_json = after_row.to_json();
    repository::record_audit(
        &mut tx,
        admin_id,
        "content.rights_contract.updated",
        Some("content_rights_contract"),
        Some(&contract.to_string()),
        req_id,
        Some(before_row.to_json()),
        Some(after_json.clone()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": after_json }))
}

pub async fn contracts_upload_document(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    contract: u64,
    data: ContractDocumentData,
) -> Result<Value, ApiError> {
    let old_doc = repository::find_contract_document_path(pool, contract)
        .await?
        .ok_or(ApiError::NotFound)?;

    if !matches!(data.ext.as_str(), "pdf" | "doc" | "docx") {
        return Err(ApiError::BadRequest("Unsupported document extension."));
    }
    let Some(bytes) = data.doc_bytes else {
        return Err(ApiError::BadRequest("document is required."));
    };

    let rel = format!(
        "content-rights-contracts/{}.{ext}",
        Uuid::new_v4(),
        ext = data.ext
    );
    let dest = storage_root("private").join(&rel);
    if let Some(parent) = dest.parent() {
        tokio::fs::create_dir_all(parent)
            .await
            .map_err(|_| ApiError::BadRequest("Unable to store document."))?;
    }
    tokio::fs::write(&dest, &bytes)
        .await
        .map_err(|_| ApiError::BadRequest("Unable to write document."))?;

    let mut tx = pool.begin().await?;
    repository::update_contract_document_path(&mut tx, contract, &rel, admin_id).await?;
    repository::record_audit(
        &mut tx,
        admin_id,
        "content.rights_contract.document_uploaded",
        Some("content_rights_contract"),
        Some(&contract.to_string()),
        req_id,
        Some(json!({ "document_attached": old_doc.is_some() })),
        Some(json!({ "document_attached": true })),
        "success",
    )
    .await?;
    tx.commit().await?;

    if let Some(old) = old_doc {
        let _ = tokio::fs::remove_file(storage_root("private").join(old)).await;
    }

    Ok(json!({ "data": { "id": contract, "document_attached": true } }))
}

pub async fn contracts_download_document(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    contract: u64,
) -> Result<ContractDownloadOutput, ApiError> {
    let Some(Some(rel)) = repository::find_contract_document_path(pool, contract).await? else {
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
    let disposition = format!("attachment; filename=\"rights-contract-{contract}.{ext}\"");

    let mut conn = pool.acquire().await?;
    let _ = repository::record_audit(
        &mut conn,
        admin_id,
        "content.rights_contract.document_viewed",
        Some("content_rights_contract"),
        Some(&contract.to_string()),
        req_id,
        None,
        Some(json!({ "document_downloaded": true })),
        "success",
    )
    .await;

    Ok(ContractDownloadOutput { disposition, bytes })
}

// ---------------------------------------------------------------------------
// 7. Live TV Operations
// ---------------------------------------------------------------------------

pub async fn livetv_channels(pool: &MySqlPool) -> Result<Value, ApiError> {
    let rows = repository::list_livetv_channels(pool).await?;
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
    Ok(json!({ "data": items }))
}

pub async fn livetv_schedules(pool: &MySqlPool, query: &SchedulesQuery) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 50);
    let (total, rows) = repository::list_livetv_schedules(pool, query, per_page, offset).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(json!({
        "data": rows.into_iter().map(|r| r.to_json()).collect::<Vec<_>>(),
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

pub async fn livetv_create_schedule(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    input: &ScheduleInput,
) -> Result<Value, ApiError> {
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

    let mut tx = pool.begin().await?;
    if repository::lock_livetv_channel_exists(&mut tx, &input.channel_id)
        .await?
        .is_none()
    {
        return Err(ApiError::NotFound);
    }

    let overlap =
        repository::count_overlapping_schedules(&mut tx, &input.channel_id, None, starts, ends)
            .await?;
    if overlap > 0 {
        return Err(ApiError::BadRequest(
            "This channel already has a scheduled program during that time.",
        ));
    }

    let id = repository::insert_livetv_schedule(&mut tx, input, starts, ends, admin_id).await?;
    let row = repository::find_livetv_schedule_tx(&mut tx, id).await?;
    repository::record_audit(
        &mut tx,
        admin_id,
        "livetv.schedule.created",
        Some("live_tv_program_schedule"),
        Some(&id.to_string()),
        req_id,
        None,
        Some(row.to_json()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": row.to_json() }))
}

pub async fn livetv_update_schedule(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    schedule: u64,
    input: &ScheduleInput,
) -> Result<Value, ApiError> {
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

    let mut tx = pool.begin().await?;
    let before = repository::lock_livetv_schedule_for_update(&mut tx, schedule)
        .await?
        .ok_or(ApiError::NotFound)?;

    if !matches!(before.status.as_str(), "scheduled" | "live") {
        return Err(ApiError::Conflict(
            "Completed or cancelled EPG entries are immutable.",
        ));
    }

    let overlap = repository::count_overlapping_schedules(
        &mut tx,
        &input.channel_id,
        Some(schedule),
        starts,
        ends,
    )
    .await?;
    if overlap > 0 {
        return Err(ApiError::BadRequest(
            "This channel already has a scheduled program during that time.",
        ));
    }

    repository::update_livetv_schedule_row(&mut tx, schedule, input, starts, ends, admin_id)
        .await?;
    let after = repository::find_livetv_schedule_tx(&mut tx, schedule).await?;
    repository::record_audit(
        &mut tx,
        admin_id,
        "livetv.schedule.updated",
        Some("live_tv_program_schedule"),
        Some(&schedule.to_string()),
        req_id,
        Some(before.to_json()),
        Some(after.to_json()),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": after.to_json() }))
}

pub async fn livetv_transition_schedule(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    schedule: u64,
    input: &TransitionScheduleInput,
) -> Result<Value, ApiError> {
    if !matches!(input.status.as_str(), "live" | "completed" | "cancelled") {
        return Err(ApiError::BadRequest("Invalid schedule status."));
    }
    if input.status == "cancelled" && input.reason.as_deref().map(str::trim).unwrap_or("").len() < 5
    {
        return Err(ApiError::BadRequest("Provide a cancellation reason."));
    }

    let mut tx = pool.begin().await?;
    let Some(curr) = repository::lock_livetv_schedule_status(&mut tx, schedule).await? else {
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

    repository::update_livetv_schedule_status(&mut tx, schedule, &input.status, admin_id).await?;
    let after = repository::find_livetv_schedule_tx(&mut tx, schedule).await?;
    repository::record_audit(
        &mut tx,
        admin_id,
        "livetv.schedule.status_changed",
        Some("live_tv_program_schedule"),
        Some(&schedule.to_string()),
        req_id,
        Some(json!({ "status": curr })),
        Some(json!({ "status": input.status, "reason": input.reason })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": after.to_json() }))
}

pub async fn livetv_update_channel_status(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    channel: &str,
    input: &UpdateChannelStatusInput,
) -> Result<Value, ApiError> {
    if input.reason.trim().len() < 8 || input.reason.len() > 500 {
        return Err(ApiError::BadRequest("reason must be 8..=500 chars."));
    }

    let mut tx = pool.begin().await?;
    let Some(prev) = repository::lock_livetv_channel_status(&mut tx, channel).await? else {
        return Err(ApiError::NotFound);
    };

    repository::update_livetv_channel_status_row(&mut tx, channel, input.status as i8, admin_id)
        .await?;

    let action = if input.status {
        "livetv.channel.restored"
    } else {
        "livetv.channel.emergency_takedown"
    };
    repository::record_audit(
        &mut tx,
        admin_id,
        action,
        Some("Modules\\LiveTV\\Models\\LiveTvChannel"),
        Some(channel),
        req_id,
        Some(json!({ "status": prev != 0 })),
        Some(json!({ "status": input.status, "reason": input.reason })),
        "success",
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": { "id": channel, "status": input.status } }))
}
