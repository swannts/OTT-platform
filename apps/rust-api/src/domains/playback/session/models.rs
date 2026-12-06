use std::net::IpAddr;

use chrono::{DateTime, Utc};
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

#[derive(Deserialize)]
pub struct PlaybackDetailsPayload {
    pub id: String,
    #[serde(rename = "type")]
    pub content_type: String,
    pub profile_id: u64,
}

#[derive(Deserialize)]
pub struct DiagnosticsPayload {
    pub session_id: String,
    pub error_code: Option<String>,
    pub event_type: Option<String>,
    pub duration_ms: Option<u32>,
    pub quality: Option<String>,
}

#[derive(Deserialize)]
pub struct SaveDownloadPayload {
    pub entertainment_id: u64,
    pub entertainment_type: String,
    pub is_download: Option<Value>,
    #[serde(rename = "type")]
    pub download_type: Option<String>,
    pub quality: Option<String>,
    pub device_id: Option<String>,
    pub url: Option<String>,
}

#[derive(Deserialize)]
pub struct DeleteDownloadPayload {
    pub id: Value,
}

#[derive(Deserialize)]
pub struct SaveWatchContentPayload {
    pub entertainment_id: String,
    pub entertainment_type: String,
    pub profile_id: Option<u64>,
}

#[derive(FromRow)]
pub struct ProfileRow {
    pub id: u64,
    pub is_child_profile: Option<i8>,
}

#[derive(FromRow)]
pub struct DeviceActivityRow {
    pub id: u64,
    pub last_activity: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
pub struct ContentRow {
    pub id: u64,
    #[sqlx(rename = "type")]
    pub row_type: Option<String>,
    pub entertainment_id: Option<u64>,
    pub access_policy: Option<String>,
    pub plan_level: Option<i64>,
    pub is_restricted: Option<i8>,
    pub media_asset_id: Option<u64>,
    pub video_upload_type: Option<String>,
    pub video_url_input: Option<String>,
}

#[derive(FromRow)]
pub struct LicenseWindowRow {
    pub starts_at: Option<DateTime<Utc>>,
    pub ends_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
pub struct MediaAssetRow {
    pub id: u64,
    pub disk: String,
    pub source_path: String,
    pub rendition_path: Option<String>,
    pub status: String,
    pub metadata: Option<String>,
    pub processing_provider: Option<String>,
    pub provider_video_id: Option<String>,
    pub provider_metadata: Option<String>,
}

#[derive(FromRow)]
pub struct AssetTrackRow {
    pub disk: String,
    pub path: String,
}

#[derive(FromRow)]
pub struct StreamMappingRow {
    pub id: u64,
    pub url_type: Option<String>,
    pub url: Option<String>,
    pub quality: Option<String>,
}

#[derive(FromRow)]
pub struct PlaybackSessionRow {
    pub id: u64,
    pub session_id: String,
    pub user_id: u64,
    pub device_token_id: u64,
    pub profile_id: u64,
    pub content_id: String,
    pub content_type: String,
    pub ended_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
pub struct UserEligibilityRow {
    pub status: Option<i8>,
    pub is_banned: Option<i8>,
}

#[derive(FromRow)]
pub struct SubscriptionLimitRow {
    #[allow(dead_code)]
    pub plan_type: Option<String>,
    pub plan_level: Option<i64>,
    pub sub_level: Option<i64>,
}

#[derive(FromRow)]
pub struct ServeMediaUserRow {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub mobile: Option<String>,
    pub user_type: Option<String>,
    pub is_subscribe: Option<i8>,
    pub is_parental_lock_enable: Option<i8>,
    pub pin: Option<String>,
    pub file_url: Option<String>,
}

pub struct AuthzSuccess {
    pub content: ContentRow,
    pub profile: ProfileRow,
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub enum AuthzStatus {
    Forbidden,
    ServiceUnavailable,
}

pub struct AuthzFailure {
    pub message: String,
    pub status: AuthzStatus,
}

impl AuthzFailure {
    pub fn forbidden(message: impl Into<String>) -> Self {
        Self {
            message: message.into(),
            status: AuthzStatus::Forbidden,
        }
    }

    pub fn service_unavailable(message: impl Into<String>) -> Self {
        Self {
            message: message.into(),
            status: AuthzStatus::ServiceUnavailable,
        }
    }
}

pub struct GeoHeaderContext {
    pub remote_ip: Option<IpAddr>,
    pub country_code_raw: Option<String>,
}

pub struct SignedUrlHeaders {
    pub host: Option<String>,
    pub proto: String,
}

pub enum ServiceOutcome<T> {
    Ok(T),
    ApiJsonError { status_code: u16, message: String },
}

pub enum ServeMediaOutput {
    Playlist(String),
    Segment { bytes: Vec<u8>, mime: &'static str },
}
