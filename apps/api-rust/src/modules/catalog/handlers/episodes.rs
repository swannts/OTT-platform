use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

#[laravel::query]
pub struct EpisodeFilters {
    #[serde(alias = "tv_show_id")]
    pub tvshow_id: Option<String>,
    pub season_id: Option<String>,
    pub search: Option<String>,
    pub is_restricted: Option<i64>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow, Serialize)]
struct EpisodeItem {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    entertainment_id: String,
    season_id: Option<String>,
    episode_number: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    short_description: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    is_restricted: Option<i64>,
    blurhash: Option<String>,
}

pub async fn index(Query(filters): Query<EpisodeFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let mut query = db::table("episodes")
        .join(
            "entertainments",
            col("entertainments.id").eq(col("episodes.entertainment_id")),
        )
        .left_join("seasons", col("seasons.id").eq(col("episodes.season_id")))
        .select([
            "episodes.id",
            "episodes.name",
            "episodes.name_bn",
            "episodes.slug",
            "episodes.entertainment_id",
            "episodes.season_id",
            "episodes.episode_number",
            "episodes.poster_url",
            "episodes.poster_tv_url",
            "episodes.short_description",
            "episodes.description",
            "episodes.description_bn",
            "episodes.duration",
            "episodes.release_date",
            "episodes.is_restricted",
            "episodes.blurhash",
        ])
        .filter(col("episodes.status").eq(1))
        .filter(col("episodes.deleted_at").is_null())
        .filter(col("entertainments.status").eq(1))
        .filter(col("entertainments.deleted_at").is_null())
        .filter(col("entertainments.type").eq("tvshow"))
        .filter(col("seasons.deleted_at").is_null());

    if let Some(tvshow_id) = filters.tvshow_id.as_deref().filter(|id| !id.trim().is_empty()) {
        query = query.filter(col("episodes.entertainment_id").eq(tvshow_id));
    }
    if let Some(season_id) = filters.season_id.as_deref().filter(|id| !id.trim().is_empty()) {
        query = query.filter(col("episodes.season_id").eq(season_id));
    }
    if let Some(search) = filters.search.as_deref().map(str::trim).filter(|term| !term.is_empty()) {
        query = query.filter(col("episodes.name").like(format!("%{search}%")));
    }
    if let Some(is_restricted) = filters.is_restricted {
        query = query.filter(col("episodes.is_restricted").eq(is_restricted));
    }

    let page = query
        .order_by(col("episodes.episode_number").asc())
        .order_by(col("episodes.id").asc())
        .paginate::<EpisodeItem>(per_page)
        .await?;

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Episode list",
        "data": page,
    })))
}
