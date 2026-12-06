use serde::Serialize;
use sqlx::FromRow;

#[derive(FromRow)]
pub struct SettingRow {
    pub name: String,
    pub val: Option<String>,
}

#[derive(Serialize)]
pub struct ShortDramaConfigData {
    pub feature_name: Option<String>,
    pub feature_icon: Option<String>,
    pub is_active: bool,
}

#[derive(Serialize)]
pub struct ShortDramaConfigResponse {
    pub status: bool,
    pub message: &'static str,
    pub data: ShortDramaConfigData,
}
