use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct GenreFilters {
    pub search: Option<String>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow, Serialize)]
struct GenreRecord {
    id: String,
    name: String,
    name_bn: Option<String>,
    file_url: Option<String>,
    status: i64,
}

#[derive(Serialize)]
struct GenreItem {
    id: String,
    name: String,
    title: String,
    name_bn: Option<String>,
    name_en: String,
    poster_image: Option<String>,
    status: i64,
}

pub async fn index(Query(filters): Query<GenreFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let search = filters.search.as_deref().map(str::trim).filter(|term| !term.is_empty());

    let mut query = db::table("genres")
        .select(["id", "name", "name_bn", "file_url", "status"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());

    if let Some(search) = search {
        query = query.filter(col("name").like(format!("%{search}%")));
    }

    let genres = query
        .order_by(col("updated_at").desc())
        .order_by(col("id").desc())
        .paginate::<GenreRecord>(per_page)
        .await?;

    let response_data = serde_json::to_value(genres.map(GenreItem::from))?;

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Genres list",
        "data": response_data,
    })))
}

impl From<GenreRecord> for GenreItem {
    fn from(record: GenreRecord) -> Self {
        let poster_image = public_asset_url(record.file_url.clone(), "genre", "image");

        Self {
            id: record.id,
            name: record.name.clone(),
            title: record.name.clone(),
            name_en: record.name,
            name_bn: record.name_bn,
            poster_image,
            status: record.status,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::GenreRecord;

    #[test]
    fn genre_response_preserves_english_and_bangla_names_and_only_exposes_absolute_artwork() {
        let item = super::GenreItem::from(GenreRecord {
            id: "019a7c11-2d72-7a20-a65f-11aa22334455".into(),
            name: "Documentary".into(),
            name_bn: Some("প্রামাণ্যচিত্র".into()),
            file_url: Some("genres/documentary.jpg".into()),
            status: 1,
        });

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["name"], "Documentary");
        assert_eq!(json["title"], "Documentary");
        assert_eq!(json["name_en"], "Documentary");
        assert_eq!(json["name_bn"], "প্রামাণ্যচিত্র");
        assert!(json["poster_image"].is_null());
    }
}
