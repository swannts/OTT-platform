use serde::Serialize;
use sqlx::FromRow;

#[derive(FromRow)]
pub struct SeoRow {
    pub meta_title: Option<String>,
    pub meta_keywords: Option<String>,
    pub meta_description: Option<String>,
    pub short_description: Option<String>,
    pub seo_image: Option<String>,
    pub canonical_url: Option<String>,
    pub google_site_verification: Option<String>,
}

#[derive(Serialize)]
pub struct SeoData {
    pub meta_title: Option<String>,
    pub meta_description: Option<String>,
    pub meta_keywords: Vec<String>,
    pub seo_image: Option<String>,
    pub canonical_url: Option<String>,
    pub google_site_verification: Option<String>,
}

#[derive(Serialize)]
pub struct SeoResponse {
    pub status: bool,
    pub message: &'static str,
    pub data: SeoData,
}
