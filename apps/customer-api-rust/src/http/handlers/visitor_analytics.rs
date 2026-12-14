use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use uuid::Uuid;

#[laravel::input]
#[derive(Default)]
struct VisitorEventInput {
    event_id: Option<String>,
    visitor_id: Option<String>,
    event_name: Option<String>,
    path: Option<String>,
    content_type: Option<String>,
    content_id: Option<Value>,
    playback_session_id: Option<String>,
    progress_percent: Option<Value>,
}

#[derive(db::FromRow)]
struct PlaybackEventSession {
    content_id: String,
    content_type: String,
}

/// Record a privacy-minimized visitor event while preserving the legacy web contract.
pub async fn store(request: Request) -> laravel::Result<Response> {
    let input: VisitorEventInput = request.parse()?;
    let Some(event_id) = input.event_id.as_deref().filter(|value| is_uuid(value)) else {
        return Ok(validation_error(
            "event_id",
            "The event id field is required and must be a UUID.",
        ));
    };
    let Some(visitor_id) = input.visitor_id.as_deref().filter(|value| is_uuid(value)) else {
        return Ok(validation_error(
            "visitor_id",
            "The visitor id field is required and must be a UUID.",
        ));
    };
    let Some(event_name) = input.event_name.as_deref().filter(|value| {
        matches!(
            *value,
            "page_view"
                | "content_view"
                | "playback_started"
                | "playback_progress"
                | "playback_completed"
                | "registration_completed"
                | "subscription_completed"
        )
    }) else {
        return Ok(validation_error("event_name", "The selected event name is invalid."));
    };

    if input
        .path
        .as_deref()
        .is_some_and(|path| path.len() > 255 || !path.starts_with('/'))
    {
        return Ok(validation_error(
            "path",
            "The path must start with / and be at most 255 characters.",
        ));
    }
    let is_playback = matches!(
        event_name,
        "playback_started" | "playback_progress" | "playback_completed"
    );
    let content_id = input.content_id.as_ref().and_then(scalar_content_id);
    if input
        .content_id
        .as_ref()
        .is_some_and(|value| !value.is_null() && content_id.is_none())
    {
        return Ok(validation_error(
            "content_id",
            "The content id must be a string or number.",
        ));
    }
    if content_id.as_deref().is_some_and(|value| value.len() > 64) {
        return Ok(validation_error(
            "content_id",
            "The content id may not be greater than 64 characters.",
        ));
    }
    let (content_type, content_id, playback_session_id) = if is_playback {
        let Some(content_type) = input
            .content_type
            .as_deref()
            .filter(|value| matches!(*value, "movie" | "tvshow" | "episode" | "video" | "livetv"))
        else {
            return Ok(validation_error(
                "content_type",
                "A valid content type is required for playback events.",
            ));
        };
        let Some(content_id) = content_id
            .as_deref()
            .filter(|value| !value.is_empty() && value.len() <= 64)
        else {
            return Ok(validation_error(
                "content_id",
                "A content id of at most 64 characters is required for playback events.",
            ));
        };
        let Some(session_id) = input.playback_session_id.as_deref().filter(|value| is_uuid(value)) else {
            return Ok(validation_error(
                "playback_session_id",
                "A valid playback session id is required for playback events.",
            ));
        };
        (Some(content_type), Some(content_id), Some(session_id))
    } else {
        (
            input.content_type.as_deref(),
            content_id.as_deref(),
            input.playback_session_id.as_deref(),
        )
    };

    if input
        .content_type
        .as_deref()
        .is_some_and(|value| !matches!(value, "movie" | "tvshow" | "episode" | "video" | "livetv"))
    {
        return Ok(validation_error(
            "content_type",
            "The selected content type is invalid.",
        ));
    }
    if input
        .playback_session_id
        .as_deref()
        .is_some_and(|value| !is_uuid(value))
    {
        return Ok(validation_error(
            "playback_session_id",
            "The playback session id must be a valid UUID.",
        ));
    }

    let progress = match input.progress_percent.as_ref() {
        Some(value) if !value.is_null() => match parse_integer(value).filter(|value| (0..=100).contains(value)) {
            Some(progress) => Some(progress),
            None => {
                return Ok(validation_error(
                    "progress_percent",
                    "The progress percent must be an integer between 0 and 100.",
                ));
            }
        },
        _ => None,
    };
    if matches!(event_name, "playback_progress" | "playback_completed") && progress.is_none() {
        return Ok(validation_error(
            "progress_percent",
            "The progress percent field is required for this event.",
        ));
    }
    if event_name == "playback_progress" && !matches!(progress, Some(25 | 50 | 75)) {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Playback progress must be a supported milestone.",
        ));
    }
    if event_name == "playback_completed" && progress.is_some_and(|value| value < 90) {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Playback completion requires at least 90 percent progress.",
        ));
    }

    if let (Some(session_id), Some(content_id), Some(content_type)) = (playback_session_id, content_id, content_type) {
        let session: Option<PlaybackEventSession> = db::table("playback_sessions")
            .select(["content_id", "content_type"])
            .filter(col("session_id").eq(session_id))
            .first()
            .await?;
        if !session.is_some_and(|session| session.content_id == content_id && session.content_type == content_type) {
            return Ok(error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "The playback event does not match an authorized playback session.",
            ));
        }
    }

    if !std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty()) {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Analytics event storage is not configured.",
        ));
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("visitor_analytics_events")
        .insert_or_ignore(db::values! {
            event_id: event_id,
            visitor_id: visitor_id,
            event_name: event_name,
            path: input.path.as_deref(),
            content_type: content_type,
            content_id: content_id,
            playback_session_id: playback_session_id,
            progress_percent: progress,
            occurred_at: now.as_str(),
            created_at: now.as_str(),
            updated_at: now.as_str(),
        })
        .await?;

    Ok((StatusCode::ACCEPTED, Json(json!({ "data": { "recorded": true } }))).into_response())
}

fn is_uuid(value: &str) -> bool {
    value.len() == 36
        && Uuid::parse_str(value).is_ok()
        && value.bytes().enumerate().all(|(index, byte)| match index {
            8 | 13 | 18 | 23 => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
}

fn parse_integer(value: &Value) -> Option<i64> {
    value
        .as_i64()
        .or_else(|| value.as_str().and_then(|value| value.parse().ok()))
}

fn scalar_content_id(value: &Value) -> Option<String> {
    match value {
        Value::String(value) => Some(value.clone()),
        Value::Number(value) => Some(value.to_string()),
        _ => None,
    }
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "message": message }))).into_response()
}

#[cfg(test)]
mod tests {
    use super::{is_uuid, scalar_content_id};
    use serde_json::json;

    #[test]
    fn accepts_uuid_event_identifiers_and_rejects_malformed_values() {
        assert!(is_uuid("550e8400-e29b-41d4-a716-446655440000"));
        assert!(!is_uuid("not-a-uuid"));
    }

    #[test]
    fn numeric_content_ids_keep_php_string_validation_compatibility() {
        assert_eq!(scalar_content_id(&json!(123)), Some("123".into()));
        assert_eq!(scalar_content_id(&json!("movie-123")), Some("movie-123".into()));
        assert_eq!(scalar_content_id(&json!({ "id": 123 })), None);
    }
}
