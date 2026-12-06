use chrono::{DateTime, Utc};
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

#[derive(Deserialize)]
pub struct SessionRequest {
    pub session_id: String,
}

#[derive(Deserialize)]
pub struct CheckSessionRequest {
    pub session_id: String,
    pub device_name: Option<String>,
    pub platform: Option<String>,
}

#[derive(Deserialize)]
pub struct WebQrScanRequest {
    pub session_id: String,
    #[serde(rename = "type")]
    pub qr_type: Option<String>,
}

#[derive(FromRow)]
pub struct TvSessionRow {
    pub id: u64,
    pub session_id: String,
    pub user_id: Option<u64>,
    pub confirmed_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
pub struct WebQrSessionRow {
    pub id: u64,
    pub created_at: DateTime<Utc>,
}

#[derive(FromRow)]
pub struct TvUserRow {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub mobile: Option<String>,
    pub login_type: Option<String>,
    pub gender: Option<String>,
    pub date_of_birth: Option<chrono::NaiveDate>,
    pub email_verified_at: Option<DateTime<Utc>>,
    pub is_banned: Option<i8>,
    pub is_subscribe: Option<i8>,
    pub user_type: Option<String>,
    pub is_parental_lock_enable: Option<i8>,
    pub status: Option<i8>,
    pub last_notification_seen: Option<DateTime<Utc>>,
    pub created_at: Option<DateTime<Utc>>,
    pub updated_at: Option<DateTime<Utc>>,
    pub deleted_at: Option<DateTime<Utc>>,
    pub file_url: Option<String>,
    pub country_code: Option<String>,
    pub address: Option<String>,
}

impl TvUserRow {
    pub fn full_name(&self) -> String {
        match (&self.first_name, &self.last_name) {
            (Some(f), Some(l)) if !f.is_empty() || !l.is_empty() => {
                format!("{f} {l}").trim().to_owned()
            }
            (Some(f), None) if !f.is_empty() => f.clone(),
            _ => self.email.clone(),
        }
    }
}

#[derive(FromRow)]
pub struct DeviceRow {
    pub id: u64,
    pub user_id: Option<u64>,
    pub device_id: Option<String>,
    pub device_name: Option<String>,
    pub active_profile: Option<String>,
    pub platform: Option<String>,
    pub created_at: Option<DateTime<Utc>>,
    pub updated_at: Option<DateTime<Utc>>,
    pub deleted_at: Option<DateTime<Utc>>,
}

#[derive(FromRow)]
pub struct SubscriptionRow {
    pub id: u64,
    pub plan_id: Option<u64>,
    pub user_id: Option<u64>,
    pub device_id: Option<String>,
    pub name: Option<String>,
    pub identifier: Option<String>,
    #[sqlx(rename = "type")]
    pub plan_interval_type: Option<String>,
    pub duration: Option<i64>,
    pub level: Option<i64>,
    pub amount: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub tax_amount: Option<f64>,
    pub total_amount: Option<f64>,
    pub plan_type: Option<String>,
    pub status: Option<String>,
    pub is_manual: Option<i8>,
    pub payment_id: Option<u64>,
    pub start_date: Option<DateTime<Utc>>,
    pub end_date: Option<DateTime<Utc>>,
    pub created_at: Option<DateTime<Utc>>,
    pub updated_at: Option<DateTime<Utc>>,
}

pub enum ServiceReply {
    Json { status: u16, body: Value },
    Ok { message: &'static str, data: Value },
}
