use serde::{Deserialize, Serialize};
use sqlx::FromRow;

#[derive(Deserialize)]
pub struct ListQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(FromRow)]
pub struct PageRow {
    pub id: u64,
    pub slug: String,
    pub name: String,
}

#[derive(FromRow)]
pub struct FaqRow {
    pub id: u64,
    pub question: String,
    pub answer: String,
    pub status: Option<i8>,
    pub created_by: Option<u32>,
    pub updated_by: Option<u32>,
    pub deleted_by: Option<u32>,
    pub created_at: Option<String>,
    pub updated_at: Option<String>,
    pub deleted_at: Option<String>,
    pub feature_media_id: Option<u64>,
    pub feature_file_name: Option<String>,
    pub feature_disk: Option<String>,
}

#[derive(Serialize)]
pub struct PageResource {
    pub id: u64,
    pub slug: String,
    pub name: String,
    pub url: String,
}

#[derive(Serialize)]
pub struct FaqResource {
    pub id: u64,
    pub question: String,
    pub answer: String,
    pub status: Option<i8>,
    pub created_by: Option<u32>,
    pub updated_by: Option<u32>,
    pub deleted_by: Option<u32>,
    pub created_at: Option<String>,
    pub updated_at: Option<String>,
    pub deleted_at: Option<String>,
    pub feature_image: String,
}
