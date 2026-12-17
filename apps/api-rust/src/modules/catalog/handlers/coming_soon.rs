use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct ComingSoonFilters {
    #[serde(rename = "type")]
    pub kind: Option<String>,
    pub is_restricted: Option<i64>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow)]
struct ComingSoonRecord {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    content_type: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    movie_access: Option<String>,
    language: Option<String>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    poster_url: Option<String>,
    thumbnail_url: Option<String>,
    is_restricted: Option<i64>,
}

#[derive(Serialize)]
struct ComingSoonItem {
    id: String,
    name: Option<String>,
    title: Option<String>,
    name_bn: Option<String>,
    name_en: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    description_en: Option<String>,
    #[serde(rename = "type")]
    kind: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    movie_access: Option<String>,
    language: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_image: Option<String>,
    thumbnail_image: Option<String>,
    is_restricted: bool,
    is_in_watchlist: bool,
    is_remind: bool,
}

pub async fn index(Query(filters): Query<ComingSoonFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let today = laravel::now().format("%Y-%m-%d").to_string();

    let mut query = db::table("entertainments")
        .select([
            "id",
            "name",
            "name_bn",
            "slug",
            "description",
            "description_bn",
            "type as content_type",
            "trailer_url_type",
            "trailer_url",
            "movie_access",
            "language",
            "duration",
            "release_date",
            "poster_url",
            "thumbnail_url",
            "is_restricted",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("release_date").gt(&today));

    match filters.kind.as_deref().map(str::trim) {
        Some("movie") => {
            query = query.filter(col("type").eq("movie"));
        }
        Some("tvshow") => {
            query = query.filter(col("type").eq("tvshow"));
        }
        _ => {
            query = query.filter(col("type").is_in(["movie", "tvshow"]));
        }
    }

    if let Some(is_restricted) = filters.is_restricted {
        query = query.filter(col("is_restricted").eq(is_restricted));
    }

    let records: Vec<ComingSoonRecord> = query
        .order_by(col("release_date").asc())
        .order_by(col("id").desc())
        .limit(per_page)
        .get()
        .await?;

    let items: Vec<ComingSoonItem> = records.into_iter().map(ComingSoonItem::from).collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Coming soon list retrieved successfully",
        "data": items,
    })))
}

impl From<ComingSoonRecord> for ComingSoonItem {
    fn from(record: ComingSoonRecord) -> Self {
        let asset_type = record.content_type.clone().unwrap_or_else(|| "movie".to_owned());
        Self {
            id: record.id,
            title: record.name.clone(),
            name_en: record.name.clone(),
            name: record.name,
            name_bn: record.name_bn,
            slug: record.slug,
            description_en: record.description.clone(),
            description: record.description,
            description_bn: record.description_bn,
            kind: record.content_type,
            trailer_url_type: record.trailer_url_type,
            trailer_url: record.trailer_url,
            movie_access: record.movie_access,
            language: record.language,
            duration: record.duration,
            release_date: record.release_date.map(|date| date.to_string()),
            poster_image: public_asset_url(record.poster_url, &asset_type, "image"),
            thumbnail_image: public_asset_url(record.thumbnail_url, &asset_type, "image"),
            is_restricted: record.is_restricted.unwrap_or(0) != 0,
            is_in_watchlist: false,
            is_remind: false,
        }
    }
}
