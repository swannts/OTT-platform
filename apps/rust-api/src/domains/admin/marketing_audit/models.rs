use chrono::{NaiveDate, NaiveDateTime};
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

pub const ANALYTICS_GROUP_PERMISSIONS: [(&str, &str); 5] = [
    ("audience", "analytics.audience.view"),
    ("subscriptions", "analytics.subscriptions.view"),
    ("content", "analytics.content.view"),
    ("revenue", "analytics.revenue.view"),
    ("playback", "analytics.playback.view"),
];

pub const HOMEPAGE_SECTIONS: [(&str, &str, &str); 6] = [
    ("latest-movies", "Trending Now", "এখন ট্রেন্ডিং"),
    ("live-now", "Live Now", "সরাসরি সম্প্রচার"),
    ("top-10", "Top 10 Today", "আজকের শীর্ষ ১০"),
    (
        "popular-tvshows",
        "Popular TV Shows & Series",
        "জনপ্রিয় টিভি শো ও সিরিজ",
    ),
    ("popular-movies", "Popular Movies", "জনপ্রিয় সিনেমা"),
    (
        "pay-per-view",
        "Pay-Per-View Exclusives",
        "পে-পার-ভিউ এক্সক্লুসিভ",
    ),
];

#[derive(Default, Deserialize)]
pub struct CastDetailsQuery {
    pub id: Option<u64>,
    pub r#type: Option<String>,
}

#[derive(FromRow)]
pub struct CastCrewDetailRow {
    pub name: Option<String>,
    pub r#type: Option<String>,
    pub bio: Option<String>,
    pub place_of_birth: Option<String>,
    pub dob: Option<String>,
    pub file_url: Option<String>,
}

#[derive(FromRow)]
pub struct TrackClickRow {
    pub id: u64,
    pub variant: String,
    pub destination_url: Option<String>,
    pub variant_b: Option<String>,
}

#[derive(FromRow)]
pub struct UnsubscribeDeliveryRow {
    pub id: u64,
    pub user_id: u64,
}

#[derive(FromRow)]
pub struct ConsentRow {
    pub channel: String,
    pub consented: i8,
    pub consented_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct ConsentUpdateBody {
    pub channel: String,
    pub consented: bool,
}

#[derive(Default, Deserialize)]
pub struct AuditQuery {
    pub actor_id: Option<u64>,
    pub action: Option<String>,
    pub resource_type: Option<String>,
    pub resource_id: Option<String>,
    pub outcome: Option<String>,
    pub from: Option<String>,
    pub to: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(FromRow)]
pub struct AuditLogRow {
    pub id: u64,
    pub actor_id: Option<u64>,
    pub actor_first_name: Option<String>,
    pub actor_last_name: Option<String>,
    pub actor_email: Option<String>,
    pub action: String,
    pub resource_type: Option<String>,
    pub resource_id: Option<String>,
    pub request_id: Option<String>,
    pub before_values: Option<String>,
    pub after_values: Option<String>,
    pub outcome: String,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(Default, Deserialize)]
pub struct AnalyticsQuery {
    pub from: Option<String>,
    pub to: Option<String>,
    #[allow(dead_code)]
    pub content_type: Option<String>,
    #[allow(dead_code)]
    pub content_id: Option<String>,
    #[allow(dead_code)]
    pub platform: Option<String>,
    pub group: Option<String>,
}

#[derive(FromRow)]
pub struct PopularRow {
    pub id: u64,
    pub name: Option<String>,
    pub r#type: Option<String>,
    pub view_count: i64,
}

#[derive(FromRow)]
pub struct ReportRunRow {
    pub id: u64,
    pub metric_group: String,
    pub date_from: Option<NaiveDate>,
    pub date_to: Option<NaiveDate>,
    pub scheduled_at: Option<NaiveDateTime>,
    pub status: String,
    pub error_code: Option<String>,
    pub generated_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(Default, Deserialize)]
pub struct PageQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct ScheduleReportBody {
    pub group: String,
    pub from: String,
    pub to: String,
    pub scheduled_at: String,
}

#[derive(Default, Deserialize)]
pub struct CampaignsQuery {
    pub status: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(FromRow)]
pub struct CampaignFullRow {
    pub id: u64,
    pub name: String,
    pub slug: Option<String>,
    pub kind: String,
    pub channel: Option<String>,
    pub status: String,
    pub audience_segment: String,
    pub subject: Option<String>,
    pub body: String,
    pub call_to_action: Option<String>,
    pub destination_url: Option<String>,
    pub coupon_id: Option<u64>,
    pub featured_content: Option<String>,
    pub landing_page: Option<String>,
    pub variant_b: Option<String>,
    pub variant_b_percent: u8,
    pub scheduled_at: Option<NaiveDateTime>,
    pub expires_at: Option<NaiveDateTime>,
    pub created_by: u64,
    pub approved_by: Option<u64>,
    pub approved_at: Option<NaiveDateTime>,
    pub published_at: Option<NaiveDateTime>,
    pub deactivated_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
    pub recipients_count: i64,
    pub sent_count: i64,
    pub failed_count: i64,
}

#[derive(Deserialize)]
pub struct CampaignInput {
    pub name: String,
    pub slug: Option<String>,
    pub kind: String,
    pub channel: Option<String>,
    pub audience_segment: String,
    pub subject: Option<String>,
    pub body: String,
    pub call_to_action: Option<String>,
    pub destination_url: Option<String>,
    pub coupon_id: Option<u64>,
    pub featured_content: Option<Vec<u64>>,
    pub landing_page: Option<Value>,
    pub variant_b: Option<Value>,
    pub variant_b_percent: Option<u8>,
}

#[derive(Deserialize)]
pub struct RejectCampaignBody {
    pub review_note: String,
}

#[derive(Deserialize)]
pub struct ScheduleCampaignBody {
    pub scheduled_at: String,
    pub expires_at: Option<String>,
}

#[derive(FromRow)]
pub struct CampaignDeliveryAgg {
    pub channel: String,
    pub variant: String,
    pub status: String,
    pub count: i64,
    pub opens: Option<i64>,
    pub clicks: Option<i64>,
}

#[derive(FromRow)]
pub struct BannerRow {
    pub id: u64,
    pub title: Option<String>,
    pub banner_for: Option<String>,
    pub r#type: Option<String>,
    pub type_id: Option<String>,
    pub type_name: Option<String>,
    pub type_name_bn: Option<String>,
    pub file_url: Option<String>,
    pub poster_url: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub click_url: Option<String>,
    pub status: i8,
    pub starts_at: Option<NaiveDateTime>,
    pub ends_at: Option<NaiveDateTime>,
    pub created_by: Option<u64>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct BannerInput {
    pub title: String,
    pub banner_for: String,
    pub r#type: Option<String>,
    pub type_id: Option<String>,
    pub type_name: Option<String>,
    pub type_name_bn: Option<String>,
    pub file_url: Option<String>,
    pub poster_url: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub click_url: Option<String>,
    pub status: bool,
    pub starts_at: Option<String>,
    pub ends_at: Option<String>,
}

#[derive(FromRow)]
pub struct HomepageMovieRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub poster_url: Option<String>,
    pub thumbnail_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub release_date: Option<String>,
    pub imdb_rating: Option<String>,
    pub movie_access: Option<String>,
}

#[derive(Default, Deserialize)]
pub struct HomepageCatalogQuery {
    pub search: Option<String>,
    pub page: Option<u64>,
}

#[derive(FromRow)]
pub struct HomepageRevisionRow {
    pub id: u64,
    pub change_type: String,
    pub created_at: Option<NaiveDateTime>,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
}

#[derive(Deserialize)]
pub struct UninstallBody {
    pub confirm: Option<String>,
}
