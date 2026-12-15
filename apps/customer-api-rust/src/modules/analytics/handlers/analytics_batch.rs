use crate::modules::analytics::{
    events::{AnalyticsEvent, parse_event, is_allowed_event, is_uuid},
    content_repository::load_content_durations,
    audience_repository::{self, PlaybackSession, Audience},
};
#[cfg(test)]
use crate::modules::analytics::content_repository::parse_duration;
use std::str::FromStr;

use jiff::{
    Timestamp,
    civil::DateTime,
    tz::{AmbiguousOffset, TimeZone},
};
use laravel::db;
use laravel::http::StatusCode;
use laravel::prelude::*;
use regex::Regex;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use uuid::Uuid;

use crate::modules::authentication::resolve_authenticated_customer;

const PLAYBACK_EVENTS_REQUIRING_SESSION: &[&str] = &[
    "playback_started",
    "playback_heartbeat",
    "playback_paused",
    "playback_resumed",
    "playback_seeked",
    "playback_buffering_started",
    "playback_buffering_ended",
    "playback_quality_changed",
    "playback_completed",
    "playback_ended",
];

#[laravel::input]
#[derive(Default)]
struct AnalyticsBatchInput {
    analytics_consent: Option<Value>,
    events: Option<Vec<Value>>,
}

/// Ingest a bounded client event batch using the PHP service's validation and ownership rules.
pub async fn store(request: Request) -> laravel::Result<Response> {
    let input: AnalyticsBatchInput = request.parse()?;
    let Some(events) = input
        .events
        .as_ref()
        .filter(|events| !events.is_empty() && events.len() <= 50)
    else {
        return Ok(validation_error(
            "events",
            "The events field must contain between 1 and 50 events.",
        ));
    };
    if input
        .analytics_consent
        .as_ref()
        .is_some_and(|value| parse_request_boolean(value).is_none())
    {
        return Ok(validation_error(
            "analytics_consent",
            "The analytics consent field must be true or false.",
        ));
    }
    let mut parsed = Vec::with_capacity(events.len());
    for (index, event) in events.iter().enumerate() {
        let Some(event) = parse_event(event) else {
            return Ok(validation_error(
                "events",
                &format!("The event at index {index} is invalid."),
            ));
        };
        parsed.push(event);
    }

    let consent_denied = request
        .header("x-analytics-consent")
        .is_some_and(|value| value.eq_ignore_ascii_case("denied"))
        || input.analytics_consent.as_ref().and_then(parse_request_boolean) == Some(false);
    let actor = resolve_authenticated_customer(&request).await?;
    if consent_denied {
        return Ok(accepted_response(json!({
            "accepted": 0,
            "deduplicated": 0,
            "rejected": parsed.len(),
            "consent_blocked": true,
        })));
    }
    if let Some(user_id) = actor {
        if audience_repository::consent_blocked(user_id).await? {
            return Ok(accepted_response(json!({
                "accepted": 0,
                "deduplicated": 0,
                "rejected": parsed.len(),
                "consent_blocked": true,
            })));
        }
    }

    let Audience { profile_ids, sessions } = audience_repository::load(actor, &parsed).await?;
    let durations = load_content_durations(&parsed).await?;
    let now = laravel::now();
    let now_ts = now.timestamp().as_second();
    let mut rejected = 0_u64;
    let mut rows = Vec::with_capacity(parsed.len());

    for event in parsed {
        if !is_allowed_event(&event.category, &event.event_type)
            || (event.category == "playback"
                && PLAYBACK_EVENTS_REQUIRING_SESSION.contains(&event.event_type.as_str())
                && event.playback_session_id.is_none())
            || event.occurred_at < now_ts - 30 * 86_400
            || event.occurred_at > now_ts + 5 * 60
        {
            rejected += 1;
            continue;
        }

        let content_key = event
            .content_type
            .as_ref()
            .zip(event.content_id.as_ref())
            .map(|(kind, id)| format!("{kind}:{id}"));
        if let Some(key) = content_key.as_deref() {
            let Some(max_duration) = durations.get(key) else {
                rejected += 1;
                continue;
            };
            if max_duration
                .is_some_and(|duration| event.position_seconds.is_some_and(|position| position > duration + 30))
            {
                rejected += 1;
                continue;
            }
        }

        if event
            .profile_id
            .is_some_and(|profile_id| actor.is_none() || !profile_ids.contains(&profile_id))
        {
            rejected += 1;
            continue;
        }

        let mut media_version = event.media_version.clone().unwrap_or_else(|| "v1".to_owned());
        if let Some(session_id) = event.playback_session_id.as_deref() {
            let Some(session) = sessions.get(session_id) else {
                rejected += 1;
                continue;
            };
            if session.user_id.is_some_and(|user_id| actor != Some(user_id)) {
                rejected += 1;
                continue;
            }
            if session.user_id.is_none() {
                if actor.is_some() {
                    rejected += 1;
                    continue;
                }
                let Some(resolved) = resolve_anonymous_viewer_key(&event.viewer_key) else {
                    rejected += 1;
                    continue;
                };
                if session
                    .viewer_key
                    .as_deref()
                    .is_some_and(|key| !key.is_empty() && key != resolved)
                {
                    rejected += 1;
                    continue;
                }
            }
            if session.profile_id.is_some_and(|profile_id| {
                event
                    .profile_id
                    .is_some_and(|event_profile| event_profile != profile_id)
            }) || event.content_id.as_deref() != Some(session.content_id.as_str())
                || event.content_type.as_deref() != Some(session.content_type.as_str())
            {
                rejected += 1;
                continue;
            }
            if let Some(authoritative) = session.media_version.as_deref().filter(|value| !value.is_empty()) {
                if event
                    .media_version
                    .as_deref()
                    .is_some_and(|value| !value.is_empty() && value != authoritative)
                {
                    rejected += 1;
                    continue;
                }
                media_version = authoritative.to_owned();
            }
            if !session_time_is_valid(&event, session) {
                rejected += 1;
                continue;
            }
        }

        let viewer_key = if let Some(user_id) = actor {
            format!("user:{user_id}")
        } else if let Some(viewer_key) = resolve_anonymous_viewer_key(&event.viewer_key) {
            viewer_key
        } else {
            rejected += 1;
            continue;
        };
        let metadata = match event.metadata.as_ref() {
            Some(metadata) => match serde_json::to_vec(metadata) {
                Ok(encoded) if encoded.len() <= 4096 => Some(metadata),
                _ => {
                    rejected += 1;
                    continue;
                }
            },
            None => None,
        };
        let search_query = event.search_query.as_deref().map(redact_search_query);
        let occurred_at = format_sql_timestamp(event.occurred_at);
        let received_at = now.format("%Y-%m-%d %H:%M:%S").to_string();
        rows.push(db::values! {
            id: Uuid::new_v4().to_string(),
            event_id: event.event_id,
            schema_version: event.schema_version,
            event_category: event.category,
            event_type: event.event_type,
            occurred_at: occurred_at,
            received_at: received_at.clone(),
            app_id: event.app_id,
            app_version: event.app_version,
            viewer_key: viewer_key,
            user_id: actor,
            profile_id: event.profile_id,
            playback_session_id: event.playback_session_id,
            content_type: event.content_type,
            content_id: event.content_id,
            media_version: media_version,
            device_class: event.device_class,
            os_name: event.os_name,
            browser_name: event.browser_name,
            country_code: event.country_code,
            division_name: event.division_name,
            search_query: search_query,
            search_results_count: event.search_results_count,
            position_seconds: event.position_seconds,
            sequence_number: event.sequence_number,
            watched_seconds: event.watched_seconds.map(|value| value.min(300)),
            buffer_ms: event.buffer_ms.map(|value| value.min(300_000)),
            bitrate_kbps: event.bitrate_kbps,
            resolution: event.resolution,
            metadata: metadata.cloned().map(db::Json),
            processed_at: None::<String>,
            is_server_verified: false,
            telemetry_source: "client",
            created_at: received_at,
        });
    }

    if rows.is_empty() {
        return Ok(accepted_response(
            json!({ "accepted": 0, "deduplicated": 0, "rejected": rejected }),
        ));
    }
    if !std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty()) {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Analytics event storage is not configured.",
        ));
    }
    let candidate_count = rows.len() as u64;
    let accepted = db::table("analytics_events").insert_or_ignore(rows).await?;
    let deduplicated = candidate_count.saturating_sub(accepted);

    Ok(accepted_response(json!({
        "accepted": accepted,
        "deduplicated": deduplicated,
        "rejected": rejected,
    })))
}

fn resolve_anonymous_viewer_key(raw: &str) -> Option<String> {
    let secret = std::env::var("APP_KEY").ok().filter(|value| !value.trim().is_empty())?;
    resolve_anonymous_viewer_key_with_secret(raw, &secret, laravel::now().timestamp().as_second())
}

fn resolve_anonymous_viewer_key_with_secret(raw: &str, secret: &str, now_ts: i64) -> Option<String> {
    let parts: Vec<&str> = raw.trim().split('.').collect();
    match parts.as_slice() {
        ["anon_v2", id, expiry, supplied] if is_uuid(id) && supplied.len() == 24 => {
            let expiry = expiry.parse::<i64>().ok()?;
            if expiry < now_ts {
                return None;
            }
            let expected = hmac_sha256(secret, &format!("anon_v2|{id}|{expiry}"));
            if !constant_time_eq(&supplied.to_ascii_lowercase(), &expected[..24]) {
                return None;
            }
            Some(format!("anon:{}", hmac_sha256(secret, id)))
        }
        ["anon_v1", id, supplied]
            if std::env::var("ANALYTICS_ALLOW_LEGACY_V1_ANON_TOKENS")
                .ok()
                .and_then(|value| parse_env_boolean(&value))
                .unwrap_or(false)
                && is_uuid(id)
                && supplied.len() == 24 =>
        {
            let expected = hmac_sha256(secret, &format!("anon_v1|{id}"));
            constant_time_eq(&supplied.to_ascii_lowercase(), &expected[..24])
                .then(|| format!("anon:{}", hmac_sha256(secret, id)))
        }
        _ => None,
    }
}

fn hmac_sha256(secret: &str, message: &str) -> String {
    let mut key = secret.as_bytes().to_vec();
    if key.len() > 64 {
        key = Sha256::digest(&key).to_vec();
    }
    key.resize(64, 0);
    let mut inner = Vec::with_capacity(64 + message.len());
    let mut outer = Vec::with_capacity(96);
    for byte in key {
        inner.push(byte ^ 0x36);
        outer.push(byte ^ 0x5c);
    }
    inner.extend_from_slice(message.as_bytes());
    outer.extend_from_slice(&Sha256::digest(&inner));
    hex::encode(Sha256::digest(&outer))
}

fn constant_time_eq(left: &str, right: &str) -> bool {
    left.len() == right.len()
        && left
            .bytes()
            .zip(right.bytes())
            .fold(0_u8, |diff, (a, b)| diff | (a ^ b))
            == 0
}

fn session_time_is_valid(event: &AnalyticsEvent, session: &PlaybackSession) -> bool {
    if let Some(created) = session
        .created_at
        .as_deref()
        .and_then(|value| parse_db_timestamps(value).into_iter().min())
        && event.occurred_at < created - 60
    {
        return false;
    }
    if let Some(ended) = session
        .ended_at
        .as_deref()
        .and_then(|value| parse_db_timestamps(value).into_iter().max())
        && event.occurred_at > ended + 120
    {
        return false;
    }
    true
}

fn parse_db_timestamps(value: &str) -> Vec<i64> {
    let timezone = std::env::var("APP_TIMEZONE").unwrap_or_else(|_| "Asia/Dhaka".to_owned());
    parse_db_timestamps_in_timezone(value, &timezone)
}

fn parse_db_timestamps_in_timezone(value: &str, timezone_name: &str) -> Vec<i64> {
    let normalized = value.replace(' ', "T");
    let mut timestamps = Timestamp::from_str(&format!("{normalized}Z"))
        .ok()
        .map(Timestamp::as_second)
        .into_iter()
        .collect::<Vec<_>>();
    if let (Ok(civil), Ok(timezone)) = (
        DateTime::strptime("%Y-%m-%d %H:%M:%S", value),
        TimeZone::get(timezone_name),
    ) {
        let offsets = timezone.to_ambiguous_timestamp(civil).offset();
        let app_timestamps = match offsets {
            AmbiguousOffset::Unambiguous { offset } => vec![offset.to_timestamp(civil).ok()],
            AmbiguousOffset::Gap { before, after } | AmbiguousOffset::Fold { before, after } => {
                vec![before.to_timestamp(civil).ok(), after.to_timestamp(civil).ok()]
            }
        };
        timestamps.extend(app_timestamps.into_iter().flatten().map(Timestamp::as_second));
    }
    timestamps
}

fn format_sql_timestamp(timestamp: i64) -> String {
    Timestamp::from_second(timestamp)
        .expect("validated timestamp is in the supported range")
        .strftime("%Y-%m-%d %H:%M:%S")
        .to_string()
}

fn redact_search_query(query: &str) -> String {
    static EMAIL: std::sync::OnceLock<Regex> = std::sync::OnceLock::new();
    static PHONE: std::sync::OnceLock<Regex> = std::sync::OnceLock::new();
    let email =
        EMAIL.get_or_init(|| Regex::new(r"(?i)[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}").expect("static email regex"));
    let phone = PHONE.get_or_init(|| Regex::new(r"(?:\+?\d[\d\s\-().]{6,}\d)").expect("static phone regex"));
    let redacted_email = email.replace_all(query.trim(), "[redacted]");
    phone
        .replace_all(&redacted_email, "[redacted]")
        .chars()
        .take(160)
        .collect()
}

fn parse_request_boolean(value: &Value) -> Option<bool> {
    match value {
        Value::Bool(value) => Some(*value),
        Value::Number(value) if value.as_i64() == Some(0) => Some(false),
        Value::Number(value) if value.as_i64() == Some(1) => Some(true),
        Value::String(value) if value == "0" => Some(false),
        Value::String(value) if value == "1" => Some(true),
        _ => None,
    }
}

fn parse_env_boolean(value: &str) -> Option<bool> {
    match value.to_ascii_lowercase().as_str() {
        "0" | "false" | "off" | "no" => Some(false),
        "1" | "true" | "on" | "yes" => Some(true),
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

fn accepted_response(data: Value) -> Response {
    (StatusCode::ACCEPTED, Json(json!({ "data": data }))).into_response()
}

#[cfg(test)]
mod tests {
    use super::{
        is_allowed_event, parse_db_timestamps_in_timezone, parse_duration, parse_event, redact_search_query,
        resolve_anonymous_viewer_key_with_secret,
    };
    use serde_json::json;
    use std::str::FromStr;

    #[test]
    fn parses_mobile_and_web_event_shapes_without_dropping_metadata() {
        let event = json!({
            "event_id": "550e8400-e29b-41d4-a716-446655440000",
            "event_category": "playback",
            "event_type": "playback_heartbeat",
            "occurred_at": "2026-12-14T12:00:00Z",
            "app_id": "mobile",
            "viewer_key": "anon_v2.example",
            "content_type": "video",
            "content_id": "123",
            "watched_seconds": "45",
            "metadata": { "source": "player" }
        });
        let parsed = parse_event(&event).expect("valid batch event parses");
        assert_eq!(parsed.content_id.as_deref(), Some("123"));
        assert_eq!(parsed.watched_seconds, Some(45));
        assert_eq!(parsed.metadata, Some(json!({ "source": "player" })));
        assert!(is_allowed_event(&parsed.category, &parsed.event_type));
    }

    #[test]
    fn rejects_non_string_content_ids_like_the_php_request_validator() {
        let mut event = json!({
            "event_id": "550e8400-e29b-41d4-a716-446655440000",
            "event_category": "content",
            "event_type": "content_impression",
            "occurred_at": "2026-12-14T12:00:00Z",
            "viewer_key": "anon-token",
            "content_id": 123
        });
        assert!(parse_event(&event).is_none());
        event["content_id"] = json!("123");
        assert!(parse_event(&event).is_some());
    }

    #[test]
    fn parses_duration_units_like_the_php_ingestion_service() {
        assert_eq!(parse_duration(Some("45")), Some(2700));
        assert_eq!(parse_duration(Some("3600")), Some(3600));
        assert_eq!(parse_duration(Some("01:02:03")), Some(3723));
        assert_eq!(parse_duration(Some("62:03")), Some(3723));
        assert_eq!(parse_duration(Some("")), None);
    }

    #[test]
    fn sanitizes_email_and_phone_data_before_search_storage() {
        assert_eq!(
            redact_search_query("find me at viewer@example.com"),
            "find me at [redacted]"
        );
        assert_eq!(redact_search_query("Call +1 (415) 555-0134"), "Call [redacted]");
    }

    #[test]
    fn timestamp_checks_include_utc_and_application_timezone_interpretations() {
        let times = parse_db_timestamps_in_timezone("2026-12-14 12:00:00", "Asia/Dhaka");
        assert!(times.contains(&jiff::Timestamp::from_str("2026-12-14T12:00:00Z").unwrap().as_second()));
        assert!(times.contains(&jiff::Timestamp::from_str("2026-12-14T06:00:00Z").unwrap().as_second()));
    }

    #[test]
    fn anonymous_viewer_token_requires_a_shared_app_key_and_valid_signature() {
        let id = "550e8400-e29b-41d4-a716-446655440000";
        let now = jiff::Timestamp::from_str("2026-12-14T12:00:00Z").unwrap().as_second();
        let expiry = now + 3600;
        let signature = super::hmac_sha256("batch-test-key", &format!("anon_v2|{id}|{expiry}"));
        let token = format!("anon_v2.{id}.{expiry}.{}", &signature[..24]);
        assert!(resolve_anonymous_viewer_key_with_secret(&token, "batch-test-key", now).is_some());
        assert!(resolve_anonymous_viewer_key_with_secret(&format!("{token}x"), "batch-test-key", now).is_none());
    }
}
