use hmac::{Hmac, KeyInit, Mac};
use laravel::prelude::*;
use sha2::Sha256;

pub(super) fn signed_playback_media_url(
    request: &Request,
    asset_id: i64,
    format: &str,
    session_id: &str,
    protected: bool,
) -> laravel::Result<String> {
    let key = std::env::var("APP_KEY")
        .ok()
        .filter(|key| !key.trim().is_empty())
        .ok_or_else(|| laravel::Error::msg("Protected playback URL signing is not configured."))?;
    let host = request
        .header("host")
        .filter(|host| !host.trim().is_empty())
        .ok_or_else(|| laravel::Error::msg("The playback request host is unavailable."))?;
    let scheme = request
        .header("x-forwarded-proto")
        .and_then(|value| value.split(',').next())
        .map(str::trim)
        .filter(|value| matches!(*value, "http" | "https"))
        .unwrap_or("http");
    let now = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map_err(|_| laravel::Error::msg("The system clock is unavailable."))?
        .as_secs();
    let expires = now + 110;
    let file = if protected && format == "dash" {
        "drm_manifest.mpd"
    } else if protected {
        "drm_master.m3u8"
    } else if format == "dash" {
        "manifest.mpd"
    } else {
        "master.m3u8"
    };
    let path = format!("/api/v3/playback/media/{asset_id}/{file}");
    // Laravel's URL generator sorts query parameters before signing.
    let query = format!("expires={expires}&sessionId={session_id}");
    let payload = format!("{scheme}://{host}{path}?{query}");
    let mut mac = Hmac::<Sha256>::new_from_slice(key.as_bytes())
        .map_err(|_| laravel::Error::msg("The playback URL signing key is invalid."))?;
    mac.update(payload.as_bytes());
    let signature = hex::encode(mac.finalize().into_bytes());
    Ok(format!("{scheme}://{host}{path}?{query}&signature={signature}"))
}

pub(super) fn signed_bunny_manifest_url(request: &Request, asset_id: i64, session_id: &str) -> laravel::Result<String> {
    let key = std::env::var("APP_KEY")
        .ok()
        .filter(|key| !key.trim().is_empty())
        .ok_or_else(|| laravel::Error::msg("Protected playback URL signing is not configured."))?;
    let host = request
        .header("host")
        .filter(|host| !host.trim().is_empty())
        .ok_or_else(|| laravel::Error::msg("The playback request host is unavailable."))?;
    let scheme = request
        .header("x-forwarded-proto")
        .and_then(|value| value.split(',').next())
        .map(str::trim)
        .filter(|value| matches!(*value, "http" | "https"))
        .unwrap_or("http");
    let now = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map_err(|_| laravel::Error::msg("The system clock is unavailable."))?
        .as_secs();
    let expires = now + 110;
    let path = format!("/api/v3/playback/bunny-manifest/{asset_id}");
    let query = format!("expires={expires}&sessionId={session_id}");
    let payload = format!("{scheme}://{host}{path}?{query}");
    let mut mac = Hmac::<Sha256>::new_from_slice(key.as_bytes())
        .map_err(|_| laravel::Error::msg("The playback signing key is invalid."))?;
    mac.update(payload.as_bytes());
    let signature = hex::encode(mac.finalize().into_bytes());
    Ok(format!("{scheme}://{host}{path}?{query}&signature={signature}"))
}
