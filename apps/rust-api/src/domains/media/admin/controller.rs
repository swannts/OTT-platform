use std::path::Path as FsPath;

use axum::{
    body::Bytes,
    extract::{Multipart, Path, Query, State},
    http::{header, HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{delete, get, patch, post, put},
    Json, Router,
};
use serde_json::Value;
use uuid::Uuid;

use crate::{shared::require_admin_permission, ApiError, AppState};

use super::{
    models::{
        ArchivedQuery, ArtworkUploadData, AttachContentInput, BeginUploadInput, BlurHashQuery,
        BunnyWebhookHeaders, ChunkUploadData, ContentOptionsQuery, ContractDocumentData,
        ContractInput, ContractsQuery, DestroyAssetInput, LicenseWindowInput, MediaAssetsQuery,
        PreviewFileOutput, ProcessingJobsQuery, ReviewDecisionInput, ReviewQualityInput,
        ReviewQueueQuery, ScheduleInput, SchedulesQuery, ServiceOutcome, SignedQuery,
        SubmitContentInput, TrackUploadData, TransitionScheduleInput, UpdateAssetInput,
        UpdateChannelStatusInput, VideoInput, VideosIndexQuery,
    },
    service,
};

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

fn status_from_u16(code: u16) -> StatusCode {
    StatusCode::from_u16(code).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR)
}

// ---------------------------------------------------------------------------
// 1. Bunny Stream Webhook & Image BlurHash
// ---------------------------------------------------------------------------

async fn bunny_stream_webhook(
    State(state): State<AppState>,
    headers: HeaderMap,
    body: Bytes,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let hdrs = BunnyWebhookHeaders {
        signature_version: headers
            .get("x-bunnystream-signature-version")
            .and_then(|v| v.to_str().ok())
            .map(ToOwned::to_owned),
        signature_algorithm: headers
            .get("x-bunnystream-signature-algorithm")
            .and_then(|v| v.to_str().ok())
            .map(ToOwned::to_owned),
        signature: headers
            .get("x-bunnystream-signature")
            .and_then(|v| v.to_str().ok())
            .unwrap_or("")
            .to_owned(),
    };
    match service::bunny_stream_webhook(&state.pool, &hdrs, &body).await? {
        ServiceOutcome::Ok(val) => Ok((StatusCode::OK, Json(val))),
        ServiceOutcome::StatusJson { status_code, body } => {
            Ok((status_from_u16(status_code), Json(body)))
        }
    }
}

async fn image_blurhash(Query(query): Query<BlurHashQuery>) -> Result<Response, ApiError> {
    let (code, body) = service::image_blurhash(&query).await;
    Ok((status_from_u16(code), Json(body)).into_response())
}

// ---------------------------------------------------------------------------
// 2. Media Administration
// ---------------------------------------------------------------------------

async fn media_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    Ok(Json(service::media_overview(&state.pool).await?))
}

async fn media_storage(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.storage.view")).await?;
    Ok(Json(service::media_storage(&state.pool).await?))
}

async fn media_assets_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<MediaAssetsQuery>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.view")).await?;
    Ok(Json(
        service::media_assets_index(&state.pool, admin.id, &query).await?,
    ))
}

async fn media_archived(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ArchivedQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    Ok(Json(service::media_archived(&state.pool, &query).await?))
}

async fn media_content_options(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ContentOptionsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    Ok(Json(
        service::media_content_options(&state.pool, &query).await?,
    ))
}

async fn media_provider_status(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    Ok(Json(service::media_provider_status(&state.pool).await?))
}

async fn media_processing_jobs(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProcessingJobsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    Ok(Json(
        service::media_processing_jobs(&state.pool, &query).await?,
    ))
}

async fn media_drm_config(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.drm.configure")).await?;
    Ok(Json(service::media_drm_config()))
}

async fn media_asset_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::media_asset_show(&state.pool, admin.id, asset).await?,
    ))
}

async fn media_asset_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    Json(input): Json<UpdateAssetInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.update")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::media_asset_update(&state.pool, admin.id, &req_id, asset, input).await?,
    ))
}

async fn media_asset_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    body: Option<Json<DestroyAssetInput>>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.delete")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::media_asset_destroy(&state.pool, admin.id, &req_id, asset, body.map(|b| b.0))
            .await?,
    ))
}

async fn media_asset_preview(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("media.preview")).await?;
    match service::media_asset_preview(&state.pool, asset).await? {
        ServiceOutcome::Ok(val) => Ok((StatusCode::OK, Json(val))),
        ServiceOutcome::StatusJson { status_code, body } => {
            Ok((status_from_u16(status_code), Json(body)))
        }
    }
}

async fn media_asset_preview_file(
    State(state): State<AppState>,
    Path((asset, file)): Path<(u64, String)>,
    Query(sig_q): Query<SignedQuery>,
) -> Result<Response, ApiError> {
    match service::media_asset_preview_file(&state.pool, asset, &file, &sig_q).await? {
        PreviewFileOutput::Playlist(body) => Ok((
            StatusCode::OK,
            [
                (header::CONTENT_TYPE, "application/vnd.apple.mpegurl"),
                (header::CACHE_CONTROL, "private, no-store"),
                (header::X_CONTENT_TYPE_OPTIONS, "nosniff"),
            ],
            body,
        )
            .into_response()),
        PreviewFileOutput::Bytes(bytes) => Ok((
            StatusCode::OK,
            [
                (header::CACHE_CONTROL, "private, no-store"),
                (header::X_CONTENT_TYPE_OPTIONS, "nosniff"),
            ],
            bytes,
        )
            .into_response()),
    }
}

async fn media_asset_versions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    Ok(Json(
        service::media_asset_versions(&state.pool, asset).await?,
    ))
}

async fn media_asset_quality(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.view")).await?;
    Ok(Json(
        service::media_asset_quality(&state.pool, asset).await?,
    ))
}

async fn media_asset_activate_version(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.version.activate")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::activate_or_rollback_version(
            &state.pool,
            &req_id,
            admin.id,
            asset,
            asset,
            "media.version.activated",
        )
        .await?,
    ))
}

async fn media_asset_rollback_version(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((asset, version)): Path<(u64, u64)>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.version.rollback")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::activate_or_rollback_version(
            &state.pool,
            &req_id,
            admin.id,
            asset,
            version,
            "media.version.rolled_back",
        )
        .await?,
    ))
}

async fn media_asset_refresh_provider(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("media.processing.manage")).await?;
    Ok(Json(
        service::media_asset_refresh_provider(&state.pool, asset).await?,
    ))
}

async fn media_asset_review_quality(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    Json(input): Json<ReviewQualityInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.quality.review")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::media_asset_review_quality(&state.pool, admin.id, &req_id, asset, &input).await?,
    ))
}

async fn media_asset_restore(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.archive.restore")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::media_asset_restore(&state.pool, admin.id, &req_id, asset).await?,
    ))
}

async fn media_asset_retry(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.transcode.retry")).await?;
    let req_id = request_id_from_headers(&headers);
    match service::media_asset_retry(&state.pool, admin.id, &req_id, asset).await? {
        ServiceOutcome::Ok(val) => Ok((StatusCode::ACCEPTED, Json(val))),
        ServiceOutcome::StatusJson { status_code, body } => {
            Ok((status_from_u16(status_code), Json(body)))
        }
    }
}

async fn media_asset_add_track(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    let req_id = request_id_from_headers(&headers);

    let mut data = TrackUploadData {
        kind: String::new(),
        language: String::new(),
        display_name: None,
        role: "main".to_owned(),
        is_default: false,
        is_forced: false,
        is_accessibility: false,
        is_original: false,
        is_dubbed: false,
        sort_order: 0,
        file_bytes: None,
        file_name: String::new(),
        mime_type: "application/octet-stream".to_owned(),
    };

    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        let name = field.name().unwrap_or("").to_owned();
        if name == "file" {
            data.file_name = field.file_name().unwrap_or("track.vtt").to_owned();
            if let Some(ct) = field.content_type() {
                data.mime_type = ct.to_owned();
            }
            let bytes = field
                .bytes()
                .await
                .map_err(|_| ApiError::BadRequest("Failed to read track file."))?;
            if bytes.len() > 51200 * 1024 {
                return Err(ApiError::BadRequest("Track file exceeds 50MB limit."));
            }
            data.file_bytes = Some(bytes.to_vec());
        } else if let Ok(txt) = field.text().await {
            match name.as_str() {
                "kind" => data.kind = txt,
                "language" => data.language = txt.to_lowercase(),
                "display_name" => data.display_name = Some(txt),
                "role" => data.role = txt,
                "is_default" => data.is_default = txt == "1" || txt == "true",
                "is_forced" => data.is_forced = txt == "1" || txt == "true",
                "is_accessibility" => data.is_accessibility = txt == "1" || txt == "true",
                "is_original" => data.is_original = txt == "1" || txt == "true",
                "is_dubbed" => data.is_dubbed = txt == "1" || txt == "true",
                "sort_order" => data.sort_order = txt.parse().unwrap_or(0),
                _ => {}
            }
        }
    }

    match service::media_asset_add_track(&state.pool, admin.id, &req_id, asset, data).await? {
        ServiceOutcome::Ok(val) => Ok((StatusCode::CREATED, Json(val))),
        ServiceOutcome::StatusJson { status_code, body } => {
            Ok((status_from_u16(status_code), Json(body)))
        }
    }
}

async fn media_asset_delete_track(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((asset, track)): Path<(u64, u64)>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    let req_id = request_id_from_headers(&headers);
    match service::media_asset_delete_track(&state.pool, admin.id, &req_id, asset, track).await? {
        ServiceOutcome::Ok(val) => Ok((StatusCode::OK, Json(val))),
        ServiceOutcome::StatusJson { status_code, body } => {
            Ok((status_from_u16(status_code), Json(body)))
        }
    }
}

async fn media_asset_attach_content(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(asset): Path<u64>,
    Json(input): Json<AttachContentInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.update")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::media_asset_attach_content(&state.pool, admin.id, &req_id, asset, &input).await?,
    ))
}

async fn media_cancel_processing_job(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(job): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.processing.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    match service::media_cancel_processing_job(&state.pool, admin.id, &req_id, job).await? {
        ServiceOutcome::Ok(val) => Ok((StatusCode::OK, Json(val))),
        ServiceOutcome::StatusJson { status_code, body } => {
            Ok((status_from_u16(status_code), Json(body)))
        }
    }
}

// ---------------------------------------------------------------------------
// Chunked Uploads
// ---------------------------------------------------------------------------

async fn media_begin_upload(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<BeginUploadInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    let (code, body) = service::media_begin_upload(&state.pool, admin.id, input).await?;
    Ok((status_from_u16(code), Json(body)))
}

async fn media_cancel_upload(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(session): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::media_cancel_upload(&state.pool, admin.id, &req_id, &session).await?,
    ))
}

async fn media_upload_chunk(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((session_id, index)): Path<(String, u64)>,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    let mut data = ChunkUploadData {
        chunk_bytes: None,
        chunk_sha: None,
    };

    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        let name = field.name().unwrap_or("").to_owned();
        if name == "chunk" {
            data.chunk_bytes = Some(
                field
                    .bytes()
                    .await
                    .map_err(|_| ApiError::BadRequest("Failed to read chunk."))?
                    .to_vec(),
            );
        } else if name == "chunk_sha256" {
            if let Ok(s) = field.text().await {
                data.chunk_sha = Some(s.to_lowercase());
            }
        }
    }

    let (code, body) =
        service::media_upload_chunk(&state.pool, admin.id, &session_id, index, data).await?;
    Ok((status_from_u16(code), Json(body)))
}

async fn media_complete_upload(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(session_id): Path<String>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("media.upload")).await?;
    let req_id = request_id_from_headers(&headers);
    match service::media_complete_upload(&state.pool, admin.id, &req_id, &session_id).await? {
        ServiceOutcome::Ok(val) => Ok((StatusCode::CREATED, Json(val))),
        ServiceOutcome::StatusJson { status_code, body } => {
            Ok((status_from_u16(status_code), Json(body)))
        }
    }
}

// ---------------------------------------------------------------------------
// 3. Video Catalog
// ---------------------------------------------------------------------------

async fn videos_upload_artwork(
    State(state): State<AppState>,
    headers: HeaderMap,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, None).await?;
    let mut data = ArtworkUploadData {
        img_bytes: None,
        ext: "jpg".to_owned(),
    };
    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        if field.name() == Some("image") {
            let fname = field.file_name().unwrap_or("artwork.jpg").to_owned();
            data.ext = FsPath::new(&fname)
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
            data.img_bytes = Some(bytes.to_vec());
        }
    }
    let val = service::videos_upload_artwork(&state.pool, admin.id, data).await?;
    Ok((StatusCode::CREATED, Json(val)))
}

async fn videos_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<VideosIndexQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    Ok(Json(service::videos_index(&state.pool, &query).await?))
}

async fn videos_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<VideoInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.create")).await?;
    let req_id = request_id_from_headers(&headers);
    let val = service::videos_store(&state.pool, admin.id, &req_id, &input).await?;
    Ok((StatusCode::CREATED, Json(val)))
}

async fn videos_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(video): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    Ok(Json(service::videos_show(&state.pool, video).await?))
}

async fn videos_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(video): Path<u64>,
    Json(input): Json<VideoInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.update")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::videos_update(&state.pool, admin.id, &req_id, video, input).await?,
    ))
}

async fn videos_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(video): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.delete")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::videos_destroy(&state.pool, admin.id, &req_id, video).await?,
    ))
}

// ---------------------------------------------------------------------------
// 4. Content Review Workflow
// ---------------------------------------------------------------------------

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
    Ok(Json(
        service::content_review_queue(&state.pool, &query).await?,
    ))
}

async fn content_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(content): Path<String>,
    body: Option<Json<SubmitContentInput>>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.submit")).await?;
    let req_id = request_id_from_headers(&headers);
    let val = service::content_submit(&state.pool, admin.id, &req_id, &content, body.map(|b| b.0))
        .await?;
    Ok((StatusCode::CREATED, Json(val)))
}

async fn content_approve(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(submission): Path<u64>,
    body: Option<Json<ReviewDecisionInput>>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.approve")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::content_approve(
            &state.pool,
            admin.id,
            &req_id,
            submission,
            body.map(|b| b.0),
        )
        .await?,
    ))
}

async fn content_reject(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(submission): Path<u64>,
    Json(input): Json<ReviewDecisionInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.reject")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::content_reject(&state.pool, admin.id, &req_id, submission, &input).await?,
    ))
}

async fn content_publish(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(submission): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.publish")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::content_publish(&state.pool, admin.id, &req_id, submission).await?,
    ))
}

// ---------------------------------------------------------------------------
// 5. Content Licensing
// ---------------------------------------------------------------------------

async fn license_window_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((content_type, content_id)): Path<(String, String)>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    Ok(Json(
        service::license_window_show(&state.pool, &content_type, &content_id).await?,
    ))
}

async fn license_window_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((content_type, content_id)): Path<(String, String)>,
    Json(input): Json<LicenseWindowInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::license_window_update(
            &state.pool,
            admin.id,
            &req_id,
            &content_type,
            &content_id,
            &input,
        )
        .await?,
    ))
}

// ---------------------------------------------------------------------------
// 6. Content Rights Contracts
// ---------------------------------------------------------------------------

async fn contracts_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ContractsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("content.view")).await?;
    Ok(Json(service::contracts_index(&state.pool, &query).await?))
}

async fn contracts_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<ContractInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    let req_id = request_id_from_headers(&headers);
    let val = service::contracts_store(&state.pool, admin.id, &req_id, &input).await?;
    Ok((StatusCode::CREATED, Json(val)))
}

async fn contracts_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(contract): Path<u64>,
    Json(input): Json<ContractInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::contracts_update(&state.pool, admin.id, &req_id, contract, &input).await?,
    ))
}

async fn contracts_upload_document(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(contract): Path<u64>,
    mut multipart: Multipart,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.schedule")).await?;
    let req_id = request_id_from_headers(&headers);
    let mut data = ContractDocumentData {
        doc_bytes: None,
        ext: "pdf".to_owned(),
    };
    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("Invalid multipart payload."))?
    {
        if field.name() == Some("document") {
            let fname = field.file_name().unwrap_or("contract.pdf").to_owned();
            data.ext = FsPath::new(&fname)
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
            data.doc_bytes = Some(bytes.to_vec());
        }
    }
    Ok(Json(
        service::contracts_upload_document(&state.pool, admin.id, &req_id, contract, data).await?,
    ))
}

async fn contracts_download_document(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(contract): Path<u64>,
) -> Result<Response, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("content.view")).await?;
    let req_id = request_id_from_headers(&headers);
    let out =
        service::contracts_download_document(&state.pool, admin.id, &req_id, contract).await?;
    Ok((
        StatusCode::OK,
        [(header::CONTENT_DISPOSITION, out.disposition)],
        out.bytes,
    )
        .into_response())
}

// ---------------------------------------------------------------------------
// 7. Live TV Operations
// ---------------------------------------------------------------------------

async fn livetv_channels(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.livetv.view")).await?;
    Ok(Json(service::livetv_channels(&state.pool).await?))
}

async fn livetv_schedules(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<SchedulesQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.livetv.view")).await?;
    Ok(Json(service::livetv_schedules(&state.pool, &query).await?))
}

async fn livetv_create_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<ScheduleInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.livetv.schedule.manage"))
            .await?;
    let req_id = request_id_from_headers(&headers);
    let val = service::livetv_create_schedule(&state.pool, admin.id, &req_id, &input).await?;
    Ok((StatusCode::CREATED, Json(val)))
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
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::livetv_update_schedule(&state.pool, admin.id, &req_id, schedule, &input).await?,
    ))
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
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::livetv_transition_schedule(&state.pool, admin.id, &req_id, schedule, &input)
            .await?,
    ))
}

async fn livetv_update_channel_status(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(channel): Path<String>,
    Json(input): Json<UpdateChannelStatusInput>,
) -> Result<Json<Value>, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.livetv.takedown")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::livetv_update_channel_status(&state.pool, admin.id, &req_id, &channel, &input)
            .await?,
    ))
}
