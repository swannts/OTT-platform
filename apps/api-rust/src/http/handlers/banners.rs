use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct BannerFilters {
    pub banner_for: Option<String>,
}

#[derive(db::FromRow)]
struct BannerRecord {
    id: String,
    banner_for: Option<String>,
    banner_type: Option<String>,
    type_id: Option<String>,
    type_name: Option<String>,
    type_name_bn: Option<String>,
    file_url: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    title: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    click_url: Option<String>,
}

#[derive(Serialize)]
struct BannerItem {
    id: String,
    banner_for: Option<String>,
    #[serde(rename = "type")]
    banner_type: Option<String>,
    type_id: Option<String>,
    type_name: Option<String>,
    type_name_bn: Option<String>,
    title: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    click_url: Option<String>,
    file_url: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
}

pub async fn index(Query(filters): Query<BannerFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let banner_for = normalize_banner_for(filters.banner_for.as_deref());
    let now_str = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();

    let records: Vec<BannerRecord> = db::table("banners")
        .select([
            "id",
            "banner_for",
            "type as banner_type",
            "type_id",
            "type_name",
            "type_name_bn",
            "file_url",
            "poster_url",
            "poster_tv_url",
            "title",
            "description",
            "description_bn",
            "click_url",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("banner_for").eq(&banner_for))
        .filter(col("starts_at").is_null() | col("starts_at").le(&now_str))
        .filter(col("ends_at").is_null() | col("ends_at").gt(&now_str))
        .order_by(col("updated_at").desc())
        .order_by(col("created_at").desc())
        .order_by(col("id").desc())
        .limit(50)
        .get()
        .await?;

    let slider: Vec<BannerItem> = records.into_iter().map(BannerItem::from).collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "data": {
            "slider": slider,
        },
        "message": "Banner data retrieved successfully",
    })))
}

fn normalize_banner_for(raw: Option<&str>) -> String {
    match raw.map(str::trim).filter(|value| !value.is_empty()) {
        Some("tvshow") => "tv_show".into(),
        Some(other) => other.to_owned(),
        None => "home".into(),
    }
}

impl From<BannerRecord> for BannerItem {
    fn from(record: BannerRecord) -> Self {
        Self {
            id: record.id,
            banner_for: record.banner_for,
            banner_type: record.banner_type,
            type_id: record.type_id,
            type_name: record.type_name,
            type_name_bn: record.type_name_bn,
            title: record.title,
            description: record.description,
            description_bn: record.description_bn,
            click_url: record.click_url,
            file_url: public_asset_url(record.file_url, "banner", "image"),
            poster_url: public_asset_url(record.poster_url, "banner", "image"),
            poster_tv_url: public_asset_url(record.poster_tv_url, "banner", "image"),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::normalize_banner_for;

    #[test]
    fn banner_for_normalizes_tvshow_and_defaults_to_home() {
        assert_eq!(normalize_banner_for(None), "home");
        assert_eq!(normalize_banner_for(Some("  ")), "home");
        assert_eq!(normalize_banner_for(Some("tvshow")), "tv_show");
        assert_eq!(normalize_banner_for(Some("movie")), "movie");
    }
}
