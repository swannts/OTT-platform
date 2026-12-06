use serde::Deserialize;
use sqlx::FromRow;

#[derive(Debug, Deserialize)]
pub struct ChannelListQuery {
    pub category_id: Option<u64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct ChannelDetailsQuery {
    pub channel_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DeviceQuery {
    pub device_type: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct ChannelRow {
    pub id: u64,
    pub category_id: Option<u64>,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_level: Option<i64>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub status: Option<i8>,
    pub access: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub thumb_url: Option<String>,
    pub category_name: Option<String>,
    pub stream_type: Option<String>,
    pub embedded: Option<String>,
    pub server_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct CategoryRow {
    pub id: u64,
    pub name: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub file_url: Option<String>,
    pub status: Option<i8>,
}

#[derive(Debug, FromRow)]
pub struct BannerRow {
    pub type_id: Option<u64>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct PlanRow {
    pub id: u64,
    pub name: Option<String>,
    pub identifier: Option<String>,
    pub level: Option<i64>,
    pub price: Option<f64>,
    pub duration: Option<String>,
    pub duration_value: Option<i64>,
    pub status: Option<i8>,
}
