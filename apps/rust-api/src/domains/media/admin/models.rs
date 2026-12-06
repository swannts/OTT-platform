use chrono::{DateTime, NaiveDate, NaiveDateTime, Utc};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::FromRow;

pub fn fmt_dt(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).to_rfc3339())
}

pub fn fmt_date(d: Option<NaiveDate>) -> Option<String> {
    d.map(|v| v.format("%Y-%m-%d").to_string())
}

pub fn bunny_env(key: &str) -> String {
    std::env::var(key).unwrap_or_default()
}

pub fn bunny_enabled() -> bool {
    matches!(
        bunny_env("BUNNY_STREAM_ENABLED").to_lowercase().as_str(),
        "true" | "1" | "yes"
    )
}

pub fn app_url() -> String {
    std::env::var("APP_URL")
        .ok()
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| "http://localhost:8000".to_owned())
}

pub fn sign_preview_url(asset_id: u64, file: &str, ttl_secs: i64) -> String {
    use hmac::{Hmac, Mac};
    use sha2::Sha256;
    type HmacSha256 = Hmac<Sha256>;

    let expires = Utc::now().timestamp() + ttl_secs;
    let secret = std::env::var("APP_KEY").unwrap_or_else(|_| "ott-preview-key".to_owned());
    let path = format!("/api/admin/media/assets/{asset_id}/preview/{file}?expires={expires}");
    let mut mac = HmacSha256::new_from_slice(secret.as_bytes()).expect("hmac key");
    mac.update(path.as_bytes());
    let sig = hex::encode(mac.finalize().into_bytes());
    format!("{}{path}&signature={sig}", app_url().trim_end_matches('/'))
}

pub fn bunny_signed_cdn_url(
    host: &str,
    key: &str,
    path: &str,
    token_path: &str,
    ttl_seconds: i64,
) -> Value {
    use base64::{engine::general_purpose::URL_SAFE_NO_PAD, Engine};
    use hmac::{Hmac, Mac};
    use sha2::Sha256;
    type HmacSha256 = Hmac<Sha256>;

    let clamped = ttl_seconds.clamp(30, 3600);
    let expires = Utc::now().timestamp() + clamped;
    let mut mac = HmacSha256::new_from_slice(key.as_bytes()).expect("hmac");
    mac.update(format!("{token_path}{expires}").as_bytes());
    let sig_bytes = mac.finalize().into_bytes();
    let sig = URL_SAFE_NO_PAD.encode(sig_bytes);
    let encoded_tp: String = token_path
        .bytes()
        .map(|b| match b {
            b'/' => "%2F".to_owned(),
            _ => (b as char).to_string(),
        })
        .collect();
    let url = format!(
        "https://{host}/bcdn_token=HS256-{sig}&expires={expires}&token_path={encoded_tp}{path}"
    );
    json!({
        "url": url,
        "manifest_url": url,
        "expires_at": DateTime::from_timestamp(expires, 0).map(|d| d.to_rfc3339()),
        "expires_in_seconds": clamped,
    })
}

// ---------------------------------------------------------------------------
// Generic service outcome for custom HTTP status + JSON responses
// ---------------------------------------------------------------------------

pub enum ServiceOutcome<T> {
    Ok(T),
    StatusJson { status_code: u16, body: Value },
}

pub enum PreviewFileOutput {
    Playlist(String),
    Bytes(Vec<u8>),
}

// ---------------------------------------------------------------------------
// Input / Query DTOs
// ---------------------------------------------------------------------------

pub struct BunnyWebhookHeaders {
    pub signature_version: Option<String>,
    pub signature_algorithm: Option<String>,
    pub signature: String,
}

#[derive(Deserialize)]
pub struct BlurHashQuery {
    pub url: Option<String>,
}

#[derive(Deserialize)]
pub struct MediaAssetsQuery {
    pub status: Option<String>,
    pub category: Option<String>,
    pub quality_status: Option<String>,
    pub search: Option<String>,
    pub provider: Option<String>,
    pub sort: Option<String>,
    pub sort_dir: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct ArchivedQuery {
    pub search: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct ContentOptionsQuery {
    pub search: Option<String>,
}

#[derive(Deserialize)]
pub struct ProcessingJobsQuery {
    pub status: Option<String>,
    #[serde(rename = "type")]
    pub job_type: Option<String>,
    pub asset_id: Option<u64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct UpdateAssetInput {
    pub display_name: Option<String>,
    pub description: Option<Option<String>>,
    pub category: Option<String>,
}

#[derive(Deserialize)]
pub struct DestroyAssetInput {
    pub reason: Option<String>,
}

#[derive(Deserialize)]
pub struct SignedQuery {
    pub expires: Option<i64>,
    pub signature: Option<String>,
}

#[derive(Deserialize)]
pub struct ReviewQualityInput {
    pub decision: String,
    pub notes: String,
}

pub struct TrackUploadData {
    pub kind: String,
    pub language: String,
    pub display_name: Option<String>,
    pub role: String,
    pub is_default: bool,
    pub is_forced: bool,
    pub is_accessibility: bool,
    pub is_original: bool,
    pub is_dubbed: bool,
    pub sort_order: i32,
    pub file_bytes: Option<Vec<u8>>,
    pub file_name: String,
    pub mime_type: String,
}

#[derive(Deserialize)]
pub struct AttachContentInput {
    pub content_type: Option<String>,
    pub content_id: String,
}

#[derive(Deserialize)]
pub struct BeginUploadInput {
    pub file_name: String,
    pub size_bytes: u64,
    pub sha256: Option<String>,
    pub session_id: Option<String>,
    pub replaces_asset_id: Option<u64>,
    pub category: Option<String>,
    pub display_name: Option<String>,
}

pub struct ChunkUploadData {
    pub chunk_bytes: Option<Vec<u8>>,
    pub chunk_sha: Option<String>,
}

pub struct ArtworkUploadData {
    pub img_bytes: Option<Vec<u8>>,
    pub ext: String,
}

#[derive(Deserialize)]
pub struct VideosIndexQuery {
    pub search: Option<String>,
    pub status: Option<String>,
    pub access: Option<String>,
    pub media_source: Option<String>,
    pub artwork: Option<String>,
    pub review_status: Option<String>,
    pub sort_by: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct VideoInput {
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub short_desc: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub thumbnail_url: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    pub access: Option<String>,
    pub plan_id: Option<u64>,
    #[serde(rename = "IMDb_rating")]
    pub imdb_rating: Option<f64>,
    pub content_rating: Option<String>,
    pub is_restricted: Option<bool>,
    pub price: Option<f64>,
    pub purchase_type: Option<String>,
    pub access_duration: Option<i64>,
    pub discount: Option<f64>,
    pub available_for: Option<i64>,
}

#[derive(Deserialize)]
pub struct ReviewQueueQuery {
    pub status: Option<String>,
    pub content_type: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct SubmitContentInput {
    pub content_type: Option<String>,
}

#[derive(Deserialize)]
pub struct ReviewDecisionInput {
    pub note: Option<String>,
}

#[derive(Deserialize)]
pub struct LicenseWindowInput {
    pub starts_at: Option<Option<String>>,
    pub ends_at: Option<Option<String>>,
    pub allowed_country_codes: Option<Vec<String>>,
}

#[derive(Deserialize)]
pub struct ContractsQuery {
    pub content_type: Option<String>,
    pub content_id: Option<String>,
    pub expiring_days: Option<i64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct ContractInput {
    pub content_type: String,
    pub content_id: String,
    pub licensor: String,
    pub contract_reference: String,
    pub rights_start_date: Option<String>,
    pub rights_end_date: Option<String>,
    pub territory_codes: Vec<String>,
    pub notes: Option<String>,
}

pub struct ContractDocumentData {
    pub doc_bytes: Option<Vec<u8>>,
    pub ext: String,
}

pub struct ContractDownloadOutput {
    pub disposition: String,
    pub bytes: Vec<u8>,
}

#[derive(Deserialize)]
pub struct SchedulesQuery {
    pub channel_id: Option<String>,
    pub from: Option<String>,
    pub to: Option<String>,
    pub status: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct ScheduleInput {
    pub channel_id: String,
    pub title: String,
    pub title_bn: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub program_type: String,
    pub starts_at: String,
    pub ends_at: String,
}

#[derive(Deserialize)]
pub struct TransitionScheduleInput {
    pub status: String,
    pub reason: Option<String>,
}

#[derive(Deserialize)]
pub struct UpdateChannelStatusInput {
    pub status: bool,
    pub reason: String,
}

// ---------------------------------------------------------------------------
// SQLx FromRow Models
// ---------------------------------------------------------------------------

#[derive(FromRow)]
pub struct RecentUploadRow {
    pub id: u64,
    pub original_name: String,
    pub display_name: Option<String>,
    pub status: String,
    pub size_bytes: i64,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct RecentFailureRow {
    pub id: u64,
    pub media_asset_id: u64,
    pub failure_code: Option<String>,
    pub updated_at: Option<NaiveDateTime>,
    pub original_name: String,
    pub display_name: Option<String>,
}

#[derive(FromRow)]
pub struct StorageGroupRow {
    pub category: Option<String>,
    pub disk: String,
    pub bytes: i64,
    pub asset_count: i64,
}

#[derive(FromRow)]
pub struct LargestAssetRow {
    pub id: u64,
    pub display_name: Option<String>,
    pub original_name: String,
    pub category: Option<String>,
    pub disk: String,
    pub size_bytes: i64,
    pub status: String,
}

#[derive(FromRow)]
pub struct VersionRow {
    pub id: u64,
    pub version: i64,
    pub status: String,
    pub quality_status: Option<String>,
    pub is_active_version: i8,
    pub deleted_at: Option<NaiveDateTime>,
    pub original_name: String,
    pub size_bytes: i64,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct MediaAssetRow {
    pub id: u64,
    pub replaces_asset_id: Option<u64>,
    pub version: i64,
    pub is_active_version: i8,
    pub category: Option<String>,
    pub display_name: Option<String>,
    pub description: Option<String>,
    pub original_name: String,
    pub disk: String,
    pub source_path: String,
    pub rendition_path: Option<String>,
    pub mime_type: Option<String>,
    pub extension: Option<String>,
    pub size_bytes: i64,
    #[allow(dead_code)]
    pub sha256: Option<String>,
    pub status: String,
    pub upload_status: Option<String>,
    pub processing_provider: Option<String>,
    pub delivery_provider: Option<String>,
    pub provider_video_id: Option<String>,
    pub provider_library_id: Option<String>,
    pub provider_status: Option<String>,
    pub provider_error_code: Option<String>,
    pub provider_metadata: Option<String>,
    pub provider_synced_at: Option<NaiveDateTime>,
    pub metadata: Option<String>,
    pub tracks: Option<String>,
    pub quality_status: Option<String>,
    pub quality_notes: Option<String>,
    pub quality_reviewed_at: Option<NaiveDateTime>,
    pub failure_code: Option<String>,
    pub ready_at: Option<NaiveDateTime>,
    pub uploaded_by: Option<u64>,
    pub archived_at: Option<NaiveDateTime>,
    pub archive_reason: Option<String>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

impl MediaAssetRow {
    pub fn to_payload(&self, include_preview: bool) -> Value {
        let metadata: Value = self
            .metadata
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!({}));
        let provider_metadata: Value = self
            .provider_metadata
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or(Value::Null);
        let tracks_json: Value = self
            .tracks
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or(Value::Null);

        let proc_provider = self
            .processing_provider
            .as_deref()
            .filter(|s| !s.is_empty())
            .unwrap_or("local");

        let thumb_url = if include_preview && proc_provider == "bunny" && self.status == "ready" {
            self.provider_video_id.as_deref().and_then(|guid| {
                let host = bunny_env("BUNNY_STREAM_CDN_HOSTNAME");
                let key = bunny_env("BUNNY_STREAM_TOKEN_AUTH_KEY");
                if host.is_empty() || key.is_empty() {
                    None
                } else {
                    let ttl = bunny_env("BUNNY_STREAM_PREVIEW_TOKEN_TTL")
                        .parse::<i64>()
                        .unwrap_or(300);
                    let host_clean = host
                        .trim_start_matches("https://")
                        .trim_start_matches("http://");
                    bunny_signed_cdn_url(
                        host_clean,
                        &key,
                        &format!("/{guid}/thumbnail.jpg"),
                        &format!("/{guid}/"),
                        ttl,
                    )["url"]
                        .as_str()
                        .map(str::to_owned)
                }
            })
        } else if include_preview
            && self.disk == "private"
            && self.rendition_path.as_ref().is_some_and(|s| !s.is_empty())
        {
            Some(sign_preview_url(self.id, "poster.jpg", 120))
        } else {
            None
        };

        let streams = metadata.get("Streams").and_then(|v| v.as_array());
        let video_stream = streams.and_then(|arr| {
            arr.iter()
                .find(|s| s.get("codec_type").and_then(|c| c.as_str()) == Some("video"))
        });
        let audio_stream = streams.and_then(|arr| {
            arr.iter()
                .find(|s| s.get("codec_type").and_then(|c| c.as_str()) == Some("audio"))
        });

        let width = video_stream
            .and_then(|s| s.get("width").and_then(|v| v.as_i64()))
            .or_else(|| provider_metadata.get("width").and_then(|v| v.as_i64()))
            .unwrap_or(0);
        let height = video_stream
            .and_then(|s| s.get("height").and_then(|v| v.as_i64()))
            .or_else(|| provider_metadata.get("height").and_then(|v| v.as_i64()))
            .unwrap_or(0);
        let resolution = if width > 0 && height > 0 {
            Some(format!("{width}x{height}"))
        } else {
            None
        };
        let duration_seconds = metadata
            .pointer("/Format/duration")
            .and_then(|v| {
                v.as_f64()
                    .or_else(|| v.as_str().and_then(|s| s.parse().ok()))
            })
            .or_else(|| provider_metadata.get("duration").and_then(|v| v.as_f64()));

        json!({
            "id": self.id,
            "display_name": self.display_name,
            "category": self.category,
            "processing_provider": proc_provider,
            "delivery_provider": self.delivery_provider.as_deref().filter(|s| !s.is_empty()).unwrap_or("local"),
            "provider_video_id": self.provider_video_id,
            "provider_library_id": self.provider_library_id,
            "provider_status": self.provider_status,
            "provider_error_code": self.provider_error_code,
            "provider_metadata": provider_metadata,
            "provider_synced_at": fmt_dt(self.provider_synced_at),
            "upload_status": self.upload_status,
            "description": self.description,
            "original_name": self.original_name,
            "mime_type": self.mime_type,
            "extension": self.extension,
            "size_bytes": self.size_bytes,
            "status": self.status,
            "thumbnail_url": thumb_url,
            "version": self.version,
            "metadata": metadata,
            "tracks": tracks_json,
            "duration_seconds": duration_seconds,
            "resolution": resolution,
            "aspect_ratio": Value::Null,
            "frame_rate": video_stream.and_then(|s| s.get("avg_frame_rate").or_else(|| s.get("r_frame_rate"))).cloned().unwrap_or(Value::Null),
            "codec": video_stream.and_then(|s| s.get("codec_name")).cloned().unwrap_or(Value::Null),
            "audio_codec": audio_stream.and_then(|s| s.get("codec_name")).cloned().unwrap_or(Value::Null),
            "bitrate": metadata.pointer("/Format/bit_rate").cloned().unwrap_or(Value::Null),
            "storage_provider": self.disk,
            "quality_status": self.quality_status,
            "quality_notes": self.quality_notes,
            "quality_reviewed_at": fmt_dt(self.quality_reviewed_at),
            "updated_at": fmt_dt(self.updated_at),
            "archived_at": fmt_dt(self.archived_at),
            "archive_reason": self.archive_reason,
            "is_active_version": self.is_active_version != 0,
            "previous_asset_id": self.replaces_asset_id,
            "failure_code": self.failure_code,
            "ready_at": fmt_dt(self.ready_at),
            "created_at": fmt_dt(self.created_at),
        })
    }
}

#[derive(FromRow)]
pub struct ProcessingJobJoinRow {
    pub id: u64,
    pub media_asset_id: u64,
    pub asset_name: Option<String>,
    pub original_name: Option<String>,
    pub processing_provider: Option<String>,
    pub provider_status: Option<String>,
    pub provider_metadata: Option<String>,
    pub job_type: String,
    pub status: String,
    pub stage: Option<String>,
    pub progress: i32,
    pub priority: i32,
    pub worker_name: Option<String>,
    pub attempts: i32,
    pub max_attempts: i32,
    pub failure_code: Option<String>,
    pub failure_message: Option<String>,
    pub created_at: Option<NaiveDateTime>,
    pub started_at: Option<NaiveDateTime>,
    pub completed_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct UploadSessionRow {
    pub id: String,
    #[allow(dead_code)]
    pub user_id: u64,
    #[allow(dead_code)]
    pub media_asset_id: Option<u64>,
    #[allow(dead_code)]
    pub provider: Option<String>,
    #[allow(dead_code)]
    pub provider_video_id: Option<String>,
    pub original_name: String,
    pub display_name: String,
    pub category: String,
    pub total_size: i64,
    pub chunk_size: i64,
    pub chunk_count: i64,
    pub chunk_checksums: Option<String>,
    pub expected_sha256: Option<String>,
    pub replaces_asset_id: Option<u64>,
    pub status: String,
    pub expires_at: NaiveDateTime,
}

#[derive(FromRow)]
pub struct VideoRow {
    pub id: u64,
    pub name: String,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub short_desc: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub thumbnail_url: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<NaiveDate>,
    pub access: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_name: Option<String>,
    pub plan_level: Option<i64>,
    pub imdb_rating: Option<f64>,
    pub content_rating: Option<String>,
    pub is_restricted: i8,
    pub price: Option<f64>,
    pub purchase_type: Option<String>,
    pub access_duration: Option<i64>,
    pub discount: Option<f64>,
    pub available_for: Option<i64>,
    pub status: i8,
    pub media_asset_id: Option<u64>,
    pub updated_at: Option<NaiveDateTime>,
}

impl VideoRow {
    pub fn to_json(&self) -> Value {
        let plan = self.plan_id.map(|pid| {
            json!({
                "id": pid,
                "name": self.plan_name,
                "level": self.plan_level,
            })
        });
        json!({
            "id": self.id.to_string(),
            "name": self.name,
            "name_bn": self.name_bn,
            "slug": self.slug,
            "description": self.description,
            "description_bn": self.description_bn,
            "short_desc": self.short_desc,
            "poster_url": self.poster_url,
            "poster_tv_url": self.poster_tv_url,
            "thumbnail_url": self.thumbnail_url,
            "duration": self.duration,
            "release_date": fmt_date(self.release_date),
            "access": self.access.as_deref().filter(|s| !s.is_empty()).unwrap_or("free"),
            "plan_id": self.plan_id,
            "plan": plan,
            "IMDb_rating": self.imdb_rating,
            "content_rating": self.content_rating,
            "is_restricted": self.is_restricted != 0,
            "price": self.price,
            "purchase_type": self.purchase_type,
            "access_duration": self.access_duration,
            "discount": self.discount,
            "available_for": self.available_for,
            "status": if self.status != 0 { "published" } else { "draft" },
            "media_asset_id": self.media_asset_id,
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}

#[derive(FromRow)]
pub struct SubmissionRow {
    pub id: u64,
    pub content_type: String,
    pub content_id: String,
    pub revision: i64,
    pub status: String,
    pub submitted_by: Option<u64>,
    pub review_note: Option<String>,
    #[allow(dead_code)]
    pub snapshot_hash: String,
    pub submitted_at: Option<NaiveDateTime>,
    pub reviewed_at: Option<NaiveDateTime>,
    pub submitter_first: Option<String>,
    pub submitter_last: Option<String>,
    pub submitter_email: Option<String>,
}

#[derive(FromRow)]
pub struct ContractRow {
    pub id: u64,
    pub content_type: String,
    pub content_id: String,
    pub licensor: String,
    pub contract_reference: String,
    pub rights_start_date: Option<NaiveDate>,
    pub rights_end_date: Option<NaiveDate>,
    pub territory_codes: String,
    pub document_path: Option<String>,
    pub status: String,
    pub notes: Option<String>,
    pub created_at: Option<NaiveDateTime>,
}

impl ContractRow {
    pub fn to_json(&self) -> Value {
        let territories: Value = serde_json::from_str(&self.territory_codes).unwrap_or(json!([]));
        json!({
            "id": self.id,
            "content_type": self.content_type,
            "content_id": self.content_id,
            "licensor": self.licensor,
            "contract_reference": self.contract_reference,
            "rights_start_date": fmt_date(self.rights_start_date),
            "rights_end_date": fmt_date(self.rights_end_date),
            "territory_codes": territories,
            "document_attached": self.document_path.as_ref().is_some_and(|s| !s.is_empty()),
            "status": self.status,
            "notes": self.notes,
            "created_at": fmt_dt(self.created_at),
        })
    }
}

#[derive(FromRow)]
pub struct LiveChannelRow {
    pub id: u64,
    pub name: String,
    pub name_bn: Option<String>,
    pub status: i8,
    pub category_id: Option<u64>,
    pub poster_url: Option<String>,
    pub stream_configured: i64,
    pub schedule_count: i64,
}

#[derive(FromRow)]
pub struct ScheduleRow {
    pub id: u64,
    pub channel_id: String,
    pub channel_name: Option<String>,
    pub title: String,
    pub title_bn: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub program_type: String,
    pub status: String,
    pub starts_at: NaiveDateTime,
    pub ends_at: NaiveDateTime,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

impl ScheduleRow {
    pub fn to_json(&self) -> Value {
        json!({
            "id": self.id,
            "channel_id": self.channel_id,
            "channel_name": self.channel_name,
            "title": self.title,
            "title_bn": self.title_bn,
            "description": self.description,
            "description_bn": self.description_bn,
            "program_type": self.program_type,
            "status": self.status,
            "starts_at": fmt_dt(Some(self.starts_at)),
            "ends_at": fmt_dt(Some(self.ends_at)),
            "created_at": fmt_dt(self.created_at),
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}
