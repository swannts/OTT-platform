use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[laravel::input]
#[derive(Default)]
struct DiagnosticInput {
    session_id: Option<String>,
    error_code: Option<String>,
    event_type: Option<String>,
    duration_ms: Option<i64>,
    quality: Option<String>,
}

#[derive(db::FromRow)]
struct ActivePlaybackSession {
    content_id: String,
    content_type: String,
}

#[derive(db::FromRow)]
struct CurrentDevice {
    id: i64,
}

const ERROR_CODES: &[&str] = &[
    "network_error",
    "decoder_error",
    "manifest_error",
    "license_error",
    "unknown_error",
];
const EVENT_TYPES: &[&str] = &["startup_failed", "started", "rebuffered", "quality_changed"];
const QUALITIES: &[&str] = &["auto", "480p", "720p", "1080p", "1440p", "2160p"];

/// Record telemetry only for a live playback session owned by this exact device token.
pub async fn store(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: DiagnosticInput = request.parse()?;
    let Some(session_id) = input.session_id.as_deref().filter(|value| is_uuid(value)) else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A valid session_id is required.",
        ));
    };
    if input
        .event_type
        .as_ref()
        .is_some_and(|value| !EVENT_TYPES.contains(&value.as_str()))
        || input
            .error_code
            .as_ref()
            .is_some_and(|value| !ERROR_CODES.contains(&value.as_str()))
        || (input.event_type.is_none() && input.error_code.is_none())
        || input.duration_ms.is_some_and(|value| !(0..=120_000).contains(&value))
        || input
            .quality
            .as_ref()
            .is_some_and(|value| !QUALITIES.contains(&value.as_str()))
    {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The playback diagnostic fields are invalid.",
        ));
    }
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let event_code = if let Some(event_type) = input.event_type.as_deref() {
        format!("playback.{event_type}")
    } else {
        format!(
            "playback.client_error.{}",
            input.error_code.as_deref().unwrap_or("unknown_error")
        )
    };
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let recorded = db::transaction(async |_| {
        let session: Option<ActivePlaybackSession> = db::table("playback_sessions")
            .select(["content_id", "content_type"])
            .filter(col("session_id").eq(session_id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .filter(col("ended_at").is_null())
            .filter(col("expires_at").gt(now.clone()))
            .lock_for_update()
            .first()
            .await?;
        let Some(session) = session else {
            return Ok(false);
        };
        let device: Option<CurrentDevice> = db::table("devices")
            .select(["id"])
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
            .first()
            .await?;
        db::table("playback_diagnostic_events")
            .insert(db::values! {
                user_id: viewer.user_id,
                device_id: device.map(|row| row.id),
                session_id: session_id,
                event_code: event_code.as_str(),
                content_type: session.content_type,
                content_id: session.content_id,
                duration_ms: input.duration_ms,
                quality: input.quality.as_deref(),
                occurred_at: now.clone(),
                created_at: now.clone(),
                updated_at: now.clone(),
            })
            .await?;
        Ok(true)
    })
    .await?;

    if !recorded {
        return Ok(error_response(StatusCode::NOT_FOUND, "Playback session not found."));
    }
    Ok((StatusCode::ACCEPTED, Json(json!({ "data": { "recorded": true } }))).into_response())
}

fn is_uuid(value: &str) -> bool {
    value.len() == 36
        && value.bytes().enumerate().all(|(index, byte)| {
            if matches!(index, 8 | 13 | 18 | 23) {
                byte == b'-'
            } else {
                byte.is_ascii_hexdigit()
            }
        })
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
mod tests {
    use super::{ERROR_CODES, EVENT_TYPES, QUALITIES, is_uuid};

    #[test]
    fn validation_allowlists_match_customer_playback_diagnostics() {
        assert!(is_uuid("0194a91b-2fe4-7d1c-a152-1ed811872153"));
        assert!(!is_uuid("not-a-session"));
        assert!(ERROR_CODES.contains(&"manifest_error"));
        assert!(EVENT_TYPES.contains(&"quality_changed"));
        assert!(QUALITIES.contains(&"1080p"));
        assert!(!QUALITIES.contains(&"4320p"));
    }
}
