use std::collections::{HashMap, HashSet};
use std::str::FromStr;

use jiff::{
    Timestamp,
    civil::DateTime,
    tz::{AmbiguousOffset, TimeZone},
};
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use regex::Regex;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use uuid::Uuid;

use crate::http::handlers::customer_auth::resolve_authenticated_customer;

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

#[derive(db::FromRow)]
struct PlaybackSession {
    user_id: Option<i64>,
    profile_id: Option<i64>,
    content_id: String,
    content_type: String,
    viewer_key: Option<String>,
    media_version: Option<String>,
    created_at: Option<String>,
    ended_at: Option<String>,
}

#[derive(db::FromRow)]
struct ConsentRecord {
    consented: Option<i64>,
}

#[derive(db::FromRow)]
struct DurationRecord {
    id: String,
    duration: Option<String>,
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
        let consent: Option<ConsentRecord> = db::table("marketing_consents")
            .select(["consented"])
            .filter(col("user_id").eq(user_id))
            .filter(col("channel").eq("analytics"))
            .first()
            .await?;
        if consent.is_some_and(|consent| consent.consented.unwrap_or(0) == 0) {
            return Ok(accepted_response(json!({
                "accepted": 0,
                "deduplicated": 0,
                "rejected": parsed.len(),
                "consent_blocked": true,
            })));
        }
    }

    let profile_ids: HashSet<i64> = if let Some(user_id) = actor {
        db::table("user_multi_profiles")
            .select(["id"])
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .get::<IdRecord>()
            .await?
            .into_iter()
            .filter_map(|record| record.id.parse::<i64>().ok())
            .collect()
    } else {
        HashSet::new()
    };

    let session_ids: Vec<String> = parsed
        .iter()
        .filter_map(|event| event.playback_session_id.clone())
        .collect::<HashSet<_>>()
        .into_iter()
        .collect();
    let sessions: HashMap<String, PlaybackSession> = if session_ids.is_empty() {
        HashMap::new()
    } else {
        db::table("playback_sessions")
            .select([
                "session_id",
                "user_id",
                "profile_id",
                "content_id",
                "content_type",
                "viewer_key",
                "media_version",
                "created_at",
                "ended_at",
            ])
            .filter(col("session_id").is_in(&session_ids))
            .get::<PlaybackSessionRecord>()
            .await?
            .into_iter()
            .map(|row| {
                (
                    row.session_id,
                    PlaybackSession {
                        user_id: row.user_id,
                        profile_id: row.profile_id,
                        content_id: row.content_id,
                        content_type: row.content_type,
                        viewer_key: row.viewer_key,
                        media_version: row.media_version,
                        created_at: row.created_at,
                        ended_at: row.ended_at,
                    },
                )
            })
            .collect()
    };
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

#[derive(db::FromRow)]
struct IdRecord {
    id: String,
}

#[derive(db::FromRow)]
struct PlaybackSessionRecord {
    session_id: String,
    user_id: Option<i64>,
    profile_id: Option<i64>,
    content_id: String,
    content_type: String,
    viewer_key: Option<String>,
    media_version: Option<String>,
    created_at: Option<String>,
    ended_at: Option<String>,
}

#[derive(Clone, Debug)]
struct AnalyticsEvent {
    event_id: String,
    schema_version: String,
    category: String,
    event_type: String,
    occurred_at: i64,
    app_id: String,
    app_version: Option<String>,
    viewer_key: String,
    profile_id: Option<i64>,
    playback_session_id: Option<String>,
    content_type: Option<String>,
    content_id: Option<String>,
    media_version: Option<String>,
    device_class: Option<String>,
    os_name: Option<String>,
    browser_name: Option<String>,
    country_code: Option<String>,
    division_name: Option<String>,
    search_query: Option<String>,
    search_results_count: Option<i64>,
    position_seconds: Option<i64>,
    sequence_number: Option<i64>,
    watched_seconds: Option<i64>,
    buffer_ms: Option<i64>,
    bitrate_kbps: Option<i64>,
    resolution: Option<String>,
    metadata: Option<Value>,
}

fn parse_event(value: &Value) -> Option<AnalyticsEvent> {
    let event = value.as_object()?;
    let event_id = string(event, "event_id")?;
    let category = string(event, "event_category")?;
    let event_type = string(event, "event_type")?;
    let occurred = string(event, "occurred_at")?;
    let viewer_key = string(event, "viewer_key")?;
    if !is_uuid(&event_id)
        || !matches!(category.as_str(), "content" | "playback" | "search" | "advertising")
        || event_type.is_empty()
        || event_type.len() > 48
        || viewer_key.is_empty()
        || viewer_key.len() > 128
    {
        return None;
    }
    if event.get("schema_version").is_some_and(Value::is_null) || event.get("app_id").is_some_and(Value::is_null) {
        return None;
    }
    let occurred_at = Timestamp::from_str(&occurred).ok()?.as_second();
    let optional_string = |key: &str, max: usize| -> Option<Option<String>> {
        match event.get(key) {
            None | Some(Value::Null) => Some(None),
            Some(value) => {
                let value = value.as_str()?;
                (value.len() <= max).then(|| Some(value.to_owned()))
            }
        }
    };
    let app_id = optional_string("app_id", 32)?.unwrap_or_else(|| "web".into());
    if !matches!(app_id.as_str(), "web" | "mobile" | "tv" | "admin") {
        return None;
    }
    let content_id = match event.get("content_id") {
        None | Some(Value::Null) => None,
        Some(Value::String(value)) if value.is_empty() => None,
        Some(Value::String(value)) if value.len() <= 64 => Some(value.clone()),
        _ => return None,
    };
    let content_type = optional_string("content_type", 24)?;
    if content_type.as_deref().is_some_and(|value| {
        !matches!(
            value,
            "movie" | "tvshow" | "season" | "episode" | "video" | "livetv" | "trailer" | "clip"
        )
    }) {
        return None;
    }
    let profile_id = optional_integer(event, "profile_id", 1, i64::MAX)?;
    let playback_session_id = optional_string("playback_session_id", 36)?;
    if playback_session_id.as_deref().is_some_and(|value| !is_uuid(value)) {
        return None;
    }
    let country_code = optional_string("country_code", 2)?;
    if country_code.as_deref().is_some_and(|value| value.len() != 2) {
        return None;
    }
    let metadata = match event.get("metadata") {
        None | Some(Value::Null) => None,
        Some(value @ Value::Object(_)) | Some(value @ Value::Array(_)) => Some(value.clone()),
        _ => return None,
    };
    Some(AnalyticsEvent {
        event_id,
        schema_version: optional_string("schema_version", 16)?.unwrap_or_else(|| "1.0".into()),
        category,
        event_type,
        occurred_at,
        app_id,
        app_version: optional_string("app_version", 32)?,
        viewer_key,
        profile_id,
        playback_session_id,
        content_type,
        content_id,
        media_version: optional_string("media_version", 64)?,
        device_class: optional_string("device_class", 32)?,
        os_name: optional_string("os_name", 32)?,
        browser_name: optional_string("browser_name", 32)?,
        country_code: country_code.map(|value| value.to_ascii_uppercase()),
        division_name: optional_string("division_name", 64)?,
        search_query: optional_string("search_query", 160)?,
        search_results_count: optional_integer(event, "search_results_count", 0, i64::MAX)?,
        position_seconds: optional_integer(event, "position_seconds", 0, i64::MAX)?,
        sequence_number: optional_integer(event, "sequence_number", 0, i64::MAX)?,
        watched_seconds: optional_integer(event, "watched_seconds", 0, 300)?,
        buffer_ms: optional_integer(event, "buffer_ms", 0, i64::MAX)?,
        bitrate_kbps: optional_integer(event, "bitrate_kbps", 0, i64::MAX)?,
        resolution: optional_string("resolution", 24)?,
        metadata,
    })
}

fn string(object: &serde_json::Map<String, Value>, key: &str) -> Option<String> {
    object.get(key)?.as_str().map(str::to_owned)
}

fn optional_integer(
    object: &serde_json::Map<String, Value>,
    key: &str,
    minimum: i64,
    maximum: i64,
) -> Option<Option<i64>> {
    match object.get(key) {
        None | Some(Value::Null) => Some(None),
        Some(value) => {
            let number = value.as_i64().or_else(|| value.as_str()?.parse().ok())?;
            (minimum..=maximum).contains(&number).then_some(Some(number))
        }
    }
}

fn is_allowed_event(category: &str, event_type: &str) -> bool {
    match category {
        "content" => matches!(
            event_type,
            "content_impression"
                | "content_clicked"
                | "content_detail_viewed"
                | "content_watchlisted"
                | "content_favorited"
                | "recommendation_impression"
                | "recommendation_clicked"
        ),
        "playback" => matches!(
            event_type,
            "playback_requested"
                | "playback_started"
                | "playback_heartbeat"
                | "playback_paused"
                | "playback_resumed"
                | "playback_seeked"
                | "playback_buffering_started"
                | "playback_buffering_ended"
                | "playback_quality_changed"
                | "playback_completed"
                | "playback_ended"
                | "playback_error"
        ),
        "search" => event_type == "search_performed",
        "advertising" => matches!(
            event_type,
            "advertisement_requested"
                | "advertisement_delivery_authorized"
                | "advertisement_impression"
                | "advertisement_clicked"
                | "advertisement_completed"
                | "advertisement_skipped"
        ),
        _ => false,
    }
}

async fn load_content_durations(events: &[AnalyticsEvent]) -> laravel::Result<HashMap<String, Option<i64>>> {
    let mut ids_by_type: HashMap<&str, HashSet<String>> = HashMap::new();
    for event in events {
        if let (Some(kind), Some(id)) = (event.content_type.as_deref(), event.content_id.as_deref()) {
            ids_by_type.entry(kind).or_default().insert(id.to_owned());
        }
    }
    let mut durations = HashMap::new();
    let entertainment_ids: Vec<String> = ["movie", "tvshow", "trailer", "clip"]
        .iter()
        .flat_map(|kind| ids_by_type.get(kind).into_iter().flatten().cloned())
        .collect::<HashSet<_>>()
        .into_iter()
        .collect();
    if !entertainment_ids.is_empty() {
        let records: Vec<DurationRecord> = db::table("entertainments")
            .select(["id", "duration"])
            .filter(col("id").is_in(&entertainment_ids))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        for record in records {
            for kind in ["movie", "tvshow", "trailer", "clip"] {
                durations.insert(
                    format!("{kind}:{}", record.id),
                    parse_duration(record.duration.as_deref()),
                );
            }
        }
    }
    for (kind, table) in [("episode", "episodes"), ("video", "videos")] {
        let ids: Vec<String> = ids_by_type.get(kind).into_iter().flatten().cloned().collect();
        if !ids.is_empty() {
            let records: Vec<DurationRecord> = db::table(table)
                .select(["id", "duration"])
                .filter(col("id").is_in(&ids))
                .filter(col("deleted_at").is_null())
                .get()
                .await?;
            for record in records {
                durations.insert(
                    format!("{kind}:{}", record.id),
                    parse_duration(record.duration.as_deref()),
                );
            }
        }
    }
    for (kind, table) in [("livetv", "live_tv_channel"), ("season", "seasons")] {
        let ids: Vec<String> = ids_by_type.get(kind).into_iter().flatten().cloned().collect();
        if !ids.is_empty() {
            let records: Vec<IdRecord> = db::table(table)
                .select(["id"])
                .filter(col("id").is_in(&ids))
                .filter(col("deleted_at").is_null())
                .get()
                .await?;
            for record in records {
                durations.insert(format!("{kind}:{}", record.id), None);
            }
        }
    }
    Ok(durations)
}

fn parse_duration(value: Option<&str>) -> Option<i64> {
    let value = value?.trim();
    if value.is_empty() {
        return None;
    }
    if let Ok(seconds) = value.parse::<i64>() {
        return (seconds > 0).then_some(if seconds > 600 { seconds } else { seconds * 60 });
    }
    let parts: Vec<i64> = value.split(':').map(str::parse).collect::<Result<_, _>>().ok()?;
    match parts.as_slice() {
        [hours, minutes, seconds] => Some(hours * 3600 + minutes * 60 + seconds),
        [minutes, seconds] => Some(minutes * 60 + seconds),
        _ => None,
    }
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

fn is_uuid(value: &str) -> bool {
    value.len() == 36
        && Uuid::parse_str(value).is_ok()
        && value.bytes().enumerate().all(|(index, byte)| match index {
            8 | 13 | 18 | 23 => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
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
