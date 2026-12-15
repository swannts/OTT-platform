use std::str::FromStr;
use jiff::Timestamp;
use serde_json::Value;
use uuid::Uuid;

#[derive(Clone, Debug)]
pub(super) struct AnalyticsEvent {
    pub(super) event_id: String,
    pub(super) schema_version: String,
    pub(super) category: String,
    pub(super) event_type: String,
    pub(super) occurred_at: i64,
    pub(super) app_id: String,
    pub(super) app_version: Option<String>,
    pub(super) viewer_key: String,
    pub(super) profile_id: Option<i64>,
    pub(super) playback_session_id: Option<String>,
    pub(super) content_type: Option<String>,
    pub(super) content_id: Option<String>,
    pub(super) media_version: Option<String>,
    pub(super) device_class: Option<String>,
    pub(super) os_name: Option<String>,
    pub(super) browser_name: Option<String>,
    pub(super) country_code: Option<String>,
    pub(super) division_name: Option<String>,
    pub(super) search_query: Option<String>,
    pub(super) search_results_count: Option<i64>,
    pub(super) position_seconds: Option<i64>,
    pub(super) sequence_number: Option<i64>,
    pub(super) watched_seconds: Option<i64>,
    pub(super) buffer_ms: Option<i64>,
    pub(super) bitrate_kbps: Option<i64>,
    pub(super) resolution: Option<String>,
    pub(super) metadata: Option<Value>,
}

pub(super) fn parse_event(value: &Value) -> Option<AnalyticsEvent> {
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

pub(super) fn is_allowed_event(category: &str, event_type: &str) -> bool {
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

pub(super) fn is_uuid(value: &str) -> bool {
    value.len() == 36
        && Uuid::parse_str(value).is_ok()
        && value.bytes().enumerate().all(|(index, byte)| match index {
            8 | 13 | 18 | 23 => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
}
