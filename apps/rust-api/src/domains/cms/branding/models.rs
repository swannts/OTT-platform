use serde::Serialize;
use sqlx::FromRow;

#[derive(FromRow)]
pub struct SettingRow {
    pub name: String,
    pub val: Option<String>,
}

#[derive(Serialize)]
pub struct BrandingData {
    pub platform_name: String,
    pub business_name: String,
    pub description: Option<String>,
    pub support_email: Option<String>,
    pub support_phone: Option<String>,
    pub copyright_text: Option<String>,
}

#[derive(Serialize)]
pub struct BrandingMeta {
    pub request_id: String,
}

#[derive(Serialize)]
pub struct BrandingResponse {
    pub success: bool,
    pub data: BrandingData,
    pub meta: BrandingMeta,
}
