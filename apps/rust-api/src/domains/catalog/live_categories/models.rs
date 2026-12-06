use serde::Deserialize;
use sqlx::FromRow;

#[derive(Default, Deserialize)]
pub struct CategoryQuery {
    pub page: Option<i64>,
    pub per_page: Option<i64>,
    pub search: Option<String>,
    pub lang: Option<String>,
    pub locale: Option<String>,
}

#[derive(FromRow)]
pub struct CategoryRow {
    pub id: String,
    pub name: String,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub file_url: Option<String>,
    pub status: i8,
}

#[derive(FromRow)]
pub struct ChannelRow {
    pub id: String,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub poster_url: Option<String>,
    pub thumb_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_level: Option<i64>,
    pub status: i8,
    pub access: Option<String>,
}
