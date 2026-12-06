use serde::Deserialize;
use serde_json::Value;
use sqlx::{types::chrono::NaiveDateTime, FromRow};

#[derive(Default, Deserialize)]
pub struct AppConfigQuery {
    pub device_id: Option<String>,
}

#[derive(FromRow)]
pub struct SettingPair {
    pub name: Option<String>,
    pub val: Option<String>,
}

#[derive(FromRow)]
pub struct CurrencyRow {
    pub currency_name: String,
    pub currency_symbol: Option<String>,
    pub currency_code: String,
    pub currency_position: String,
    pub no_of_decimal: u32,
    pub thousand_separator: Option<String>,
    pub decimal_separator: Option<String>,
}

#[derive(FromRow)]
pub struct TaxRow {
    pub id: u64,
    pub title: String,
    pub r#type: Option<String>,
    pub value: Option<f64>,
    pub status: Option<i8>,
}

#[derive(FromRow)]
pub struct MobileSettingRow {
    pub slug: Option<String>,
    pub value: Option<String>,
}

#[derive(FromRow)]
pub struct PlanLimitationRow {
    pub slug: Option<String>,
    pub status: Option<i8>,
}

#[derive(FromRow)]
pub struct SettingRow {
    pub id: u64,
    pub name: Option<String>,
    pub val: Option<String>,
    pub r#type: String,
    pub datatype: Option<String>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct SettingUpdateBody {
    pub val: Option<Value>,
    pub name: Option<String>,
}

#[derive(FromRow)]
pub struct NotificationRow {
    pub id: String,
    pub r#type: String,
    pub notifiable_id: u64,
    pub data: String,
    pub read_at: Option<NaiveDateTime>,
    pub archived_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct NotificationCreateBody {
    pub r#type: Option<String>,
    pub data: Option<Value>,
}

#[derive(Deserialize)]
pub struct NotificationUpdateBody {
    pub read: Option<bool>,
    pub data: Option<Value>,
}

#[derive(Default, Deserialize)]
pub struct NotificationListQuery {
    pub r#type: Option<String>,
}

#[derive(Deserialize)]
pub struct DeleteNotificationBody {
    pub r#type: Option<String>,
    pub id: Option<String>,
}

#[derive(Default, Deserialize)]
pub struct AdminNotificationQuery {
    pub status: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}
