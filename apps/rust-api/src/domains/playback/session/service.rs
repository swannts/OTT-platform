use std::{
    env,
    net::IpAddr,
    path::{Path, PathBuf},
};

use base64::{engine::general_purpose, Engine as _};
use chrono::{DateTime, Duration, Utc};
use hmac::{Hmac, Mac};
use serde_json::{json, Value};
use sha2::Sha256;
use sqlx::MySqlPool;
use uuid::Uuid;

use crate::{
    shared::{storage_url, AuthUser},
    ApiError,
};

use super::{
    models::{
        AuthzFailure, AuthzStatus, AuthzSuccess, ContentRow, DeleteDownloadPayload,
        DiagnosticsPayload, GeoHeaderContext, MediaAssetRow, PlaybackDetailsPayload,
        SaveDownloadPayload, SaveWatchContentPayload, ServeMediaOutput, ServiceOutcome,
        SignedUrlHeaders,
    },
    repository,
};

type HmacSha256 = Hmac<Sha256>;

const HEARTBEAT_TTL_SECONDS: i64 = 120;

pub async fn playback_details(
    pool: &MySqlPool,
    user: &AuthUser,
    payload: &PlaybackDetailsPayload,
    geo: &GeoHeaderContext,
) -> Result<ServiceOutcome<Value>, ApiError> {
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
        pool,
        user,
        content_id,
        &payload.content_type,
        payload.profile_id,
        geo,
    )
    .await
    {
        Ok(res) => res,
        Err(AuthzFailure { message, status }) => {
            if status == AuthzStatus::Forbidden {
                let _ = record_diagnostic_event(
                    pool,
                    user,
                    "playback.authorization_denied",
                    Some(&payload.content_type),
                    Some(content_id),
                    None,
                    None,
                    None,
                )
                .await;
            }
            return Ok(ServiceOutcome::ApiJsonError {
                status_code: authz_status_code(status),
                message,
            });
        }
    };

    let content = authz.content;
    let profile = authz.profile;

    let mut media_asset: Option<MediaAssetRow> = None;
    if let Some(asset_id) = content.media_asset_id {
        let asset = repository::find_ready_media_asset(pool, asset_id).await?;
        let ready = match &asset {
            Some(a) => is_media_asset_ready(pool, a).await?,
            None => false,
        };
        if !ready {
            let _ = record_diagnostic_event(
                pool,
                user,
                "playback.media_not_ready",
                Some(&payload.content_type),
                Some(&content.id.to_string()),
                None,
                None,
                None,
            )
            .await;
            return Ok(ServiceOutcome::ApiJsonError {
                status_code: 503,
                message: "The linked media asset is not ready for protected playback.".to_owned(),
            });
        }
        media_asset = asset;
    } else {
        let access = content
            .access_policy
            .as_deref()
            .unwrap_or("free")
            .to_lowercase();
        if !matches!(access.as_str(), "" | "free") {
            return Ok(ServiceOutcome::ApiJsonError {
                status_code: 503,
                message: "Protected playback requires a private, signed media asset.".to_owned(),
            });
        }
    }

    let max_quality = maximum_video_quality(pool, user.id).await?;
    if media_asset
        .as_ref()
        .and_then(|a| a.processing_provider.as_deref())
        == Some("bunny")
        && max_quality.is_some()
    {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 503,
            message:
                "This provider configuration cannot securely enforce the current plan video quality limit."
                    .to_owned(),
        });
    }

    let mut bunny_manifest_url: Option<String> = None;
    if let Some(ref asset) = media_asset {
        if asset.processing_provider.as_deref() == Some("bunny") {
            match authorize_bunny_playback(asset) {
                Ok(url) => bunny_manifest_url = Some(url),
                Err(_) => {
                    return Ok(ServiceOutcome::ApiJsonError {
                        status_code: 503,
                        message: "Protected playback is not configured for this title.".to_owned(),
                    });
                }
            }
        }
    }

    let mut qualities = load_playback_qualities(pool, &content, &payload.content_type).await?;
    if media_asset.is_none()
        && qualities
            .first()
            .and_then(|q| q.get("url"))
            .and_then(Value::as_str)
            .unwrap_or("")
            .is_empty()
    {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 404,
            message: "Playback is not configured for this title.".to_owned(),
        });
    }

    let (session_id, expires_at) = match start_playback_session(
        pool,
        user,
        profile.id,
        &content.id.to_string(),
        &payload.content_type,
    )
    .await
    {
        Ok(res) => res,
        Err(AuthzFailure { message, status }) => {
            return Ok(ServiceOutcome::ApiJsonError {
                status_code: authz_status_code(status),
                message,
            });
        }
    };

    let _ = record_diagnostic_event(
        pool,
        user,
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

    Ok(ServiceOutcome::Ok(json!({
        "content_id": content.id,
        "content_type": payload.content_type,
        "profile_id": profile.id,
        "playback_session": session_json,
        "video_qualities": qualities,
    })))
}

pub async fn heartbeat_playback(
    pool: &MySqlPool,
    user: &AuthUser,
    session_id: &str,
    geo: &GeoHeaderContext,
) -> Result<ServiceOutcome<Value>, ApiError> {
    validate_uuid(session_id)?;

    let session =
        repository::find_active_playback_session(pool, session_id, user.id, user.token_id).await?;
    let Some(session) = session else {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Playback session has expired or was revoked.".to_owned(),
        });
    };

    if let Err(AuthzFailure { message, status }) = authorize_playback(
        pool,
        user,
        &session.content_id,
        &session.content_type,
        session.profile_id,
        geo,
    )
    .await
    {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: authz_status_code(status),
            message,
        });
    }

    let asset_id: Option<u64> =
        repository::find_content_media_asset_id(pool, &session.content_type, &session.content_id)
            .await?
            .flatten();

    let asset = if let Some(id) = asset_id {
        repository::find_media_asset_by_id(pool, id).await?
    } else {
        None
    };

    let max_quality = maximum_video_quality(pool, user.id).await?;
    if asset
        .as_ref()
        .and_then(|a| a.processing_provider.as_deref())
        == Some("bunny")
        && max_quality.is_some()
    {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 503,
            message:
                "This provider configuration cannot securely enforce the current plan video quality limit."
                    .to_owned(),
        });
    }

    let expires_at = match renew_playback_session(pool, user, session_id).await {
        Ok(exp) => exp,
        Err(AuthzFailure { message, status }) => {
            return Ok(ServiceOutcome::ApiJsonError {
                status_code: authz_status_code(status),
                message,
            });
        }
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
                        return Ok(ServiceOutcome::ApiJsonError {
                            status_code: 503,
                            message: "Protected playback could not be renewed.".to_owned(),
                        });
                    }
                }
            } else {
                data.insert(
                    "media_url".to_owned(),
                    Value::String(sign_playback_media_url(id, "master.m3u8", session_id)),
                );
            }
        } else {
            data.insert(
                "media_url".to_owned(),
                Value::String(sign_playback_media_url(id, "master.m3u8", session_id)),
            );
        }
    }

    Ok(ServiceOutcome::Ok(Value::Object(data)))
}

pub async fn end_playback(
    pool: &MySqlPool,
    user: &AuthUser,
    session_id: &str,
) -> Result<ServiceOutcome<()>, ApiError> {
    validate_uuid(session_id)?;

    let mut tx = pool.begin().await?;
    let session =
        repository::lock_playback_session_for_end(&mut tx, session_id, user.id, user.token_id)
            .await?;

    let Some(session) = session else {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Playback session has expired or was revoked.".to_owned(),
        });
    };

    let should_record = session.ended_at.is_none();
    if should_record {
        repository::mark_playback_session_ended(&mut tx, session.id).await?;
    }
    tx.commit().await?;

    if should_record {
        let _ = record_diagnostic_event(
            pool,
            user,
            "playback.session_ended",
            Some(&session.content_type),
            Some(&session.content_id),
            Some(session_id),
            None,
            None,
        )
        .await;
    }

    Ok(ServiceOutcome::Ok(()))
}

pub async fn record_diagnostics(
    pool: &MySqlPool,
    user: &AuthUser,
    payload: &DiagnosticsPayload,
) -> Result<(), ApiError> {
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

    let session =
        repository::find_active_playback_session(pool, &payload.session_id, user.id, user.token_id)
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
        pool,
        user,
        &event_code,
        Some(&session.content_type),
        Some(&session.content_id),
        Some(&session.session_id),
        payload.duration_ms,
        payload.quality.as_deref(),
    )
    .await?;

    Ok(())
}

pub async fn serve_media(
    pool: &MySqlPool,
    asset_id: u64,
    file: &str,
    raw_query: &str,
    url_headers: &SignedUrlHeaders,
    geo: &GeoHeaderContext,
) -> Result<ServiceOutcome<ServeMediaOutput>, ApiError> {
    let params = parse_query_params(raw_query);

    if !verify_laravel_signed_url(asset_id, file, raw_query, &params, url_headers) {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Invalid signature.".to_owned(),
        });
    }

    let session_id = params
        .iter()
        .find(|(k, _)| k == "sessionId")
        .map(|(_, v)| v.as_str())
        .unwrap_or("");
    if session_id.is_empty() {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Playback session expired or revoked.".to_owned(),
        });
    }

    let Some(session) = repository::find_active_playback_session_by_id(pool, session_id).await?
    else {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Playback session expired or revoked.".to_owned(),
        });
    };

    let token_exists =
        repository::count_personal_access_token(pool, session.device_token_id, session.user_id)
            .await?;
    if token_exists == 0 {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Playback device was revoked.".to_owned(),
        });
    }

    let device_exists = repository::count_active_device_with_profile(
        pool,
        session.user_id,
        session.device_token_id,
        &session.profile_id.to_string(),
    )
    .await?;
    if device_exists == 0 {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Playback device was revoked.".to_owned(),
        });
    }

    let Some(user_row) = repository::find_eligible_user_for_media(pool, session.user_id).await?
    else {
        return Err(ApiError::NotFound);
    };

    let auth_user = AuthUser {
        token_id: session.device_token_id,
        token_name: String::new(),
        abilities: None,
        id: user_row.id,
        first_name: user_row.first_name,
        last_name: user_row.last_name,
        email: user_row.email,
        mobile: user_row.mobile,
        user_type: user_row.user_type,
        is_subscribe: user_row.is_subscribe,
        is_parental_lock_enable: user_row.is_parental_lock_enable,
        pin: user_row.pin,
        file_url: user_row.file_url,
    };

    if !matches!(
        session.content_type.as_str(),
        "movie" | "tvshow" | "episode" | "video"
    ) {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Unsupported playback content.".to_owned(),
        });
    }

    let content_media_asset_id =
        repository::find_content_media_asset_id(pool, &session.content_type, &session.content_id)
            .await?;

    let Some(Some(linked_asset_id)) = content_media_asset_id else {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Media is no longer assigned to this title.".to_owned(),
        });
    };
    if linked_asset_id != asset_id {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Media is no longer assigned to this title.".to_owned(),
        });
    }

    if authorize_playback(
        pool,
        &auth_user,
        &session.content_id,
        &session.content_type,
        session.profile_id,
        geo,
    )
    .await
    .is_err()
    {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Playback entitlement expired or was revoked.".to_owned(),
        });
    }

    let max_quality = maximum_video_quality(pool, auth_user.id).await?;

    let Some(asset) = repository::find_ready_media_asset(pool, asset_id).await? else {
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

    let relative_file = normalize_relative_media_path(file)?;
    if let Some(max_q) = max_quality {
        if let Some(req_q) = extract_quality_from_path(&relative_file) {
            if req_q > max_q {
                return Ok(ServiceOutcome::ApiJsonError {
                    status_code: 403,
                    message: "This plan does not allow the requested video quality.".to_owned(),
                });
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

        return Ok(ServiceOutcome::Ok(ServeMediaOutput::Playlist(
            lines.join("\n"),
        )));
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

    Ok(ServiceOutcome::Ok(ServeMediaOutput::Segment {
        bytes,
        mime,
    }))
}

pub async fn save_download(
    pool: &MySqlPool,
    user: &AuthUser,
    payload: &SaveDownloadPayload,
) -> Result<&'static str, ApiError> {
    let existing = repository::find_existing_download(
        pool,
        payload.entertainment_id,
        user.id,
        &payload.entertainment_type,
    )
    .await?;

    if existing.is_some() {
        return Ok("Already downloaded.");
    }

    let is_download: i8 = match payload.is_download {
        Some(Value::Bool(b)) => i8::from(b),
        Some(Value::Number(ref n)) => i8::from(n.as_i64().unwrap_or(0) != 0),
        Some(Value::String(ref s)) => i8::from(matches!(s.as_str(), "1" | "true" | "TRUE")),
        _ => 1,
    };

    repository::insert_download(
        pool,
        payload.entertainment_id,
        user.id,
        &payload.entertainment_type,
        is_download,
        payload.download_type.as_deref(),
        payload.quality.as_deref(),
        payload.device_id.as_deref(),
        payload.url.as_deref(),
    )
    .await?;

    Ok("Movie downloaded successfully.")
}

pub async fn delete_download(
    pool: &MySqlPool,
    user: &AuthUser,
    payload: &DeleteDownloadPayload,
) -> Result<ServiceOutcome<()>, ApiError> {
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
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 400,
            message: "Download removed.".to_owned(),
        });
    }

    repository::delete_downloads(pool, user.id, &ids).await?;

    Ok(ServiceOutcome::Ok(()))
}

pub async fn save_watch_content(
    pool: &MySqlPool,
    user: &AuthUser,
    payload: &SaveWatchContentPayload,
) -> Result<ServiceOutcome<()>, ApiError> {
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

    let active_profile_raw =
        repository::find_device_active_profile(pool, user.id, user.token_id).await?;
    let active_profile_id = active_profile_raw
        .flatten()
        .and_then(|s| s.trim().parse::<u64>().ok());

    let Some(profile_id) = active_profile_id else {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 403,
            message: "Select an active viewing profile.".to_owned(),
        });
    };

    if let Some(req_profile_id) = payload.profile_id {
        if req_profile_id != profile_id {
            return Ok(ServiceOutcome::ApiJsonError {
                status_code: 403,
                message: "Select an active viewing profile.".to_owned(),
            });
        }
    }

    let mut tx = pool.begin().await?;
    repository::insert_watch_history(
        &mut tx,
        entertainment_id,
        user.id,
        profile_id,
        &payload.entertainment_type,
    )
    .await?;
    repository::delete_continue_watch(
        &mut tx,
        user.id,
        profile_id,
        entertainment_id,
        &payload.entertainment_type,
    )
    .await?;
    tx.commit().await?;

    Ok(ServiceOutcome::Ok(()))
}

pub async fn download_invoice(
    pool: &MySqlPool,
    user: &AuthUser,
    id: u64,
) -> Result<ServiceOutcome<String>, ApiError> {
    if !repository::subscription_exists_for_user(pool, id, user.id).await? {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 404,
            message: "Subscription not found".to_owned(),
        });
    }

    let file_name = format!("invoices/invoice_{id}.pdf");
    let invoice_url =
        storage_url(Some(&file_name), "", "").unwrap_or_else(|| format!("/storage/{file_name}"));
    Ok(ServiceOutcome::Ok(invoice_url))
}

pub async fn download_pay_per_view_invoice(
    pool: &MySqlPool,
    user: &AuthUser,
    id: u64,
) -> Result<ServiceOutcome<String>, ApiError> {
    if !repository::ppv_exists_for_user(pool, id, user.id).await? {
        return Ok(ServiceOutcome::ApiJsonError {
            status_code: 404,
            message: "Pay-per-view purchase not found".to_owned(),
        });
    }

    let file_name = format!("invoices/ppv_invoice_{id}.pdf");
    let invoice_url =
        storage_url(Some(&file_name), "", "").unwrap_or_else(|| format!("/storage/{file_name}"));
    Ok(ServiceOutcome::Ok(invoice_url))
}

fn authz_status_code(status: AuthzStatus) -> u16 {
    match status {
        AuthzStatus::Forbidden => 403,
        AuthzStatus::ServiceUnavailable => 503,
    }
}

async fn authorize_playback(
    pool: &MySqlPool,
    user: &AuthUser,
    content_id: &str,
    content_type: &str,
    profile_id: u64,
    geo: &GeoHeaderContext,
) -> Result<AuthzSuccess, AuthzFailure> {
    let eligible = repository::count_eligible_user(pool, user.id)
        .await
        .map_err(|_| AuthzFailure::forbidden("This account is not eligible for playback."))?;
    if eligible == 0 {
        return Err(AuthzFailure::forbidden(
            "This account is not eligible for playback.",
        ));
    }

    let profile = repository::find_user_profile(pool, profile_id, user.id)
        .await
        .map_err(|_| AuthzFailure::forbidden("The selected profile is unavailable."))?;
    let Some(profile) = profile else {
        return Err(AuthzFailure::forbidden(
            "The selected profile is unavailable.",
        ));
    };

    let device =
        repository::find_device_activity(pool, user.id, user.token_id, &profile.id.to_string())
            .await
            .map_err(|_| {
                AuthzFailure::forbidden(
                    "Select this profile on the current device before playback.",
                )
            })?;
    let Some(device) = device else {
        return Err(AuthzFailure::forbidden(
            "Select this profile on the current device before playback.",
        ));
    };

    let five_min_ago = Utc::now() - Duration::minutes(5);
    if device
        .last_activity
        .map(|t| t <= five_min_ago)
        .unwrap_or(true)
    {
        let _ = repository::touch_device_activity(pool, device.id).await;
    }

    if !matches!(content_type, "movie" | "tvshow" | "episode" | "video") {
        return Err(AuthzFailure::forbidden(
            "This content type is not available for playback.",
        ));
    }

    let content = repository::find_content_for_playback(pool, content_type, content_id)
        .await
        .map_err(|_| AuthzFailure::forbidden("This content is unavailable."))?;
    let Some(content) = content else {
        return Err(AuthzFailure::forbidden("This content is unavailable."));
    };

    assert_within_licensing_window(pool, &content, content_type).await?;
    assert_allowed_territories(pool, &content, content_type, geo).await?;

    if profile.is_child_profile.unwrap_or(0) == 1 && content.is_restricted.unwrap_or(0) == 1 {
        return Err(AuthzFailure::forbidden(
            "This title is not available for a child profile.",
        ));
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
        let purchased = repository::count_verified_ppv_purchase(
            pool,
            user.id,
            content.id,
            content_type,
            row_type,
        )
        .await
        .unwrap_or(0);

        if purchased > 0 {
            return Ok(AuthzSuccess { content, profile });
        }
        return Err(AuthzFailure::forbidden(
            "An active purchase is required to watch this title.",
        ));
    }

    if matches!(access.as_str(), "paid" | "premium" | "subscription") {
        let sub = repository::find_active_subscription_limit(pool, user.id)
            .await
            .map_err(|_| {
                AuthzFailure::forbidden("An active subscription with the required plan is needed.")
            })?;

        let subscriber_level = sub
            .as_ref()
            .and_then(|s| s.plan_level.or(s.sub_level))
            .unwrap_or(0);
        let required_level = content.plan_level.unwrap_or(0);

        if sub.is_some() && required_level > 0 && subscriber_level >= required_level {
            return Ok(AuthzSuccess { content, profile });
        }
        return Err(AuthzFailure::forbidden(
            "An active subscription with the required plan is needed.",
        ));
    }

    Err(AuthzFailure::forbidden(
        "This title does not have a valid access policy.",
    ))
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

    let mut windows = Vec::new();
    if content_type == "episode" {
        if let Some(parent_id) = content.entertainment_id {
            if let Ok(Some(w)) =
                repository::find_license_window(pool, "entertainment", &parent_id.to_string()).await
            {
                windows.push(w);
            }
        }
    }

    if let Ok(Some(w)) =
        repository::find_license_window(pool, mapped_type, &content.id.to_string()).await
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
            return Err(AuthzFailure::forbidden(
                "This title is outside its licensed playback window.",
            ));
        }
    }

    Ok(())
}

async fn assert_allowed_territories(
    pool: &MySqlPool,
    content: &ContentRow,
    content_type: &str,
    geo: &GeoHeaderContext,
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
        let codes = repository::find_license_territories(pool, lt, &lid)
            .await
            .unwrap_or_default();
        if !codes.is_empty() {
            policies.push(codes);
        }
    }

    if policies.is_empty() {
        return Ok(());
    }

    let resolved = resolve_trusted_country(pool, geo).await;
    for allowed in policies {
        match resolved.as_deref() {
            Some(cc) if allowed.iter().any(|c| c == cc) => {}
            _ => {
                return Err(AuthzFailure::forbidden(
                    "This title is not licensed for playback in this territory.",
                ));
            }
        }
    }

    Ok(())
}

async fn resolve_trusted_country(pool: &MySqlPool, geo: &GeoHeaderContext) -> Option<String> {
    let header_name = env::var("TRUSTED_GEO_COUNTRY_HEADER").ok()?;
    if header_name.trim().is_empty() {
        return None;
    }
    let cidrs = env::var("TRUSTED_GEO_PROXY_CIDRS").unwrap_or_default();
    if cidrs.trim().is_empty() {
        return None;
    }

    let remote_ip = geo.remote_ip?;
    let edge_trusted = cidrs
        .split(',')
        .any(|cidr| ip_in_cidr(remote_ip, cidr.trim()));
    if !edge_trusted {
        return None;
    }

    let code = geo
        .country_code_raw
        .as_deref()
        .map(|s| s.trim().to_ascii_uppercase())?;
    if code.len() != 2
        || !code.chars().all(|c| c.is_ascii_uppercase())
        || matches!(code.as_str(), "XX" | "T1" | "A1")
    {
        return None;
    }

    let exists = repository::count_active_country_by_code(pool, &code)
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
    let plan_type = repository::find_active_subscription_plan_type(pool, user_id).await?;

    Ok(plan_type.flatten().and_then(|pt| {
        crate::domains::auth::tv_qr::extract_integer_limit(&pt, "max-video-quality")
    }))
}

async fn concurrent_stream_limit(pool: &MySqlPool, user_id: u64) -> Result<i64, ApiError> {
    let plan_type = repository::find_active_subscription_plan_type(pool, user_id).await?;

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
    let mut tx = pool
        .begin()
        .await
        .map_err(|_| AuthzFailure::service_unavailable("Database error."))?;

    let account = repository::lock_user_eligibility(&mut tx, user.id)
        .await
        .map_err(|_| AuthzFailure::forbidden("This account is not eligible for playback."))?;

    let Some(account) = account else {
        return Err(AuthzFailure::forbidden(
            "This account is not eligible for playback.",
        ));
    };
    if account.status.unwrap_or(0) != 1 || account.is_banned.unwrap_or(0) != 0 {
        return Err(AuthzFailure::forbidden(
            "This account is not eligible for playback.",
        ));
    }

    let now = Utc::now();
    let expires_at = now + Duration::seconds(HEARTBEAT_TTL_SECONDS);

    let _ = repository::expire_stale_playback_sessions(&mut tx, user.id, now.naive_utc()).await;

    let active = repository::find_active_session_for_content(
        &mut tx,
        user.id,
        now.naive_utc(),
        user.token_id,
        profile_id,
        content_id,
        content_type,
    )
    .await
    .map_err(|_| AuthzFailure::service_unavailable("Failed to check playback session."))?;

    let session_id = if let Some((active_id, existing_sid)) = active {
        repository::refresh_playback_session_by_id(
            &mut tx,
            active_id,
            now.naive_utc(),
            expires_at.naive_utc(),
        )
        .await
        .map_err(|_| AuthzFailure::service_unavailable("Failed to update playback session."))?;
        existing_sid
    } else {
        let limit = concurrent_stream_limit(pool, user.id).await.unwrap_or(1);
        let active_count =
            repository::count_active_playback_sessions(&mut tx, user.id, now.naive_utc())
                .await
                .unwrap_or(0);

        if active_count >= limit {
            return Err(AuthzFailure::forbidden(
                "The simultaneous stream limit has been reached.",
            ));
        }

        let new_sid = Uuid::new_v4().to_string();
        repository::insert_playback_session(
            &mut tx,
            &new_sid,
            user.id,
            user.token_id,
            profile_id,
            content_id,
            content_type,
            now.naive_utc(),
            expires_at.naive_utc(),
        )
        .await
        .map_err(|_| AuthzFailure::service_unavailable("Failed to create playback session."))?;
        new_sid
    };

    tx.commit()
        .await
        .map_err(|_| AuthzFailure::service_unavailable("Failed to commit playback session."))?;

    Ok((session_id, expires_at))
}

async fn renew_playback_session(
    pool: &MySqlPool,
    user: &AuthUser,
    session_id: &str,
) -> Result<DateTime<Utc>, AuthzFailure> {
    let mut tx = pool
        .begin()
        .await
        .map_err(|_| AuthzFailure::service_unavailable("Database error."))?;

    let account = repository::lock_user_eligibility(&mut tx, user.id)
        .await
        .map_err(|_| AuthzFailure::forbidden("This account is not eligible for playback."))?;

    let Some(account) = account else {
        return Err(AuthzFailure::forbidden(
            "This account is not eligible for playback.",
        ));
    };
    if account.status.unwrap_or(0) != 1 || account.is_banned.unwrap_or(0) != 0 {
        return Err(AuthzFailure::forbidden(
            "This account is not eligible for playback.",
        ));
    }

    let now = Utc::now();
    let expires_at = now + Duration::seconds(HEARTBEAT_TTL_SECONDS);

    let rows_affected = repository::renew_playback_session_row(
        &mut tx,
        session_id,
        user.id,
        user.token_id,
        now.naive_utc(),
        expires_at.naive_utc(),
    )
    .await
    .map_err(|_| AuthzFailure::forbidden("Playback session has expired or was revoked."))?;

    if rows_affected != 1 {
        return Err(AuthzFailure::forbidden(
            "Playback session has expired or was revoked.",
        ));
    }

    tx.commit()
        .await
        .map_err(|_| AuthzFailure::service_unavailable("Database error."))?;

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
    let device_id = repository::find_device_id(pool, user.id, user.token_id).await?;
    repository::insert_diagnostic_event(
        pool,
        user.id,
        device_id,
        session_id,
        event_code,
        content_type,
        content_id,
        duration_ms,
        quality,
    )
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

    let tracks = repository::find_media_asset_tracks(pool, asset.id).await?;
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

    let rows = repository::find_stream_mappings(pool, content_type, content.id).await?;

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
    url_headers: &SignedUrlHeaders,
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
    if let Some(ref host) = url_headers.host {
        let proto = url_headers.proto.as_str();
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
