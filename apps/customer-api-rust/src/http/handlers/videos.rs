use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct VideoFilters {
    pub search: Option<String>,
    pub is_restricted: Option<i64>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow)]
struct VideoRecord {
    id: i64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    short_desc: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    access: Option<String>,
    imdb_rating: Option<i64>,
    plan_id: Option<i64>,
    plan_level: Option<i64>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    is_restricted: Option<i64>,
}

#[derive(db::FromRow)]
struct VideoGenreRecord {
    video_id: i64,
    id: i64,
    name: Option<String>,
    name_bn: Option<String>,
}

#[derive(Clone, Serialize)]
struct VideoGenre {
    id: i64,
    name: Option<String>,
    name_bn: Option<String>,
}

#[derive(Serialize)]
struct VideoItem {
    id: i64,
    name: Option<String>,
    title: Option<String>,
    name_bn: Option<String>,
    name_en: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    description_en: Option<String>,
    short_desc: Option<String>,
    #[serde(rename = "type")]
    kind: &'static str,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    access: Option<String>,
    imdb_rating: Option<String>,
    plan_id: Option<i64>,
    plan_level: i64,
    duration: Option<String>,
    release_date: Option<String>,
    poster_image: Option<String>,
    poster_tv_image: Option<String>,
    is_restricted: bool,
    is_watch_list: bool,
    is_purchased: bool,
    show_premium_badge: bool,
    is_pay_per_view: bool,
    is_paid: bool,
    genres: Vec<VideoGenre>,
}

pub async fn index(Query(filters): Query<VideoFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let today = laravel::now().format("%Y-%m-%d").to_string();
    let search = filters.search.as_deref().map(str::trim).filter(|term| !term.is_empty());

    let mut query = db::table("videos")
        .left_join("plan", col("plan.id").eq(col("videos.plan_id")))
        .select([
            "videos.id",
            "videos.name",
            "videos.name_bn",
            "videos.slug",
            "videos.description",
            "videos.description_bn",
            "videos.short_desc",
            "videos.trailer_url_type",
            "videos.trailer_url",
            "videos.access",
            "videos.IMDb_rating as imdb_rating",
            "videos.plan_id",
            "plan.level as plan_level",
            "videos.duration",
            "videos.release_date",
            "videos.poster_url",
            "videos.poster_tv_url",
            "videos.is_restricted",
        ])
        .filter(col("videos.status").eq(1))
        .filter(col("videos.deleted_at").is_null())
        .filter(col("videos.release_date").le(&today) | col("videos.release_date").is_null());

    if let Some(is_restricted) = filters.is_restricted {
        query = query.filter(col("videos.is_restricted").eq(is_restricted));
    }

    if let Some(search) = search {
        let pattern = format!("%{search}%");
        query = query.filter(col("videos.name").like(&pattern) | col("videos.name_bn").like(&pattern));
    }

    let mut records: Vec<VideoRecord> = query
        .order_by(col("videos.id").desc())
        .limit(per_page + 1)
        .get()
        .await?;

    let has_more = records.len() as u64 > per_page;
    if has_more {
        records.truncate(per_page as usize);
    }

    let video_ids: Vec<i64> = records.iter().map(|record| record.id).collect();
    let mut genres_by_video: HashMap<i64, Vec<VideoGenre>> = HashMap::new();
    if !video_ids.is_empty() {
        let genre_rows: Vec<VideoGenreRecord> = db::table("video_genre_mapping")
            .join("genres", col("genres.id").eq(col("video_genre_mapping.genre_id")))
            .select([
                "video_genre_mapping.video_id",
                "genres.id",
                "genres.name",
                "genres.name_bn",
            ])
            .filter(col("video_genre_mapping.video_id").is_in(video_ids))
            .filter(col("genres.deleted_at").is_null())
            .order_by(col("genres.name").asc())
            .get()
            .await?;

        for row in genre_rows {
            genres_by_video.entry(row.video_id).or_default().push(VideoGenre {
                id: row.id,
                name: row.name,
                name_bn: row.name_bn,
            });
        }
    }

    let items: Vec<VideoItem> = records
        .into_iter()
        .map(|record| {
            let genres = genres_by_video.remove(&record.id).unwrap_or_default();
            map_video_item(record, genres)
        })
        .collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Video list retrieved successfully",
        "data": items,
        "has_more": has_more,
        "hasMore": has_more,
        "per_page": per_page,
    })))
}

fn map_video_item(record: VideoRecord, genres: Vec<VideoGenre>) -> VideoItem {
    let access_lower = record.access.as_deref().unwrap_or("free").to_ascii_lowercase();
    let is_paid = matches!(access_lower.as_str(), "paid" | "premium" | "subscription");
    let is_pay_per_view = matches!(access_lower.as_str(), "pay-per-view" | "unlock");

    VideoItem {
        id: record.id,
        title: record.name.clone(),
        name_en: record.name.clone(),
        name: record.name,
        name_bn: record.name_bn,
        slug: record.slug,
        description_en: record.description.clone(),
        description: record.description,
        description_bn: record.description_bn,
        short_desc: record.short_desc,
        kind: "video",
        trailer_url_type: record.trailer_url_type,
        trailer_url: record.trailer_url,
        access: record.access,
        imdb_rating: record.imdb_rating.map(|rating| rating.to_string()),
        plan_id: record.plan_id,
        plan_level: record.plan_level.unwrap_or(0),
        duration: record.duration,
        release_date: record.release_date.map(|date| date.to_string()),
        poster_image: public_asset_url(record.poster_url, "video", "image"),
        poster_tv_image: public_asset_url(record.poster_tv_url, "video", "image"),
        is_restricted: record.is_restricted.unwrap_or(0) != 0,
        is_watch_list: false,
        is_purchased: false,
        show_premium_badge: is_paid || is_pay_per_view,
        is_pay_per_view,
        is_paid,
        genres,
    }
}

#[cfg(test)]
mod tests {
    use super::{VideoRecord, map_video_item};

    #[test]
    fn video_item_sets_public_access_flags_and_hides_user_state() {
        let item = map_video_item(
            VideoRecord {
                id: 201,
                name: Some("Moral Reflections #1".into()),
                name_bn: Some("নৈতিক ভাবনা #1".into()),
                slug: Some("moral-reflections-1".into()),
                description: Some("Short lecture".into()),
                description_bn: None,
                short_desc: None,
                trailer_url_type: None,
                trailer_url: None,
                access: Some("paid".into()),
                imdb_rating: Some(8),
                plan_id: Some(2),
                plan_level: Some(1),
                duration: Some("00:15".into()),
                release_date: Some("2026-11-10".parse().unwrap()),
                poster_url: Some("https://cdn.example.test/poster.jpg".into()),
                poster_tv_url: Some("local/tv.jpg".into()),
                is_restricted: Some(0),
            },
            Vec::new(),
        );

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["type"], "video");
        assert_eq!(json["is_paid"], true);
        assert_eq!(json["show_premium_badge"], true);
        assert_eq!(json["is_purchased"], false);
        assert_eq!(json["is_watch_list"], false);
        assert_eq!(json["id"], 201);
        assert_eq!(json["imdb_rating"], "8");
        assert_eq!(json["poster_image"], "https://cdn.example.test/poster.jpg");
        assert!(json["poster_tv_image"].is_null());
    }
}
