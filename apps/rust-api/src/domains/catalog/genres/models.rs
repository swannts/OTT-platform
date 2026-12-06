use serde::{Deserialize, Serialize};
use sqlx::FromRow;

#[derive(Default, Deserialize)]
pub struct GenreQuery {
    pub per_page: Option<i64>,
    pub page: Option<i64>,
    pub search: Option<String>,
    pub is_ajax: Option<String>,
}

#[derive(FromRow)]
pub struct GenreRow {
    pub id: i64,
    pub name: String,
    pub name_bn: Option<String>,
    pub file_url: Option<String>,
    pub status: i8,
}

#[derive(Serialize)]
pub struct GenreItem {
    pub id: i64,
    pub name: String,
    pub title: String,
    pub name_bn: Option<String>,
    pub name_en: String,
    pub poster_image: String,
    pub status: i8,
}
