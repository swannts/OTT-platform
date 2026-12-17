use crate::modules::authentication::resolve_customer_viewer;
use crate::modules::playback::delivery::{self, Unavailable};
use crate::modules::playback::{
    access::{
        has_playback_entitlement, legacy_playback_source, license_window_allows, playback_content,
        territory_policy_allows,
    },
    media_urls::{signed_bunny_manifest_url, signed_playback_media_url},
    rentals::{start_exact_window, start_ppv_playback_window},
};
use crate::modules::playback::{drm, session_repository};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

#[laravel::input]
#[derive(Default)]
struct StartPpvInput {
    entertainment_id: Option<String>,
    entertainment_type: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct PlaybackDetailsInput {
    id: Option<String>,
    r#type: Option<String>,
    profile_id: Option<i64>,
    format: Option<String>,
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
    if !session_repository::eligible_account(viewer.user_id).await? {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This account is not eligible for playback.",
        ));
    }
    let Some(profile) = session_repository::owned_profile(viewer.user_id, profile_id).await? else {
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
    let mut license = None;
    if content.media_asset_id.is_none() && drm::required(false, content.access.as_deref()) {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Protected media is unavailable.",
        ));
    }
    let mut bunny_playback = false;
    let media_version = if let Some(asset_id) = content.media_asset_id {
        let delivery = match delivery::resolve(asset_id, content.access.as_deref(), requested_format).await? {
            Ok(delivery) => delivery,
            Err(reason) => return Ok(delivery_error(reason)),
        };
        license = delivery.license;
        bunny_playback = delivery.bunny;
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
    let subtitles = if matches!(content_type, "movie" | "tvshow") {
        crate::modules::catalog::subtitles::load_subtitles(content_id).await?
    } else {
        Vec::new()
    };
    let session = session_repository::start(
        viewer.user_id,
        viewer.sanctum_token_id,
        profile_id,
        content_id,
        content_type,
        media_version.clone(),
        now,
        expires_at,
    )
    .await?;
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
        session_repository::cancel_start(&session_id, viewer.user_id, viewer.sanctum_token_id).await?;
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
                signed_playback_media_url(&request, asset_id, requested_format, &session_id, license.is_some())?,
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
    let drm = if let Some(config) = license {
        config.issue(viewer.user_id, content_type, content_id, &session_id)?
    } else {
        json!({ "enabled": false, "provider": null, "license_url": null, "certificate_url": null,
        "drm_systems": { "widevine": false, "fairplay": false, "playready": false } })
    };
    Ok(Json(json!({ "status": true, "message": "Playback authorized.", "data": {
        "content_id": content_id, "content_type": content_type, "profile_id": profile_id,
        "media_version": media_version, "playback_session": { "session_id": session_id, "expires_at": expires_response, "media_version": media_version, "viewer_key": format!("user:{}", viewer.user_id), "media_url": url },
        "video_qualities": qualities, "subtitles": subtitles, "drm": drm
    }})).into_response())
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
    let Some(session) =
        session_repository::active_session(&session_id, viewer.user_id, viewer.sanctum_token_id).await?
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

    if !session_repository::eligible_account(viewer.user_id).await? {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This account is not eligible for playback.",
        ));
    }
    let Some(profile) = session_repository::owned_profile(viewer.user_id, active_profile_id).await? else {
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

    let mut license = None;
    if content.media_asset_id.is_none() && drm::required(false, content.access.as_deref()) {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Protected media is unavailable.",
        ));
    }
    let media_url = if let Some(asset_id) = content.media_asset_id {
        let delivery = match delivery::resolve(asset_id, content.access.as_deref(), format).await? {
            Ok(delivery) => delivery,
            Err(reason) => return Ok(delivery_error(reason)),
        };
        license = delivery.license;
        if delivery.bunny {
            Some(signed_bunny_manifest_url(&request, asset_id, &session_id)?)
        } else {
            Some(signed_playback_media_url(
                &request,
                asset_id,
                format,
                &session_id,
                license.is_some(),
            )?)
        }
    } else {
        legacy_playback_source(&session.content_id, &session.content_type).await?
    };

    let renewed = session_repository::renew(
        &session_id,
        viewer.user_id,
        viewer.sanctum_token_id,
        &session,
        active_profile_id,
        expires_at,
    )
    .await?;
    if !renewed {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Playback session has expired or was revoked.",
        ));
    }

    let renewal = license
        .map(|config| config.issue(viewer.user_id, &session.content_type, &session.content_id, &session_id))
        .transpose()?;
    Ok(Json(json!({
        "status": true,
        "message": "Playback session refreshed.",
        "data": {
            "expires_at": expires_response,
            "media_url": media_url,
            "drm": renewal,
        }
    }))
    .into_response())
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

    let started = start_exact_window(user_id, content_id, content_type).await?;

    Ok(Json(json!({ "success": started })).into_response())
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
    let ended = session_repository::end(&session_id, viewer.user_id, viewer.sanctum_token_id).await?;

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

fn delivery_error(reason: Unavailable) -> Response {
    let message = match reason {
        Unavailable::Missing => "The linked media asset is unavailable.",
        Unavailable::Unapproved => "The linked media asset is not ready for protected playback.",
        Unavailable::Bunny => "Bunny playback authorization is not configured.",
        Unavailable::Packaging => "Protected packaging or license configuration unavailable.",
    };
    error_response(StatusCode::SERVICE_UNAVAILABLE, message)
}
