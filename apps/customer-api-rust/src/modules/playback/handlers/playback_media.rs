use crate::modules::playback::dash;
use base64::Engine;
use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use hmac::{Hmac, KeyInit, Mac};
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use sha2::Sha256;

use super::playback_sessions;

#[derive(db::FromRow)]
struct SessionRecord {
    user_id: i64,
    device_token_id: i64,
    profile_id: i64,
    content_id: String,
    content_type: String,
}

#[derive(db::FromRow)]
struct DeviceRecord {
    active_profile: Option<String>,
}

#[derive(db::FromRow)]
struct UserRecord {
    status: i64,
    is_banned: i64,
}

#[derive(db::FromRow)]
struct ProfileRecord {
    is_child_profile: Option<i64>,
}

#[derive(db::FromRow)]
struct AssetRecord {
    status: String,
    quality_status: Option<String>,
    disk: String,
    rendition_path: Option<String>,
    processing_provider: Option<String>,
    provider_video_id: Option<String>,
    drm_required: Option<i64>,
}

#[derive(db::FromRow)]
struct SettingRecord {
    name: String,
    val: Option<String>,
}

struct BunnyPlaybackSettings {
    enabled: bool,
    host: Option<String>,
    token_key: Option<String>,
    ttl: i64,
}

#[derive(db::FromRow)]
struct SubscriptionRecord {
    plan_type: Option<String>,
}

/// Serve a single signed local media asset only while its originating customer
/// session, device, profile, title, and entitlement remain active.
pub async fn show(Params((asset_id, file)): Params<(i64, String)>, request: Request) -> laravel::Result<Response> {
    let Some(relative_file) = normalize_relative_path(&file) else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    };
    let Some(session_id) = verify_temporary_signature(&request, Some((asset_id, &relative_file))) else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The protected media URL is invalid or expired.",
        ));
    };
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let Some(session) = db::table("playback_sessions")
        .select(["user_id", "device_token_id", "profile_id", "content_id", "content_type"])
        .filter(col("session_id").eq(session_id.as_str()))
        .filter(col("ended_at").is_null())
        .filter(col("expires_at").gt(now.as_str()))
        .first::<SessionRecord>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback session expired or revoked.",
        ));
    };
    let Some(device) = db::table("devices")
        .select(["active_profile"])
        .filter(col("user_id").eq(session.user_id))
        .filter(col("sanctum_token_id").eq(session.device_token_id))
        .filter(col("deleted_at").is_null())
        .first::<DeviceRecord>()
        .await?
    else {
        return Ok(error_response(StatusCode::FORBIDDEN, "Playback device was revoked."));
    };
    if device.active_profile.as_deref().and_then(|id| id.parse::<i64>().ok()) != Some(session.profile_id) {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback profile is no longer active on this device.",
        ));
    }
    let Some(user) = db::table("users")
        .select(["status", "is_banned"])
        .filter(col("id").eq(session.user_id))
        .filter(col("deleted_at").is_null())
        .first::<UserRecord>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback account is unavailable.",
        ));
    };
    if user.status != 1 || user.is_banned != 0 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback account is not eligible.",
        ));
    }
    let Some(profile) = db::table("user_multi_profiles")
        .select(["is_child_profile"])
        .filter(col("id").eq(session.profile_id))
        .filter(col("user_id").eq(session.user_id))
        .filter(col("deleted_at").is_null())
        .first::<ProfileRecord>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback profile is unavailable.",
        ));
    };
    let Some(content) = playback_sessions::playback_content(&session.content_id, &session.content_type).await? else {
        return Ok(error_response(StatusCode::FORBIDDEN, "This content is unavailable."));
    };
    if content.status != 1 || content.media_asset_id != Some(asset_id) {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Media is no longer assigned to this title.",
        ));
    }
    if profile.is_child_profile.unwrap_or_default() == 1 && content.is_restricted.unwrap_or_default() == 1 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title is not available for a child profile.",
        ));
    }
    if !playback_sessions::license_window_allows(&session.content_id, &session.content_type).await?
        || !playback_sessions::territory_policy_allows(&request, &session.content_id, &session.content_type).await?
        || !playback_sessions::has_playback_entitlement(
            session.user_id,
            &session.content_id,
            &session.content_type,
            &content,
        )
        .await?
    {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback entitlement expired or was revoked.",
        ));
    }
    let token_exists = db::table("personal_access_tokens")
        .filter(col("id").eq(session.device_token_id))
        .filter(col("tokenable_id").eq(session.user_id))
        .filter(col("tokenable_type").eq("App\\Models\\User"))
        .filter(col("expires_at").is_null() | col("expires_at").gt(now.as_str()))
        .count()
        .await?
        > 0;
    if !token_exists {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback device token was revoked.",
        ));
    }
    let Some(asset) = db::table("media_assets")
        .select([
            "status",
            "quality_status",
            "disk",
            "rendition_path",
            "processing_provider",
            "provider_video_id",
            "drm_required",
        ])
        .filter(col("id").eq(asset_id))
        .filter(col("deleted_at").is_null())
        .first::<AssetRecord>()
        .await?
    else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Media asset not found."));
    };
    if asset.status != "ready" || asset.quality_status.as_deref() != Some("approved") {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Only ready, quality-approved media is available for playback.",
        ));
    }
    if asset.processing_provider.as_deref() == Some("bunny") {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    }
    if crate::modules::playback::drm::required(asset.drm_required.unwrap_or_default() != 0, content.access.as_deref())
        && matches!(relative_file.as_str(), "master.m3u8" | "manifest.mpd")
    {
        return Ok(error_response(StatusCode::FORBIDDEN, "Protected manifest required."));
    }
    if asset.disk != "private" {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "This Rust media route currently serves only local private media.",
        ));
    }
    let Some(root) = asset
        .rendition_path
        .as_deref()
        .map(|path| path.trim_matches('/'))
        .filter(|path| !path.is_empty())
    else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Media rendition is unavailable."));
    };
    let maximum_quality = maximum_video_quality(session.user_id).await?;
    if maximum_quality
        .is_some_and(|maximum| requested_path_quality(&relative_file).is_some_and(|requested| requested > maximum))
    {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This plan does not allow the requested video quality.",
        ));
    }

    let suffix = relative_file
        .rsplit('.')
        .next()
        .unwrap_or_default()
        .to_ascii_lowercase();
    if matches!(suffix.as_str(), "m3u8" | "mpd") {
        let object_path = format!("{root}/{relative_file}");
        let bytes = match laravel::storage::disk("private")?
            .get_with_limit(&object_path, 8 * 1024 * 1024)
            .await
        {
            Ok(bytes) => bytes,
            Err(_) => return Ok(error_response(StatusCode::NOT_FOUND, "Media manifest not found.")),
        };
        let Ok(manifest) = String::from_utf8(bytes.to_vec()) else {
            return Ok(error_response(StatusCode::NOT_FOUND, "Media manifest is invalid."));
        };
        let (rewritten, mime) = if suffix == "mpd" {
            let Some(xml) = sign_mpd(&manifest, maximum_quality, |file| {
                let scope = if file.contains('$') { Some(dash::descriptor(&manifest, file)?) } else { None };
                sign_scoped_url(&request, asset_id, file, &session_id, scope.as_deref()).ok()
            }) else {
                return Ok(error_response(StatusCode::UNPROCESSABLE_ENTITY, "Unsupported DASH package or quality."));
            };
            (xml, "application/dash+xml")
        } else {
            (rewrite_hls_manifest(&request, &manifest, &relative_file, asset_id, &session_id, maximum_quality)?,
                "application/vnd.apple.mpegurl")
        };
        let mut response = Response::new(laravel::axum::body::Body::from(rewritten));
        *response.status_mut() = StatusCode::OK;
        response
            .headers_mut()
            .insert("content-type", mime.parse().unwrap());
        response
            .headers_mut()
            .insert("cache-control", "private, no-store, max-age=0".parse().unwrap());
        response
            .headers_mut()
            .insert("x-content-type-options", "nosniff".parse().unwrap());
        return Ok(response);
    }

    let object_path = format!("{root}/{relative_file}");
    let content_type = match suffix.as_str() {
        "m4s" => "video/iso.segment",
        "mp4" => "video/mp4",
        "ts" => "video/mp2t",
        "m4a" | "aac" => "audio/mp4",
        "vtt" | "webvtt" => "text/vtt",
        _ => "application/octet-stream",
    };
    let mut response = laravel::storage::disk("private")?
        .response(&object_path)?
        .content_type(content_type)
        .into_response();
    response
        .headers_mut()
        .insert("cache-control", "private, no-store, max-age=0".parse().unwrap());
    Ok(response)
}

/// Fetch and filter a Bunny master playlist only after validating the same signed
/// playback session, account, device, profile, title, and entitlement as local media.
pub async fn bunny_manifest(Params((asset_id,)): Params<(i64,)>, request: Request) -> laravel::Result<Response> {
    let Some(session_id) = verify_temporary_signature(&request, None) else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The protected media URL is invalid or expired.",
        ));
    };
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let Some(session) = db::table("playback_sessions")
        .select(["user_id", "device_token_id", "profile_id", "content_id", "content_type"])
        .filter(col("session_id").eq(session_id.as_str()))
        .filter(col("ended_at").is_null())
        .filter(col("expires_at").gt(now.as_str()))
        .first::<SessionRecord>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback session expired or revoked.",
        ));
    };
    let Some(device) = db::table("devices")
        .select(["active_profile"])
        .filter(col("user_id").eq(session.user_id))
        .filter(col("sanctum_token_id").eq(session.device_token_id))
        .filter(col("deleted_at").is_null())
        .first::<DeviceRecord>()
        .await?
    else {
        return Ok(error_response(StatusCode::FORBIDDEN, "Playback device was revoked."));
    };
    if device.active_profile.as_deref().and_then(|id| id.parse::<i64>().ok()) != Some(session.profile_id) {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback profile is no longer active on this device.",
        ));
    }
    let Some(user) = db::table("users")
        .select(["status", "is_banned"])
        .filter(col("id").eq(session.user_id))
        .filter(col("deleted_at").is_null())
        .first::<UserRecord>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback account is unavailable.",
        ));
    };
    if user.status != 1 || user.is_banned != 0 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback account is not eligible.",
        ));
    }
    let Some(profile) = db::table("user_multi_profiles")
        .select(["is_child_profile"])
        .filter(col("id").eq(session.profile_id))
        .filter(col("user_id").eq(session.user_id))
        .filter(col("deleted_at").is_null())
        .first::<ProfileRecord>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback profile is unavailable.",
        ));
    };
    let Some(content) = playback_sessions::playback_content(&session.content_id, &session.content_type).await? else {
        return Ok(error_response(StatusCode::FORBIDDEN, "This content is unavailable."));
    };
    if content.status != 1 || content.media_asset_id != Some(asset_id) {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Media is no longer assigned to this title.",
        ));
    }
    if profile.is_child_profile.unwrap_or_default() == 1 && content.is_restricted.unwrap_or_default() == 1 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title is not available for a child profile.",
        ));
    }
    if !playback_sessions::license_window_allows(&session.content_id, &session.content_type).await?
        || !playback_sessions::territory_policy_allows(&request, &session.content_id, &session.content_type).await?
        || !playback_sessions::has_playback_entitlement(
            session.user_id,
            &session.content_id,
            &session.content_type,
            &content,
        )
        .await?
    {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback entitlement expired or was revoked.",
        ));
    }
    let token_exists = db::table("personal_access_tokens")
        .filter(col("id").eq(session.device_token_id))
        .filter(col("tokenable_id").eq(session.user_id))
        .filter(col("tokenable_type").eq("App\\Models\\User"))
        .filter(col("expires_at").is_null() | col("expires_at").gt(now.as_str()))
        .count()
        .await?
        > 0;
    if !token_exists {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback device token was revoked.",
        ));
    }
    let Some(asset) = db::table("media_assets")
        .select([
            "status",
            "quality_status",
            "disk",
            "rendition_path",
            "processing_provider",
            "provider_video_id",
            "drm_required",
        ])
        .filter(col("id").eq(asset_id))
        .filter(col("deleted_at").is_null())
        .first::<AssetRecord>()
        .await?
    else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Media asset not found."));
    };
    if asset.status != "ready"
        || asset.quality_status.as_deref() != Some("approved")
        || asset.processing_provider.as_deref() != Some("bunny")
        || asset.drm_required.unwrap_or_default() != 0
    {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Bunny media is not ready for playback.",
        ));
    }
    let Some(video_id) = asset.provider_video_id.as_deref().filter(|id| !id.trim().is_empty()) else {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Bunny video identity is missing.",
        ));
    };

    let settings = bunny_playback_settings().await?;
    if !settings.enabled {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Bunny playback is disabled.",
        ));
    }
    let Some(host) = settings.host.filter(|host| valid_bunny_host(host)) else {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Bunny playback is not configured.",
        ));
    };
    let Some(token_key) = settings.token_key else {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Bunny playback is not configured.",
        ));
    };
    let max_height = maximum_video_quality(session.user_id).await?.unwrap_or(2160);
    let ttl = settings.ttl.clamp(30, 3600);
    let master_url = sign_bunny_url(&host, &token_key, video_id, "playlist.m3u8", "", 60)?;
    let response = reqwest::Client::builder()
        .connect_timeout(std::time::Duration::from_secs(5))
        .timeout(std::time::Duration::from_secs(10))
        .build()
        .map_err(|error| laravel::Error::msg(format!("Could not initialize Bunny playback client: {error}")))?
        .get(master_url)
        .send()
        .await
        .map_err(|_| laravel::Error::msg("Bunny playback manifest request failed."))?;
    if !response.status().is_success() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Bunny playback manifest is unavailable.",
        ));
    }
    if response.content_length().is_some_and(|length| length > 8 * 1024 * 1024) {
        return Ok(error_response(
            StatusCode::BAD_GATEWAY,
            "Bunny playback manifest is too large.",
        ));
    }
    let manifest = response
        .text()
        .await
        .map_err(|_| laravel::Error::msg("Bunny playback manifest is not valid text."))?;
    if manifest.len() > 8 * 1024 * 1024 {
        return Ok(error_response(
            StatusCode::BAD_GATEWAY,
            "Bunny playback manifest is too large.",
        ));
    }
    let Some(filtered) = filter_bunny_master_playlist(&manifest, &host, &token_key, video_id, max_height, ttl) else {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "No Bunny rendition is available at the plan's maximum quality.",
        ));
    };
    let mut response = Response::new(laravel::axum::body::Body::from(filtered));
    *response.status_mut() = StatusCode::OK;
    response
        .headers_mut()
        .insert("content-type", "application/vnd.apple.mpegurl".parse().unwrap());
    response
        .headers_mut()
        .insert("cache-control", "private, no-store, max-age=0".parse().unwrap());
    response
        .headers_mut()
        .insert("x-content-type-options", "nosniff".parse().unwrap());
    Ok(response)
}

fn verify_temporary_signature(request: &Request, media: Option<(i64, &str)>) -> Option<String> {
    let query = request.uri().query()?;
    let mut expires = None;
    let mut session_id = None;
    let mut signature = None;
    let mut template = None;
    for pair in query.split('&') {
        let (key, value) = pair.split_once('=')?;
        match key {
            "expires" => expires = value.parse::<u64>().ok(),
            "sessionId" => session_id = Some(value.to_owned()),
            "signature" => signature = Some(value.to_owned()),
            "dash" if template.is_none() && value.len() <= 4096 => template = Some(value),
            _ => return None,
        }
    }
    let expires = expires?;
    let signature = signature?;
    let session_id = session_id?;
    let now = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .ok()?
        .as_secs();
    if expires <= now
        || expires > now + 3600
        || session_id.len() != 36
        || !signature.bytes().all(|b| b.is_ascii_hexdigit())
    {
        return None;
    }
    let host = request.header("host")?.trim();
    let scheme = request
        .header("x-forwarded-proto")
        .and_then(|value| value.split(',').next())
        .map(str::trim)
        .filter(|value| matches!(*value, "http" | "https"))
        .unwrap_or("http");
    let path = request.uri().path();
    let payload = if let Some(encoded) = template {
        let (asset_id, _) = media?;
        format!("dash-v1:{scheme}://{host}/api/v3/playback/media/{asset_id}?expires={expires}&sessionId={session_id}&dash={encoded}")
    } else {
        format!("{scheme}://{host}{path}?expires={expires}&sessionId={session_id}")
    };
    let key = std::env::var("APP_KEY").ok()?;
    let mut mac = Hmac::<Sha256>::new_from_slice(key.as_bytes()).ok()?;
    mac.update(payload.as_bytes());
    let provided = hex::decode(signature).ok()?;
    mac.verify_slice(&provided).ok()?;
    if let Some(encoded) = template {
        let (_, file) = media?;
        if !dash::accepts(encoded, file) { return None; }
    }
    Some(session_id)
}

async fn bunny_playback_settings() -> laravel::Result<BunnyPlaybackSettings> {
    let rows: Vec<SettingRecord> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in([
            "bunny_enabled",
            "bunny_cdn_hostname",
            "bunny_token_auth_key",
            "bunny_playback_token_ttl",
        ]))
        .get()
        .await?;
    let values: std::collections::HashMap<String, Option<String>> =
        rows.into_iter().map(|row| (row.name, row.val)).collect();
    let env_or_setting = |key: &str, env_key: &str| {
        values
            .get(key)
            .and_then(|value| value.clone())
            .filter(|value| !value.trim().is_empty())
            .or_else(|| std::env::var(env_key).ok().filter(|value| !value.trim().is_empty()))
    };
    let enabled = env_or_setting("bunny_enabled", "BUNNY_STREAM_ENABLED")
        .as_deref()
        .is_some_and(is_enabled_value);
    let host = env_or_setting("bunny_cdn_hostname", "BUNNY_STREAM_CDN_HOSTNAME")
        .or_else(|| std::env::var("BUNNY_CDN_HOSTNAME").ok());
    let token_key = if let Some(encrypted) = values
        .get("bunny_token_auth_key")
        .and_then(|value| value.as_deref())
        .filter(|value| !value.trim().is_empty())
    {
        std::env::var("APP_KEY")
            .ok()
            .and_then(|app_key| crate::config::laravel_encryption::decrypt_string(encrypted, &app_key).ok())
    } else {
        std::env::var("BUNNY_STREAM_TOKEN_AUTH_KEY")
            .ok()
            .filter(|value| !value.trim().is_empty())
    };
    let ttl = env_or_setting("bunny_playback_token_ttl", "BUNNY_STREAM_PLAYBACK_TOKEN_TTL")
        .and_then(|value| value.parse::<i64>().ok())
        .unwrap_or(300);
    Ok(BunnyPlaybackSettings {
        enabled,
        host,
        token_key,
        ttl,
    })
}

pub(crate) async fn bunny_is_configured() -> laravel::Result<bool> {
    let settings = bunny_playback_settings().await?;
    Ok(settings.enabled
        && settings.host.as_deref().is_some_and(valid_bunny_host)
        && settings.token_key.as_deref().is_some_and(|key| !key.trim().is_empty()))
}

fn is_enabled_value(value: &str) -> bool {
    matches!(value.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
}

fn valid_bunny_host(host: &str) -> bool {
    !host.is_empty()
        && host.len() <= 253
        && !host.contains("..")
        && host
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'.' | b'-'))
}

fn sign_bunny_url(
    host: &str,
    token_key: &str,
    video_id: &str,
    resource: &str,
    directory: &str,
    ttl_seconds: i64,
) -> laravel::Result<String> {
    if !valid_bunny_host(host)
        || video_id.is_empty()
        || !video_id
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || byte == b'-')
    {
        return Err(laravel::Error::msg("Bunny playback configuration is invalid."));
    }
    let resource = resource.trim_start_matches('/');
    if resource.is_empty()
        || resource
            .split('/')
            .any(|part| part.is_empty() || part == "." || part == "..")
        || resource.contains(['?', '#', '\\', '\0'])
    {
        return Err(laravel::Error::msg("Bunny media path is invalid."));
    }
    let token_path = format!("/{video_id}/{directory}");
    let token_path = if token_path.ends_with('/') {
        token_path
    } else {
        format!("{token_path}/")
    };
    let expires = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map_err(|_| laravel::Error::msg("System clock unavailable."))?
        .as_secs()
        + ttl_seconds.clamp(30, 3600) as u64;
    let mut mac = Hmac::<Sha256>::new_from_slice(token_key.as_bytes())
        .map_err(|_| laravel::Error::msg("Bunny playback token key is invalid."))?;
    mac.update(format!("{token_path}{expires}").as_bytes());
    let signature = URL_SAFE_NO_PAD.encode(mac.finalize().into_bytes());
    let encoded_token_path = percent_encode(token_path.as_bytes());
    Ok(format!(
        "https://{host}/bcdn_token=HS256-{signature}&expires={expires}&token_path={encoded_token_path}/{video_id}/{resource}"
    ))
}

fn filter_bunny_master_playlist(
    manifest: &str,
    host: &str,
    token_key: &str,
    video_id: &str,
    max_height: i64,
    ttl_seconds: i64,
) -> Option<String> {
    if !manifest.lines().next()?.trim().starts_with("#EXTM3U") {
        return None;
    }
    let lines: Vec<&str> = manifest.lines().collect();
    let mut output = Vec::new();
    let mut pending_stream: Option<(bool, &str)> = None;
    let mut allowed_variants = 0;
    let mut index = 0;
    while index < lines.len() {
        let line = lines[index];
        let trimmed = line.trim();
        if let Some((allowed, stream_info)) = pending_stream {
            if trimmed.is_empty() || trimmed.starts_with('#') {
                if allowed {
                    output.push(stream_info.to_owned());
                    output.push(line.to_owned());
                }
                index += 1;
                continue;
            }
            if allowed {
                let signed = sign_bunny_variant(host, token_key, video_id, trimmed, ttl_seconds)?;
                output.push(stream_info.to_owned());
                output.push(signed);
                allowed_variants += 1;
            }
            pending_stream = None;
            index += 1;
            continue;
        }
        if trimmed.starts_with("#EXT-X-STREAM-INF:") {
            let height = parse_variant_height(trimmed);
            pending_stream = Some((height.is_some_and(|height| height <= max_height), line));
            index += 1;
            continue;
        }
        if trimmed.starts_with("#EXT-X-MEDIA:") {
            output.push(rewrite_bunny_uri_attribute(
                line,
                host,
                token_key,
                video_id,
                ttl_seconds,
            )?);
        } else if !trimmed.is_empty() && !trimmed.starts_with('#') {
            // A master playlist URI without a preceding STREAM-INF is not a valid rendition entry.
            return None;
        } else {
            output.push(line.to_owned());
        }
        index += 1;
    }
    (allowed_variants > 0).then(|| output.join("\n"))
}

fn parse_variant_height(stream_info: &str) -> Option<i64> {
    let resolution = stream_info.split("RESOLUTION=").nth(1)?;
    let dimensions = resolution.split([',', ' ']).next()?;
    dimensions.split_once('x')?.1.parse().ok()
}

fn sign_bunny_variant(host: &str, token_key: &str, video_id: &str, uri: &str, ttl_seconds: i64) -> Option<String> {
    if uri.contains("://") || uri.contains(['?', '#', '\\', '\0']) || uri.starts_with('/') {
        return None;
    }
    let path = uri.split('/').collect::<Vec<_>>();
    if path
        .iter()
        .any(|segment| segment.is_empty() || *segment == "." || *segment == "..")
    {
        return None;
    }
    let directory = path
        .iter()
        .take(path.len().saturating_sub(1))
        .copied()
        .collect::<Vec<_>>()
        .join("/");
    let token_path = if directory.is_empty() { String::new() } else { directory };
    sign_bunny_url(host, token_key, video_id, uri, &token_path, ttl_seconds).ok()
}

fn rewrite_bunny_uri_attribute(
    line: &str,
    host: &str,
    token_key: &str,
    video_id: &str,
    ttl_seconds: i64,
) -> Option<String> {
    let start = line.find("URI=\"")? + 5;
    let end = start + line[start..].find('"')?;
    let signed = sign_bunny_variant(host, token_key, video_id, &line[start..end], ttl_seconds)?;
    Some(format!("{}{}{}", &line[..start], signed, &line[end..]))
}

fn percent_encode(value: &[u8]) -> String {
    value
        .iter()
        .map(|byte| {
            if byte.is_ascii_alphanumeric() || matches!(*byte, b'-' | b'_' | b'.' | b'~') {
                (*byte as char).to_string()
            } else {
                format!("%{byte:02X}")
            }
        })
        .collect::<String>()
}

// Local MPD paths only. Keep timeline and format placeholders intact.
fn sign_mpd(
    xml: &str,
    limit: Option<i64>,
    mut sign: impl FnMut(&str) -> Option<String>,
) -> Option<String> {
    if !(xml.contains("<SegmentTemplate") || (xml.contains("<SegmentList") && xml.contains("<SegmentURL")))
        || ["<BaseURL", "<SegmentBase", "<!DOCTYPE", "xlink:", "<Location", "index="]
            .iter().any(|tag| xml.contains(*tag))
    {
        return None;
    }
    if let Some(max) = limit {
        let heights = regex::Regex::new(r#"\bheight\s*=\s*["']([0-9]+)["']"#).ok()?;
        if !heights.is_match(xml) || heights.captures_iter(xml).any(|m| {
            m[1].parse::<i64>().map_or(true, |h| h > max)
        }) {
            return None;
        }
    }
    let attr = regex::Regex::new(r#"\b(?:sourceURL|media|initialization)\s*=\s*["']([^"']+)["']"#).ok()?;
    let mut output = String::new();
    let mut cursor = 0;
    for caps in attr.captures_iter(xml) {
        let value = caps.get(1)?;
        let file = normalize_relative_path(value.as_str())?;
        if (!file.contains('$') && !file.bytes().all(|b| b.is_ascii_alphanumeric() || b"-_./".contains(&b)))
            || !file.ends_with(".m4s") && !file.ends_with(".mp4")
        {
            return None;
        }
        output.push_str(&xml[cursor..value.start()]);
        output.push_str(&sign(&file)?.replace('&', "&amp;"));
        cursor = value.end();
    }
    if cursor == 0 { return None; }
    output.push_str(&xml[cursor..]);
    Some(output)
}

#[cfg(test)]
mod segment_tests {
    use super::sign_mpd;

    #[test]
    fn preserves_segment_timeline_and_templates() {
        let xml = r#"<MPD type="dynamic"><Representation id="v1" height="720"><SegmentTemplate initialization="init-$RepresentationID$.mp4" media="s-$Time$.m4s"><SegmentTimeline><S t="1" d="2"/></SegmentTimeline></SegmentTemplate></Representation></MPD>"#;
        let out = sign_mpd(xml, Some(720), |file| {
            let encoded = super::dash::descriptor(xml, file)?;
            Some(format!("{file}?dash={encoded}&sig=x"))
        }).unwrap();
        assert!(out.contains("init-$RepresentationID$.mp4?dash="));
        assert!(out.contains("s-$Time$.m4s?dash="));
        assert!(out.contains("<SegmentTimeline>"));
        assert_eq!(out.matches("&amp;sig=x").count(), 2);
    }

    #[test]
    fn signs_explicit_local_segments_and_rejects_unsupported_packages() {
        let xml = r#"<Representation height="720"><SegmentList><Initialization sourceURL="init.mp4"/><SegmentURL media="a/1.m4s"/></SegmentList></Representation>"#;
        let signed = sign_mpd(xml, Some(720), |f| Some(format!("{f}?id=1&sig=x"))).unwrap();
        assert_eq!(signed.matches("&amp;sig=x").count(), 2);
        assert!(sign_mpd(xml, Some(480), |_| Some(String::new())).is_none());
        assert!(sign_mpd(&xml.replace("a/", "../"), None, |_| Some(String::new())).is_none());
        assert!(sign_mpd("<SegmentTemplate/>", None, |_| Some(String::new())).is_none());
    }
}

fn rewrite_hls_manifest(
    request: &Request,
    manifest: &str,
    relative_file: &str,
    asset_id: i64,
    session_id: &str,
    maximum_quality: Option<i64>,
) -> laravel::Result<String> {
    let base = relative_file
        .rsplit_once('/')
        .map_or_else(String::new, |(base, _)| base.to_owned());
    let mut output = Vec::new();
    let is_master = matches!(
        relative_file.rsplit('/').next(),
        Some("master.m3u8" | "drm_master.m3u8")
    );
    let mut skip_variant_uri = false;
    for line in manifest.lines() {
        let trimmed = line.trim();
        if skip_variant_uri {
            if trimmed.is_empty() || trimmed.starts_with('#') {
                continue;
            }
            skip_variant_uri = false;
            continue;
        }
        if is_master && maximum_quality.is_some() && trimmed.starts_with("#EXT-X-STREAM-INF:") {
            let height = trimmed
                .split("RESOLUTION=")
                .nth(1)
                .and_then(|resolution| resolution.split(['x', ',']).nth(1))
                .and_then(|value| {
                    value
                        .trim_end_matches(|c: char| !c.is_ascii_digit())
                        .parse::<i64>()
                        .ok()
                });
            skip_variant_uri = height.is_some_and(|height| height > maximum_quality.unwrap_or(i64::MAX));
            if skip_variant_uri {
                continue;
            }
        }
        if trimmed.is_empty() || trimmed.starts_with('#') {
            if trimmed.starts_with('#') && trimmed.contains("URI=\"") {
                let rewritten = rewrite_uri_attribute(request, line, &base, asset_id, session_id)?;
                output.push(rewritten);
            } else {
                output.push(line.to_owned());
            }
            continue;
        }
        let child = join_relative(&base, trimmed).ok_or_else(|| laravel::Error::msg("Invalid HLS child path."))?;
        output.push(sign_media_url(request, asset_id, &child, session_id)?);
    }
    Ok(output.join("\n"))
}

fn rewrite_uri_attribute(
    request: &Request,
    line: &str,
    base: &str,
    asset_id: i64,
    session_id: &str,
) -> laravel::Result<String> {
    let Some(start) = line.find("URI=\"") else {
        return Ok(line.to_owned());
    };
    let value_start = start + 5;
    let Some(relative_end) = line[value_start..].find('"') else {
        return Ok(line.to_owned());
    };
    let value_end = value_start + relative_end;
    // Leave inline initialization data and FairPlay key identifiers unchanged.
    if (line.starts_with("#EXT-X-KEY:") || line.starts_with("#EXT-X-SESSION-KEY:"))
        && (line[value_start..value_end].starts_with("data:") || line[value_start..value_end].starts_with("skd://"))
    {
        return Ok(line.to_owned());
    }
    let child = join_relative(base, &line[value_start..value_end])
        .ok_or_else(|| laravel::Error::msg("Invalid HLS URI path."))?;
    let signed = sign_media_url(request, asset_id, &child, session_id)?;
    Ok(format!("{}{}{}", &line[..value_start], signed, &line[value_end..]))
}

fn join_relative(base: &str, child: &str) -> Option<String> {
    if child.contains(['?', '#', '\\', '\0']) || child.contains("://") || child.starts_with('/') {
        return None;
    }
    let joined = if base.is_empty() {
        child.to_owned()
    } else {
        format!("{base}/{child}")
    };
    normalize_relative_path(&joined)
}

fn normalize_relative_path(path: &str) -> Option<String> {
    if path.is_empty() || path.len() > 1024 || path.contains(['?', '#', '\\', '\0']) || path.starts_with('/') {
        return None;
    }
    let segments: Vec<&str> = path.split('/').collect();
    if segments
        .iter()
        .any(|segment| segment.is_empty() || *segment == "." || *segment == "..")
    {
        return None;
    }
    let extension = segments.last()?.rsplit('.').next()?.to_ascii_lowercase();
    if !matches!(
        extension.as_str(),
        "m3u8" | "mpd" | "ts" | "m4s" | "mp4" | "m4a" | "aac" | "vtt" | "webvtt"
    ) {
        return None;
    }
    Some(path.to_owned())
}

fn sign_media_url(request: &Request, asset_id: i64, file: &str, session_id: &str) -> laravel::Result<String> {
    sign_scoped_url(request, asset_id, file, session_id, None)
}

fn sign_scoped_url(request: &Request, asset_id: i64, file: &str, session_id: &str, scope: Option<&str>) -> laravel::Result<String> {
    let key = std::env::var("APP_KEY")
        .ok()
        .filter(|value| !value.trim().is_empty())
        .ok_or_else(|| laravel::Error::msg("Protected playback signing is not configured."))?;
    let host = request
        .header("host")
        .filter(|value| !value.trim().is_empty())
        .ok_or_else(|| laravel::Error::msg("Playback request host is unavailable."))?;
    let scheme = request
        .header("x-forwarded-proto")
        .and_then(|value| value.split(',').next())
        .map(str::trim)
        .filter(|value| matches!(*value, "http" | "https"))
        .unwrap_or("http");
    let expires = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map_err(|_| laravel::Error::msg("System clock unavailable."))?
        .as_secs()
        + 110;
    let path = format!("/api/v3/playback/media/{asset_id}/{file}");
    let mut query = format!("expires={expires}&sessionId={session_id}");
    let payload = if let Some(encoded) = scope {
        query.push_str("&dash=");
        query.push_str(encoded);
        format!("dash-v1:{scheme}://{host}/api/v3/playback/media/{asset_id}?{query}")
    } else {
        format!("{scheme}://{host}{path}?{query}")
    };
    let mut mac = Hmac::<Sha256>::new_from_slice(key.as_bytes())
        .map_err(|_| laravel::Error::msg("Playback signing key is invalid."))?;
    mac.update(payload.as_bytes());
    let signature = hex::encode(mac.finalize().into_bytes());
    Ok(format!("{scheme}://{host}{path}?{query}&signature={signature}"))
}

async fn maximum_video_quality(user_id: i64) -> laravel::Result<Option<i64>> {
    let subscription: Option<SubscriptionRecord> = db::table("subscriptions")
        .select(["plan_type"])
        .filter(col("user_id").eq(user_id))
        .filter(col("status").is_in(["active", "scheduled"]))
        .filter(db::raw!("(start_date IS NULL OR start_date <= CURRENT_TIMESTAMP)"))
        .filter(db::raw!("(end_date IS NULL OR end_date > CURRENT_TIMESTAMP)"))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .first()
        .await?;
    Ok(subscription.and_then(|row| parse_maximum_video_quality(row.plan_type)))
}

fn parse_maximum_video_quality(plan_type: Option<String>) -> Option<i64> {
    fn find(value: &Value) -> Option<i64> {
        match value {
            Value::Object(object) => {
                if object.get("slug").and_then(Value::as_str) == Some("max-video-quality") {
                    let enabled = object
                        .get("limitation_value")
                        .is_some_and(|value| value == true || value.as_i64() == Some(1));
                    if enabled {
                        let limit = object.get("limit")?;
                        let limit = limit.get("value").unwrap_or(limit);
                        return limit.as_i64().or_else(|| limit.as_str()?.parse().ok());
                    }
                }
                object.values().find_map(find)
            }
            Value::Array(items) => items.iter().find_map(find),
            _ => None,
        }
    }
    find(&serde_json::from_str(&plan_type?).ok()?)
}

fn requested_path_quality(path: &str) -> Option<i64> {
    for segment in path.split('/') {
        let lower = segment.to_ascii_lowercase();
        for height in [480, 720, 1080, 1440, 2160] {
            if lower.contains(&format!("{height}p")) {
                return Some(height);
            }
        }
    }
    None
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{
        filter_bunny_master_playlist, normalize_relative_path, parse_maximum_video_quality, requested_path_quality,
        sign_bunny_variant, valid_bunny_host,
    };
    use serde_json::json;

    #[test]
    fn rejects_traversal_and_unsupported_media_paths() {
        assert!(normalize_relative_path("720p/segment-1.m4s").is_some());
        assert!(normalize_relative_path("../private/master.m3u8").is_none());
        assert!(normalize_relative_path("/master.m3u8").is_none());
        assert!(normalize_relative_path("master.m3u8?signature=x").is_none());
        assert!(normalize_relative_path("secret.php").is_none());
    }

    #[test]
    fn reads_quality_limits_only_when_the_limitation_is_enabled() {
        let enabled = json!([{ "slug": "max-video-quality", "limitation_value": 1, "limit": { "value": 720 } }]);
        let disabled = json!([{ "slug": "max-video-quality", "limitation_value": 0, "limit": { "value": 720 } }]);
        assert_eq!(parse_maximum_video_quality(Some(enabled.to_string())), Some(720));
        assert_eq!(parse_maximum_video_quality(Some(disabled.to_string())), None);
        assert_eq!(requested_path_quality("renditions/1080p/video.m3u8"), Some(1080));
        assert_eq!(requested_path_quality("renditions/auto/video.m3u8"), None);
    }

    #[test]
    fn filters_bunny_master_to_the_plan_limit_and_signs_the_variant_path() {
        let master = "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=900000,RESOLUTION=640x360\n360p/playlist.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=2800000,RESOLUTION=1920x1080\n1080p/playlist.m3u8\n";
        let result =
            filter_bunny_master_playlist(master, "cdn.example.com", "token-key", "video-id", 720, 300).unwrap();

        assert!(result.contains("360p/playlist.m3u8"));
        assert!(result.contains("bcdn_token=HS256-"));
        assert!(result.contains("token_path=%2Fvideo-id%2F360p%2F"), "{result}");
        assert!(!result.contains("1080p/playlist.m3u8"));
    }

    #[test]
    fn rejects_unsafe_bunny_playlist_uris_and_hosts() {
        assert!(sign_bunny_variant("cdn.example.com", "key", "video-id", "../secret.m3u8", 300).is_none());
        assert!(sign_bunny_variant("cdn.example.com", "key", "video-id", "https://evil.example/a.m3u8", 300).is_none());
        assert!(!valid_bunny_host("https://cdn.example.com/path"));
        assert!(!valid_bunny_host("127.0.0.1:8080"));
    }

    #[test]
    fn refuses_bunny_masters_without_any_allowed_resolution() {
        let master = "#EXTM3U\n#EXT-X-STREAM-INF:RESOLUTION=1920x1080\n1080p/playlist.m3u8\n";
        assert!(filter_bunny_master_playlist(master, "cdn.example.com", "key", "video-id", 720, 300).is_none());
    }
}
