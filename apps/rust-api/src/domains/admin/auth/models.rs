use serde::Deserialize;
use sqlx::FromRow;

pub const USER_MORPH: &str = "App\\Models\\User";

#[derive(FromRow)]
pub struct TokenIdentity {
    pub token_id: u64,
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
}

#[derive(FromRow)]
pub struct DashboardCounts {
    pub viewers: i64,
    pub subscribers: i64,
    pub movies: i64,
    pub series: i64,
    pub videos: i64,
    #[sqlx(rename = "liveChannels")]
    pub live_channels: i64,
}

#[derive(Default, Deserialize)]
pub struct PermissionFilters {
    pub search: Option<String>,
    pub module: Option<String>,
}

#[derive(FromRow)]
pub struct PermissionRoleRow {
    pub permission_name: String,
    pub role_id: Option<u64>,
    pub role_name: Option<String>,
    pub role_title: Option<String>,
}
