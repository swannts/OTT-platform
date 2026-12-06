use chrono::NaiveDateTime;
use serde::{Deserialize, Serialize};
use serde_json::Value;

#[derive(Clone, Default, Deserialize)]
pub struct Filters {
    pub category: Option<String>,
    pub featured: Option<String>,
    pub search: Option<String>,
    pub tag: Option<String>,
    pub per_page: Option<String>,
    pub page: Option<String>,
}

#[derive(Clone, Serialize, sqlx::FromRow)]
pub struct Blog {
    pub id: u64,
    pub title: String,
    pub title_bn: Option<String>,
    pub slug: String,
    pub summary: Option<String>,
    pub summary_bn: Option<String>,
    pub content: String,
    pub content_bn: Option<String>,
    pub image_url: Option<String>,
    pub category: String,
    pub category_bn: Option<String>,
    pub tags: Option<Value>,
    pub tags_bn: Option<Value>,
    pub author_name: String,
    pub author_avatar: Option<String>,
    pub reading_time: i32,
    pub views_count: u64,
    pub is_featured: bool,
    pub status: i8,
    pub published_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
    pub deleted_at: Option<NaiveDateTime>,
}

#[derive(Serialize, sqlx::FromRow)]
pub struct CategoryCount {
    pub category: String,
    pub count: i64,
}
