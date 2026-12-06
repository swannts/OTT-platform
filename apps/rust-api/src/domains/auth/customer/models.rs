use chrono::{NaiveDate, NaiveDateTime};
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

#[derive(Debug, Clone, FromRow)]
pub struct UserRecord {
    pub id: u64,
    pub username: Option<String>,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub mobile: Option<String>,
    pub login_type: Option<String>,
    pub file_url: Option<String>,
    pub gender: Option<String>,
    pub date_of_birth: Option<NaiveDate>,
    pub email_verified_at: Option<NaiveDateTime>,
    pub password: String,
    pub is_banned: i8,
    pub is_subscribe: i8,
    pub status: i8,
    pub last_notification_seen: Option<NaiveDateTime>,
    pub address: Option<String>,
    pub user_type: Option<String>,
    pub country_code: Option<String>,
    pub pin: Option<String>,
    pub pin_hash: Option<String>,
    pub otp: Option<String>,
    pub is_parental_lock_enable: Option<i8>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
    pub deleted_at: Option<NaiveDateTime>,
}

impl UserRecord {
    pub fn full_name(&self) -> String {
        let first = self.first_name.as_deref().unwrap_or("");
        let last = self.last_name.as_deref().unwrap_or("");
        let joined = format!("{first} {last}").trim().to_owned();
        if joined.is_empty() {
            self.email.clone()
        } else {
            joined
        }
    }
}

#[derive(Debug, Clone, FromRow)]
pub struct SubscriptionRecord {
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
    pub payment_id: Option<i64>,
    pub device_id: Option<String>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
pub struct DeviceRecord {
    pub id: u64,
    pub user_id: Option<i64>,
    pub device_id: Option<String>,
    pub device_name: Option<String>,
    pub active_profile: Option<String>,
    pub platform: Option<String>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
    pub deleted_at: Option<NaiveDateTime>,
}

#[derive(Debug, Clone, FromRow)]
pub struct UserProfileLinks {
    pub about_self: Option<String>,
    pub expert: Option<String>,
    pub facebook_link: Option<String>,
    pub instagram_link: Option<String>,
    pub twitter_link: Option<String>,
    pub dribbble_link: Option<String>,
}

#[derive(Deserialize)]
pub struct RegisterPayload {
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub username: Option<String>,
    pub email: Option<String>,
    pub password: Option<String>,
    pub mobile: Option<String>,
    pub address: Option<String>,
    pub date_of_birth: Option<String>,
    pub login_type: Option<String>,
    pub gender: Option<String>,
    pub country_code: Option<String>,
    pub is_ajax: Option<Value>,
    pub device_name: Option<String>,
    pub platform: Option<String>,
}

#[derive(Deserialize)]
pub struct LoginPayload {
    pub email: Option<String>,
    pub password: Option<String>,
    pub device_name: Option<String>,
    pub platform: Option<String>,
}

#[derive(Deserialize)]
pub struct SocialLoginPayload {
    pub login_type: Option<String>,
    pub email: Option<String>,
    pub mobile: Option<String>,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub password: Option<String>,
    pub user_type: Option<String>,
    pub device_name: Option<String>,
    pub platform: Option<String>,
}

#[derive(Deserialize)]
pub struct ForgotPasswordPayload {
    pub email: Option<String>,
}

#[derive(Deserialize)]
pub struct CheckMobilePayload {
    pub mobile: Option<String>,
}

#[derive(Deserialize)]
pub struct UpdateProfilePayload {
    pub email: Option<String>,
    pub mobile: Option<String>,
    pub date_of_birth: Option<String>,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub gender: Option<String>,
    pub address: Option<String>,
    pub country_code: Option<String>,
    pub username: Option<String>,
}

#[derive(Deserialize)]
pub struct ChangePasswordPayload {
    pub old_password: Option<String>,
    pub new_password: Option<String>,
    pub device_name: Option<String>,
    pub platform: Option<String>,
}

#[derive(Deserialize)]
pub struct PinPayload {
    pub pin: Option<Value>,
}

#[derive(Deserialize)]
pub struct VerifyOtpPayload {
    pub otp: Option<String>,
}

#[derive(Deserialize)]
pub struct ParentalLockPayload {
    pub is_parental_lock_enable: Option<Value>,
}

pub enum ServiceReply {
    Json { status: u16, body: Value },
    Ok { message: &'static str, data: Value },
    RawJson(Value),
}
