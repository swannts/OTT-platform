use hmac::{Hmac, KeyInit, Mac};
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use sha2::Sha256;
use uuid::Uuid;

use crate::modules::authentication::resolve_customer_viewer;

#[derive(db::FromRow)]
struct PlaybackSession {
    id: i64,
    ended_at: Option<String>,
    content_id: String,
    content_type: String,
}

#[derive(db::FromRow)]
struct DeviceId {
    id: i64,
}

#[laravel::input]
#[derive(Default)]
struct StartPpvInput {
    entertainment_id: Option<String>,
    entertainment_type: Option<String>,
}

#[derive(db::FromRow)]
struct PpvWindow {
    id: i64,
    first_play_date: Option<String>,
    view_expiry_date: Option<String>,
    access_duration: Option<i64>,
    calculated_expiry: Option<String>,
}

#[derive(db::FromRow)]
struct PpvTransaction {
    amount: f64,
    payment_type: String,
    transaction_id: Option<String>,
}

#[derive(db::FromRow)]
struct VerifiedPpvPayment {
    fulfilled_at: Option<String>,
    gateway_metadata: Option<String>,
}

#[derive(db::FromRow)]
struct PlaybackHeartbeatSession {
    id: i64,
    profile_id: i64,
    content_id: String,
    content_type: String,
}

#[derive(db::FromRow)]
struct PlaybackAccount {
    status: i64,
    is_banned: i64,
}

#[derive(db::FromRow)]
struct PlaybackProfile {
    is_child_profile: Option<i64>,
}

#[derive(db::FromRow)]
pub(super) struct PlaybackContent {
    pub(super) media_asset_id: Option<i64>,
    pub(super) access: Option<String>,
    pub(super) plan_id: Option<i64>,
    pub(super) is_restricted: Option<i64>,
    pub(super) status: i64,
}

#[derive(db::FromRow)]
struct PlaybackAsset {
    status: String,
    quality_status: Option<String>,
    processing_provider: Option<String>,
    drm_required: Option<i64>,
}

#[derive(db::FromRow)]
struct PlaybackPlan {
    level: Option<i64>,
}

#[derive(db::FromRow)]
struct PlaybackSubscription {
    level: Option<i64>,
    plan_level: Option<i64>,
}

#[derive(db::FromRow)]
struct LegacyPlaybackSource {
    url: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct PlaybackDetailsInput {
    id: Option<String>,
    r#type: Option<String>,
    profile_id: Option<i64>,
    format: Option<String>,
}

#[derive(db::FromRow)]
struct PlaybackSubscriptionLimit {
    plan_type: Option<String>,
}

#[derive(db::FromRow)]
struct ExistingPlaybackSession {
    id: i64,
    session_id: String,
    media_version: Option<String>,
}

/// Authorize and start customer playback after enforcing the same account,
/// device/profile, licensing, territory, and entitlement rules as PHP.
pub async fn details(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }
    let input: PlaybackDetailsInput = request.parse()?;
    let Some(content_id) = input.id.as_deref().filter(|id| !id.trim().is_empty() && id.len() <= 64) else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The id field is required and must be a string of at most 64 characters.",
        ));
    };
    let Some(content_type) = input
        .r#type
        .as_deref()
        .filter(|kind| matches!(*kind, "movie" | "tvshow" | "episode" | "video"))
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The type field must be one of: movie, tvshow, episode, video.",
        ));
    };
    let Some(profile_id) = input.profile_id.filter(|id| *id > 0) else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The profile_id field is required and must be a positive integer.",
        ));
    };
    if viewer.active_profile_id != Some(profile_id) {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select this profile on the current device before playback.",
        ));
    }
    let Some(account) = db::table("users")
        .select(["status", "is_banned"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first::<PlaybackAccount>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This account is not eligible for playback.",
        ));
    };
    if account.status != 1 || account.is_banned != 0 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This account is not eligible for playback.",
        ));
    }
    let Some(profile) = db::table("user_multi_profiles")
        .select(["is_child_profile"])
        .filter(col("id").eq(profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first::<PlaybackProfile>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The selected profile is unavailable.",
        ));
    };
    let Some(content) = playback_content(content_id, content_type).await? else {
        return Ok(error_response(StatusCode::FORBIDDEN, "This content is unavailable."));
    };
    if content.status != 1 {
        return Ok(error_response(StatusCode::FORBIDDEN, "This content is unavailable."));
    }
    if profile.is_child_profile.unwrap_or_default() == 1 && content.is_restricted.unwrap_or_default() == 1 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title is not available for a child profile.",
        ));
    }
    if !license_window_allows(content_id, content_type).await? {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title is outside its licensed playback window.",
        ));
    }
    if !territory_policy_allows(&request, content_id, content_type).await? {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title is not licensed for playback in this territory.",
        ));
    }
    if !has_playback_entitlement(viewer.user_id, content_id, content_type, &content).await? {
        let access = content.access.as_deref().unwrap_or_default().to_ascii_lowercase();
        let message = if matches!(access.as_str(), "pay-per-view" | "unlock") {
            "An active purchase is required to watch this title."
        } else if matches!(access.as_str(), "paid" | "premium" | "subscription") {
            "An active subscription with the required plan is needed."
        } else {
            "This title does not have a valid access policy."
        };
        return Ok(error_response(StatusCode::FORBIDDEN, message));
    }

    let requested_format = if input
        .format
        .as_deref()
        .is_some_and(|format| format.eq_ignore_ascii_case("dash"))
    {
        "dash"
    } else {
        "hls"
    };
    let mut bunny_playback = false;
    let media_version = if let Some(asset_id) = content.media_asset_id {
        let Some(asset) = db::table("media_assets")
            .select(["status", "quality_status", "processing_provider", "drm_required"])
            .filter(col("id").eq(asset_id))
            .filter(col("deleted_at").is_null())
            .first::<PlaybackAsset>()
            .await?
        else {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "The linked media asset is unavailable.",
            ));
        };
        if asset.status != "ready" || asset.quality_status.as_deref() != Some("approved") {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "The linked media asset is not ready for protected playback.",
            ));
        }
        if asset
            .processing_provider
            .as_deref()
            .is_some_and(|provider| provider.eq_ignore_ascii_case("bunny"))
        {
            bunny_playback = true;
            if !super::playback_media::bunny_is_configured().await? {
                return Ok(error_response(
                    StatusCode::SERVICE_UNAVAILABLE,
                    "Bunny playback authorization is not configured.",
                ));
            }
        }
        if asset.drm_required.unwrap_or_default() != 0 {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "Commercial DRM playback is not configured in the Rust service.",
            ));
        }
        format!("asset:{asset_id}")
    } else {
        let access = content.access.as_deref().unwrap_or("free").to_ascii_lowercase();
        if !matches!(access.as_str(), "" | "free") {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "Protected playback requires a private, signed media asset.",
            ));
        }
        if legacy_playback_source(content_id, content_type).await?.is_none() {
            return Ok(error_response(
                StatusCode::NOT_FOUND,
                "Playback is not configured for this title.",
            ));
        }
        "v1".to_owned()
    };

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let expires = laravel::now()
        .checked_add(laravel::time::SignedDuration::from_secs(120))
        .map_err(|error| laravel::Error::msg(format!("Playback expiration could not be calculated: {error}")))?;
    let expires_at = expires.format("%Y-%m-%d %H:%M:%S").to_string();
    let expires_response = expires.to_string();
    let session = db::transaction(async |_| {
        // Locking the account serializes concurrent starts, preventing stream-limit races.
        let locked: Option<PlaybackAccount> = db::table("users").select(["status", "is_banned"])
            .filter(col("id").eq(viewer.user_id)).lock_for_update().first().await?;
        if locked.as_ref().is_none_or(|row| row.status != 1 || row.is_banned != 0) { return Ok(None); }
        db::table("playback_sessions").filter(col("user_id").eq(viewer.user_id))
            .filter(col("ended_at").is_null()).filter(col("expires_at").le(now.clone()))
            .update(db::values! { ended_at: now.clone(), updated_at: now.clone() }).await?;
        let existing: Option<ExistingPlaybackSession> = db::table("playback_sessions")
            .select(["id", "session_id", "media_version"])
            .filter(col("user_id").eq(viewer.user_id)).filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .filter(col("profile_id").eq(profile_id)).filter(col("content_id").eq(content_id))
            .filter(col("content_type").eq(content_type)).filter(col("ended_at").is_null())
            .filter(col("expires_at").gt(now.clone())).lock_for_update().first().await?;
        if let Some(existing) = existing {
            if existing.media_version.as_deref().is_some_and(|version| version != media_version) {
                db::table("playback_sessions").filter(col("id").eq(existing.id))
                    .update(db::values! { ended_at: now.clone(), updated_at: now.clone() }).await?;
            } else {
                db::table("playback_sessions").filter(col("id").eq(existing.id))
                    .update(db::values! { last_heartbeat_at: now.clone(), expires_at: expires_at.clone(), media_version: media_version.clone(), updated_at: now.clone() }).await?;
                return Ok(Some(existing.session_id));
            }
        }
        let plan: Option<PlaybackSubscriptionLimit> = db::table("subscriptions").select(["plan_type"])
            .filter(col("user_id").eq(viewer.user_id)).filter(col("status").is_in(["active", "scheduled"]))
            .filter(db::raw!("(start_date IS NULL OR start_date <= CURRENT_TIMESTAMP)"))
            .filter(db::raw!("(end_date IS NULL OR end_date > CURRENT_TIMESTAMP)"))
            .filter(col("deleted_at").is_null()).order_by(col("id").desc()).first().await?;
        let limit = stream_limit(plan.and_then(|row| row.plan_type)).unwrap_or(1).clamp(1, 10);
        let active: u64 = db::table("playback_sessions").filter(col("user_id").eq(viewer.user_id))
            .filter(col("ended_at").is_null()).filter(col("expires_at").gt(now.clone())).count().await?;
        if active >= limit as u64 { return Ok(None); }
        let session_id = Uuid::new_v4().to_string();
        db::table("playback_sessions").insert(db::values! {
            session_id: session_id.clone(), user_id: viewer.user_id, device_token_id: viewer.sanctum_token_id,
            profile_id: profile_id, content_id: content_id.to_owned(), content_type: content_type.to_owned(),
            media_version: media_version.clone(), viewer_key: format!("user:{}", viewer.user_id),
            last_heartbeat_at: now.clone(), expires_at: expires_at.clone(), ended_at: Option::<String>::None,
            created_at: now.clone(), updated_at: now.clone(),
        }).await?;
        Ok(Some(session_id))
    }).await?;
    let Some(session_id) = session else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The simultaneous stream limit has been reached.",
        ));
    };

    let access = content.access.as_deref().unwrap_or_default().to_ascii_lowercase();
    if matches!(access.as_str(), "pay-per-view" | "unlock")
        && !start_ppv_playback_window(viewer.user_id, content_id, content_type).await?
    {
        let ended_at = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        db::table("playback_sessions")
            .filter(col("session_id").eq(session_id.as_str()))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .filter(col("ended_at").is_null())
            .update(db::values! { ended_at: ended_at.clone(), updated_at: ended_at })
            .await?;
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The rental access window expired before playback could start.",
        ));
    }

    let (url, url_type) = if let Some(asset_id) = content.media_asset_id {
        if bunny_playback {
            (signed_bunny_manifest_url(&request, asset_id, &session_id)?, "HLS")
        } else {
            (
                signed_playback_media_url(&request, asset_id, requested_format, &session_id)?,
                if requested_format == "dash" { "DASH" } else { "HLS" },
            )
        }
    } else {
        let Some(url) = legacy_playback_source(content_id, content_type).await? else {
            return Ok(error_response(
                StatusCode::NOT_FOUND,
                "Playback is not configured for this title.",
            ));
        };
        (url, "HLS")
    };
    let qualities = json!([{ "quality": "Auto", "url_type": url_type, "url": url }]);
    let drm = json!({ "enabled": false, "provider": null, "license_url": null, "certificate_url": null,
        "drm_systems": { "widevine": false, "fairplay": false, "playready": false } });
    Ok(Json(json!({ "status": true, "message": "Playback authorized.", "data": {
        "content_id": content_id, "content_type": content_type, "profile_id": profile_id,
        "media_version": media_version, "playback_session": { "session_id": session_id, "expires_at": expires_response, "media_version": media_version, "viewer_key": format!("user:{}", viewer.user_id), "media_url": url },
        "video_qualities": qualities, "drm": drm
    }})).into_response())
}

async fn start_ppv_playback_window(user_id: i64, content_id: &str, content_type: &str) -> laravel::Result<bool> {
    let mut types = vec![content_type.to_owned()];
    if content_type == "episode" {
        types.push("tvshow".to_owned());
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        let purchases: Vec<PpvWindow> = db::table("pay_per_views")
            .select(["id", "first_play_date", "view_expiry_date", "access_duration", "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry"])
            .filter(col("user_id").eq(user_id)).filter(col("movie_id").eq(content_id))
            .filter(col("type").is_in(&types)).order_by(col("id").desc()).lock_for_update().get().await?;
        for purchase in purchases {
            if !rental_window_available(&purchase, &now) || !has_verified_ppv_payment(user_id, purchase.id).await? {
                continue;
            }
            if purchase.first_play_date.is_none() {
                db::table("pay_per_views").filter(col("id").eq(purchase.id)).filter(col("user_id").eq(user_id))
                    .filter(col("first_play_date").is_null())
                    .update(db::values! { first_play_date: now.clone(), view_expiry_date: Option::<String>::None, updated_at: now.clone() }).await?;
            }
            return Ok(true);
        }
        Ok(false)
    }).await
}

fn stream_limit(plan_type: Option<String>) -> Option<i64> {
    fn find(value: &Value) -> Option<i64> {
        match value {
            Value::Object(object) => {
                if object
                    .get("slug")
                    .and_then(Value::as_str)
                    .is_some_and(|slug| matches!(slug, "simultaneous-streams" | "concurrent-streams"))
                {
                    let enabled = object
                        .get("limitation_value")
                        .is_some_and(|v| v == true || v.as_i64() == Some(1) || v.as_str() == Some("1"));
                    if enabled {
                        let raw = object.get("limit")?;
                        let raw = raw.get("value").unwrap_or(raw);
                        return raw.as_i64().or_else(|| raw.as_str()?.parse().ok());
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

#[laravel::input]
#[derive(Default)]
struct PlaybackHeartbeatInput {
    format: Option<String>,
}

/// Renew an active playback session only after rechecking its token, device,
/// profile, published content, license window, and current access entitlement.
/// Local protected media receives a short-lived URL signed with Laravel's
/// APP_KEY so the existing PHP media route can verify it during migration.
pub async fn heartbeat(Params(session_id): Params<String>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }
    let Some(active_profile_id) = viewer.active_profile_id else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select a profile on this device before playback.",
        ));
    };
    let input: PlaybackHeartbeatInput = request.parse()?;
    let format = if input
        .format
        .as_deref()
        .is_some_and(|value| value.eq_ignore_ascii_case("dash"))
    {
        "dash"
    } else {
        "hls"
    };
    let Some(session) = db::table("playback_sessions")
        .select(["id", "profile_id", "content_id", "content_type"])
        .filter(col("session_id").eq(session_id.as_str()))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("device_token_id").eq(viewer.sanctum_token_id))
        .filter(col("ended_at").is_null())
        .filter(col("expires_at").gt(laravel::now().format("%Y-%m-%d %H:%M:%S").to_string()))
        .first::<PlaybackHeartbeatSession>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback session has expired or was revoked.",
        ));
    };
    if session.profile_id != active_profile_id {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback session is no longer bound to this profile.",
        ));
    }

    let Some(account) = db::table("users")
        .select(["status", "is_banned"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first::<PlaybackAccount>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This account is not eligible for playback.",
        ));
    };
    if account.status != 1 || account.is_banned != 0 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This account is not eligible for playback.",
        ));
    }
    let Some(profile) = db::table("user_multi_profiles")
        .select(["is_child_profile"])
        .filter(col("id").eq(active_profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first::<PlaybackProfile>()
        .await?
    else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The selected profile is unavailable.",
        ));
    };

    let Some(content) = playback_content(&session.content_id, &session.content_type).await? else {
        return Ok(error_response(StatusCode::FORBIDDEN, "This content is unavailable."));
    };
    if content.status != 1 {
        return Ok(error_response(StatusCode::FORBIDDEN, "This content is unavailable."));
    }
    if profile.is_child_profile.unwrap_or_default() == 1 && content.is_restricted.unwrap_or_default() == 1 {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title is not available for a child profile.",
        ));
    }
    if !license_window_allows(&session.content_id, &session.content_type).await? {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title is outside its licensed playback window.",
        ));
    }
    if !territory_policy_allows(&request, &session.content_id, &session.content_type).await? {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This title has a territory restriction that this service cannot verify.",
        ));
    }
    if !has_playback_entitlement(viewer.user_id, &session.content_id, &session.content_type, &content).await? {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The account no longer has access to this title.",
        ));
    }

    let expires = laravel::now()
        .checked_add(laravel::time::SignedDuration::from_secs(120))
        .map_err(|error| {
            laravel::Error::msg(format!(
                "The playback session expiration could not be calculated: {error}"
            ))
        })?;
    let expires_at = expires.format("%Y-%m-%d %H:%M:%S").to_string();
    let expires_response = expires.to_string();

    let media_url = if let Some(asset_id) = content.media_asset_id {
        let Some(asset) = db::table("media_assets")
            .select(["status", "quality_status", "processing_provider", "drm_required"])
            .filter(col("id").eq(asset_id))
            .filter(col("deleted_at").is_null())
            .first::<PlaybackAsset>()
            .await?
        else {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "The linked media asset is unavailable.",
            ));
        };
        if asset.status != "ready" || asset.quality_status.as_deref() != Some("approved") {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "The linked media asset is not ready for protected playback.",
            ));
        }
        if asset
            .processing_provider
            .as_deref()
            .is_some_and(|provider| provider.eq_ignore_ascii_case("bunny"))
            && !super::playback_media::bunny_is_configured().await?
        {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "Bunny playback authorization is not configured.",
            ));
        }
        if asset.drm_required.unwrap_or_default() != 0 {
            return Ok(error_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "Commercial DRM playback renewal is not configured in the Rust service.",
            ));
        }
        if asset
            .processing_provider
            .as_deref()
            .is_some_and(|provider| provider.eq_ignore_ascii_case("bunny"))
        {
            Some(signed_bunny_manifest_url(&request, asset_id, &session_id)?)
        } else {
            Some(signed_playback_media_url(&request, asset_id, format, &session_id)?)
        }
    } else {
        legacy_playback_source(&session.content_id, &session.content_type).await?
    };

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let renewed = db::transaction(async |_| {
        let updated = db::table("playback_sessions")
            .filter(col("id").eq(session.id))
            .filter(col("session_id").eq(session_id.as_str()))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .filter(col("profile_id").eq(active_profile_id))
            .filter(col("ended_at").is_null())
            .filter(col("expires_at").gt(now.clone()))
            .update(db::values! {
                last_heartbeat_at: now.clone(),
                expires_at: expires_at.clone(),
                updated_at: now.clone(),
            })
            .await?;
        Ok(updated == 1)
    })
    .await?;
    if !renewed {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback session has expired or was revoked.",
        ));
    }

    Ok(Json(json!({
        "status": true,
        "message": "Playback session refreshed.",
        "data": {
            "expires_at": expires_response,
            "media_url": media_url,
        }
    }))
    .into_response())
}

pub(super) async fn playback_content(content_id: &str, content_type: &str) -> laravel::Result<Option<PlaybackContent>> {
    let table = match content_type {
        "movie" | "tvshow" => "entertainments",
        "episode" => "episodes",
        "video" => "videos",
        _ => return Ok(None),
    };
    let access_column = if table == "entertainments" {
        "movie_access"
    } else {
        "access"
    };
    let mut query = db::table(table)
        .select(vec![
            "media_asset_id".to_owned(),
            format!("{access_column} as access"),
            "plan_id".to_owned(),
            "is_restricted".to_owned(),
            "status".to_owned(),
        ])
        .filter(col("id").eq(content_id))
        .filter(col("deleted_at").is_null());
    if table == "entertainments" {
        query = query.filter(col("type").eq(content_type));
    }
    query.first::<PlaybackContent>().await
}

pub(super) async fn license_window_allows(content_id: &str, content_type: &str) -> laravel::Result<bool> {
    let refs = playback_license_refs(content_id, content_type).await?;
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    for (kind, id) in refs {
        let windows: Vec<PlaybackLicenseWindow> = db::table("content_license_windows")
            .select(["starts_at", "ends_at"])
            .filter(col("content_type").eq(kind.as_str()))
            .filter(col("content_id").eq(id.as_str()))
            .get()
            .await?;
        if !windows.into_iter().all(|window| {
            window.starts_at.as_deref().is_none_or(|starts| starts <= now.as_str())
                && window.ends_at.as_deref().is_none_or(|ends| ends > now.as_str())
                && !matches!((window.starts_at.as_deref(), window.ends_at.as_deref()), (Some(starts), Some(ends)) if ends <= starts)
        }) {
            return Ok(false);
        }
    }
    Ok(true)
}

#[derive(db::FromRow)]
struct PlaybackLicenseWindow {
    starts_at: Option<String>,
    ends_at: Option<String>,
}

pub(super) async fn territory_policy_allows(
    request: &Request,
    content_id: &str,
    content_type: &str,
) -> laravel::Result<bool> {
    let refs = playback_license_refs(content_id, content_type).await?;
    let mut policies = Vec::new();
    for (kind, id) in refs {
        let territories: Vec<PlaybackTerritory> = db::table("content_license_territories")
            .select(["country_code"])
            .filter(col("content_type").eq(kind.as_str()))
            .filter(col("content_id").eq(id.as_str()))
            .get()
            .await?;
        if !territories.is_empty() {
            policies.push(territories.into_iter().map(|row| row.country_code).collect::<Vec<_>>());
        }
    }
    if policies.is_empty() {
        return Ok(true);
    }
    let Some(country) = crate::modules::commerce::handlers::trial_eligibility::trusted_country(request).await? else {
        return Ok(false);
    };
    Ok(policies
        .iter()
        .all(|allowed| allowed.iter().any(|code| code.eq_ignore_ascii_case(&country))))
}

#[derive(db::FromRow)]
struct PlaybackTerritory {
    country_code: String,
}

async fn playback_license_refs(content_id: &str, content_type: &str) -> laravel::Result<Vec<(String, String)>> {
    let mut refs = Vec::new();
    if content_type == "episode" {
        let parents: Vec<ParentContentType> = db::table("episodes")
            .select(["entertainment_id"])
            .filter(col("id").eq(content_id))
            .get()
            .await?;
        if let Some(parent_id) = parents.first().and_then(|parent| parent.entertainment_id) {
            refs.push(("entertainment".to_owned(), parent_id.to_string()));
        }
    }
    let kind = if matches!(content_type, "movie" | "tvshow") {
        "entertainment"
    } else {
        content_type
    };
    refs.push((kind.to_owned(), content_id.to_owned()));
    Ok(refs)
}

pub(super) async fn has_playback_entitlement(
    user_id: i64,
    content_id: &str,
    content_type: &str,
    content: &PlaybackContent,
) -> laravel::Result<bool> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let access = content
        .access
        .as_deref()
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();
    match access.as_str() {
        "free" => Ok(true),
        "pay-per-view" | "unlock" => {
            let mut types = vec![content_type.to_owned()];
            if content_type == "episode" {
                let parents: Vec<ParentContentType> = db::table("episodes")
                    .select(["entertainment_id"])
                    .filter(col("id").eq(content_id))
                    .get()
                    .await?;
                if parents.iter().any(|parent| parent.entertainment_id.is_some()) {
                    types.push("tvshow".to_owned());
                }
            }
            let purchases: Vec<PpvWindow> = db::table("pay_per_views")
                .select([
                    "id",
                    "first_play_date",
                    "view_expiry_date",
                    "access_duration",
                    "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry",
                ])
                .filter(col("user_id").eq(user_id))
                .filter(col("movie_id").eq(content_id))
                .filter(col("type").is_in(&types))
                .order_by(col("id").desc())
                .get()
                .await?;
            for purchase in purchases {
                if rental_window_available(&purchase, &now) && has_verified_ppv_payment(user_id, purchase.id).await? {
                    return Ok(true);
                }
            }
            Ok(false)
        }
        "paid" | "premium" | "subscription" => {
            let Some(plan_id) = content.plan_id else {
                return Ok(false);
            };
            let required: Option<PlaybackPlan> = db::table("plan")
                .select(["level"])
                .filter(col("id").eq(plan_id))
                .first()
                .await?;
            let required_level = required.and_then(|plan| plan.level).unwrap_or_default();
            if required_level <= 0 {
                return Ok(false);
            }
            let subscription: Option<PlaybackSubscription> = db::table("subscriptions as s")
                .left_join("plan as p", col("p.id").eq(col("s.plan_id")))
                .select(["s.level", "p.level as plan_level"])
                .filter(col("s.user_id").eq(user_id))
                .filter(col("s.status").is_in(["active", "scheduled"]))
                .filter(db::raw!("(s.start_date IS NULL OR s.start_date <= CURRENT_TIMESTAMP)"))
                .filter(db::raw!("(s.end_date IS NULL OR s.end_date > CURRENT_TIMESTAMP)"))
                .filter(col("s.deleted_at").is_null())
                .order_by(col("s.id").desc())
                .first()
                .await?;
            Ok(subscription.is_some_and(|sub| sub.plan_level.or(sub.level).unwrap_or_default() >= required_level))
        }
        _ => Ok(false),
    }
}

#[derive(db::FromRow)]
struct ParentContentType {
    entertainment_id: Option<i64>,
}

async fn legacy_playback_source(content_id: &str, content_type: &str) -> laravel::Result<Option<String>> {
    let (table, fk) = match content_type {
        "movie" | "tvshow" => ("entertainment_stream_content_mapping", "entertainment_id"),
        "episode" => ("episode_stream_content_mapping", "episode_id"),
        "video" => ("video_stream_content_mapping", "video_id"),
        _ => return Ok(None),
    };
    let source = db::table(table)
        .select(["url"])
        .filter(col(fk).eq(content_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .first::<LegacyPlaybackSource>()
        .await?;
    Ok(source.and_then(|source| source.url.filter(|url| !url.trim().is_empty())))
}

fn signed_playback_media_url(
    request: &Request,
    asset_id: i64,
    format: &str,
    session_id: &str,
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
    let file = if format == "dash" {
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

fn signed_bunny_manifest_url(request: &Request, asset_id: i64, session_id: &str) -> laravel::Result<String> {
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

/// Start the rental viewing window only after verifying the customer's valid
/// PPV entitlement, matching PHP's start-date endpoint and ownership checks.
pub async fn start_ppv_window(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = crate::modules::authentication::resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: StartPpvInput = request.parse()?;
    let Some(content_id) = input
        .entertainment_id
        .as_deref()
        .filter(|value| !value.trim().is_empty() && value.chars().count() <= 64)
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The entertainment id field is required and must be a string of at most 64 characters.",
        ));
    };
    let Some(content_type) = input
        .entertainment_type
        .as_deref()
        .filter(|value| matches!(*value, "movie" | "tvshow" | "episode" | "video"))
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The entertainment type field is required and must be one of: movie, tvshow, episode, video.",
        ));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let started = db::transaction(async |_| {
        let candidates: Vec<PpvWindow> = db::table("pay_per_views")
            .select([
                "id",
                "first_play_date",
                "view_expiry_date",
                "access_duration",
                "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry",
            ])
            .filter(col("user_id").eq(user_id))
            .filter(col("movie_id").eq(content_id))
            .filter(col("type").eq(content_type))
            .order_by(col("id").desc())
            .lock_for_update()
            .get()
            .await?;

        for candidate in candidates {
            if !rental_window_available(&candidate, &now) {
                continue;
            }
            if !has_verified_ppv_payment(user_id, candidate.id).await? {
                continue;
            }

            if candidate.first_play_date.is_none() {
                db::table("pay_per_views")
                    .filter(col("id").eq(candidate.id))
                    .filter(col("user_id").eq(user_id))
                    .filter(col("first_play_date").is_null())
                    .update(db::values! {
                        first_play_date: now.clone(),
                        view_expiry_date: Option::<String>::None,
                        updated_at: now.clone(),
                    })
                    .await?;
            }
            return Ok(true);
        }
        Ok(false)
    })
    .await?;

    Ok(Json(json!({ "success": started })).into_response())
}

fn rental_window_available(window: &PpvWindow, now: &str) -> bool {
    match window.first_play_date.as_deref() {
        None => window.view_expiry_date.as_deref().is_none_or(|expiry| expiry > now),
        Some(_) if window.access_duration.is_some_and(|duration| duration > 0) => {
            window.calculated_expiry.as_deref().is_some_and(|expiry| expiry > now)
        }
        Some(_) if window.access_duration.is_none() => {
            window.view_expiry_date.as_deref().is_none_or(|expiry| expiry > now)
        }
        Some(_) => false,
    }
}

async fn has_verified_ppv_payment(user_id: i64, ppv_id: i64) -> laravel::Result<bool> {
    let transactions: Vec<PpvTransaction> = db::table("payperviewstransactions")
        .select(["amount", "payment_type", "transaction_id"])
        .filter(col("user_id").eq(user_id))
        .filter(col("pay_per_view_id").eq(ppv_id))
        .get()
        .await?;

    for transaction in transactions {
        if transaction.payment_type == "free" && transaction.amount == 0.0 {
            return Ok(true);
        }
        let Some(reference) = transaction.transaction_id.as_deref() else {
            continue;
        };
        let payments: Vec<VerifiedPpvPayment> = db::table("verified_payments")
            .select(["fulfilled_at", "gateway_metadata"])
            .filter(col("gateway").eq(transaction.payment_type.as_str()))
            .filter(col("provider_reference").eq(reference))
            .filter(col("user_id").eq(user_id))
            .filter(col("purchase_type").eq("pay_per_view"))
            .filter(col("fulfillment_type").eq("pay_per_view"))
            .filter(col("fulfillment_id").eq(ppv_id))
            .filter(col("fulfilled_at").is_not_null())
            .get()
            .await?;
        if payments.into_iter().any(valid_verified_ppv_payment) {
            return Ok(true);
        }
    }
    Ok(false)
}

/// Match PHP's `availableForPlayback` scope for purchase-status endpoints.
/// Payment verification remains part of the separate playback authorization
/// path and PPV viewing-window activation.
pub(super) async fn has_available_ppv_rental(
    user_id: i64,
    content_id: &str,
    content_type: &str,
) -> laravel::Result<bool> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let candidates: Vec<PpvWindow> = db::table("pay_per_views")
        .select([
            "id",
            "first_play_date",
            "view_expiry_date",
            "access_duration",
            "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("movie_id").eq(content_id))
        .filter(col("type").eq(content_type))
        .order_by(col("id").desc())
        .get()
        .await?;
    for candidate in candidates {
        if rental_window_available(&candidate, &now) {
            return Ok(true);
        }
    }
    Ok(false)
}

fn valid_verified_ppv_payment(payment: VerifiedPpvPayment) -> bool {
    if payment.fulfilled_at.is_none() {
        return false;
    }
    let metadata: Value = payment
        .gateway_metadata
        .as_deref()
        .and_then(|value| serde_json::from_str(value).ok())
        .unwrap_or(Value::Null);
    metadata.get("entitlement_revoked_at").is_none_or(Value::is_null)
        && metadata
            .get("status")
            .and_then(Value::as_str)
            .is_none_or(|status| !matches!(status, "refunded" | "risk_rejected"))
}

/// End only the session owned by the authenticated account and exact device token.
/// The transaction keeps the session update and audit event atomic; MySQL's existing
/// CDN revocation trigger observes the same ended_at transition as PHP.
pub async fn end(Params(session_id): Params<String>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let ended = db::transaction(async |_| {
        let session: Option<PlaybackSession> = db::table("playback_sessions")
            .select(["id", "ended_at", "content_id", "content_type"])
            .filter(col("session_id").eq(session_id.as_str()))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .first()
            .await?;
        let Some(session) = session else {
            return Ok(false);
        };
        if session.ended_at.is_some() {
            return Ok(true);
        }

        let updated = db::table("playback_sessions")
            .filter(col("id").eq(session.id))
            .filter(col("session_id").eq(session_id.as_str()))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .filter(col("ended_at").is_null())
            .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
            .await?;
        if updated == 0 {
            return Ok(false);
        }

        let device_id: Option<DeviceId> = db::table("devices")
            .select(["id"])
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
            .first()
            .await?;
        db::table("playback_diagnostic_events")
            .insert(db::values! {
                user_id: viewer.user_id,
                device_id: device_id.map(|device| device.id),
                session_id: session_id.as_str(),
                event_code: "playback.session_ended",
                content_type: session.content_type,
                content_id: session.content_id,
                occurred_at: now.clone(),
                created_at: now.clone(),
                updated_at: now.clone(),
            })
            .await?;
        Ok(true)
    })
    .await?;

    if !ended {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback session has expired or was revoked.",
        ));
    }
    Ok(Json(json!({ "status": true, "message": "Playback session ended." })).into_response())
}

fn writes_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod ppv_window_tests {
    use super::{PpvWindow, VerifiedPpvPayment, rental_window_available, valid_verified_ppv_payment};

    #[test]
    fn first_play_window_matches_legacy_access_duration_rules() {
        let not_started = PpvWindow {
            id: 1,
            first_play_date: None,
            view_expiry_date: Some("2026-12-20 00:00:00".into()),
            access_duration: Some(1),
            calculated_expiry: None,
        };
        assert!(rental_window_available(&not_started, "2026-12-14 00:00:00"));
        assert!(!rental_window_available(&not_started, "2026-12-20 00:00:00"));

        let active = PpvWindow {
            id: 2,
            first_play_date: Some("2026-12-13 00:00:00".into()),
            view_expiry_date: None,
            access_duration: Some(2),
            calculated_expiry: Some("2026-12-15 00:00:00".into()),
        };
        assert!(rental_window_available(&active, "2026-12-14 00:00:00"));
        assert!(!rental_window_available(&active, "2026-12-15 00:00:00"));
    }

    #[test]
    fn verified_purchase_rejects_revoked_refunded_and_risk_rejected_entitlements() {
        let valid = |metadata: Option<&str>| {
            valid_verified_ppv_payment(VerifiedPpvPayment {
                fulfilled_at: Some("2026-12-14 00:00:00".into()),
                gateway_metadata: metadata.map(str::to_owned),
            })
        };
        assert!(valid(None));
        assert!(!valid(Some(r#"{"entitlement_revoked_at":"2026-12-14"}"#)));
        assert!(!valid(Some(r#"{"status":"refunded"}"#)));
        assert!(!valid(Some(r#"{"status":"risk_rejected"}"#)));
    }
}
