use chrono::{NaiveDate, NaiveDateTime};
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

#[derive(Debug, Clone, FromRow)]
pub struct UserRow {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub mobile: Option<String>,
    pub gender: Option<String>,
    pub date_of_birth: Option<NaiveDate>,
    pub login_type: Option<String>,
    pub email_verified_at: Option<NaiveDateTime>,
    pub is_banned: i8,
    pub is_subscribe: i8,
    pub status: i8,
    pub last_notification_seen: Option<NaiveDateTime>,
    pub file_url: Option<String>,
    pub user_type: Option<String>,
    pub is_parental_lock_enable: Option<i8>,
    pub country_code: Option<String>,
    pub address: Option<String>,
    pub pin: Option<String>,
    pub pin_hash: Option<String>,
}

#[derive(Debug, Clone, FromRow)]
pub struct SubscriptionRow {
    pub id: u64,
    pub plan_id: Option<i64>,
    pub user_id: Option<i64>,
    pub start_date: Option<NaiveDateTime>,
    pub end_date: Option<NaiveDateTime>,
    pub status: Option<String>,
    pub amount: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub tax_amount: Option<f64>,
    pub total_amount: Option<f64>,
    pub name: Option<String>,
    pub identifier: Option<String>,
    #[sqlx(rename = "type")]
    pub plan_interval_type: Option<String>,
    pub duration: Option<i64>,
    pub level: i64,
    pub plan_type: Option<String>,
}

#[derive(Debug, Clone, FromRow)]
pub struct DeviceRow {
    pub id: u64,
    pub user_id: Option<i64>,
    pub sanctum_token_id: Option<u64>,
    pub device_id: Option<String>,
    pub device_name: Option<String>,
    pub active_profile: Option<String>,
    pub platform: Option<String>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
pub struct MultiProfileRow {
    pub id: u64,
    pub user_id: u64,
    pub name: String,
    pub avatar: Option<String>,
    pub is_child_profile: i8,
}

#[derive(Debug, Clone, FromRow)]
pub struct WatchlistRow {
    pub id: u64,
    pub entertainment_id: Option<i64>,
    pub user_id: Option<i64>,
    pub profile_id: Option<i64>,
    pub entertainment_type: Option<String>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
pub struct ContinueWatchRow {
    pub id: u64,
    pub entertainment_id: Option<i64>,
    pub user_id: Option<i64>,
    pub profile_id: Option<i64>,
    pub entertainment_type: Option<String>,
    pub episode_id: Option<i64>,
    pub watched_time: Option<String>,
    pub total_watched_time: Option<String>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(Default, Deserialize)]
pub struct ProfileDetailsQuery {
    pub profile_id: Option<u64>,
}

#[derive(Deserialize)]
pub struct DeviceLogoutQuery {
    pub id: Option<u64>,
}

#[derive(Deserialize)]
pub struct RevokeDevicePayload {
    pub device_id: Option<u64>,
}

#[derive(Default, Deserialize)]
pub struct ProfileListQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct SaveUserProfilePayload {
    pub id: Option<u64>,
    pub name: Option<String>,
    pub is_child_profile: Option<Value>,
    pub avatar: Option<String>,
}

#[derive(Deserialize)]
pub struct DeleteUserProfilePayload {
    pub profile_id: Option<u64>,
}

#[derive(Default, Deserialize)]
pub struct SelectProfilePayload {
    pub pin: Option<Value>,
}

pub enum ServiceReply {
    Json { status: u16, body: Value },
    Ok { message: &'static str, data: Value },
}
