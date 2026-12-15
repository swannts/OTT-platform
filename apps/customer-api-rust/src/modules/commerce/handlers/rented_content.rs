use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::assets::public_asset_url;
use crate::modules::authentication::resolve_customer_viewer;

#[derive(db::FromRow)]
struct Rental {
    movie_id: String,
    r#type: String,
}

#[derive(db::FromRow)]
struct Entertainment {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    r#type: String,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    trailer_url: Option<String>,
    trailer_url_type: Option<String>,
    is_restricted: Option<i64>,
    imdb_rating: Option<String>,
    blurhash: Option<String>,
}

#[derive(db::FromRow)]
struct Video {
    id: i64,
    name: Option<String>,
    name_bn: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    trailer_url: Option<String>,
    trailer_url_type: Option<String>,
    is_restricted: Option<i64>,
}

#[derive(db::FromRow)]
struct Episode {
    id: i64,
    name: Option<String>,
    name_bn: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    trailer_url: Option<String>,
    trailer_url_type: Option<String>,
    is_restricted: Option<i64>,
    season_id: Option<i64>,
    duration: Option<String>,
}

#[derive(db::FromRow)]
struct Season {
    id: i64,
    name: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    entertainment_id: Option<i64>,
}

#[derive(db::FromRow)]
struct DevicePlan {
    plan_type: Option<String>,
}

#[derive(db::FromRow)]
struct ChildProfile {
    is_child_profile: Option<i64>,
}

#[laravel::query]
pub struct RentedContentFilters {
    pub is_restricted: Option<i64>,
}

pub async fn index(Query(filters): Query<RentedContentFilters>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok((
            StatusCode::UNAUTHORIZED,
            Json(json!({ "status": false, "message": "Unauthenticated." })),
        )
            .into_response());
    };

    let purchases: Vec<Rental> = db::table("pay_per_views")
        .select(["CAST(movie_id AS CHAR) as movie_id", "type"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(db::raw!("(view_expiry_date IS NULL OR view_expiry_date > CURRENT_TIMESTAMP)"))
        .filter(db::raw!("(first_play_date IS NULL OR access_duration IS NULL OR DATE_ADD(first_play_date, INTERVAL access_duration DAY) > CURRENT_TIMESTAMP)"))
        .get()
        .await?;
    let ids_for = |kind: &str| -> Vec<String> {
        purchases
            .iter()
            .filter(|purchase| purchase.r#type == kind)
            .map(|purchase| purchase.movie_id.clone())
            .collect()
    };
    let movie_ids = ids_for("movie");
    let show_ids = ids_for("tvshow");
    let video_ids = ids_for("video");
    let episode_ids = ids_for("episode");
    let season_ids = ids_for("season");
    let child_profile = match viewer.active_profile_id {
        Some(profile_id) => {
            let profile: Option<ChildProfile> = db::table("user_multi_profiles")
                .select(["is_child_profile"])
                .filter(col("id").eq(profile_id))
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .first()
                .await?;
            profile.and_then(|value| value.is_child_profile).unwrap_or(0) == 1
        }
        None => false,
    };

    let is_tv = crate::modules::engagement::handlers::viewer_lists::is_tv_device(
        request.header("user-agent").unwrap_or_default(),
    );
    let plan: Option<DevicePlan> = db::table("subscriptions")
        .select(["plan_type"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("status").eq("active"))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .first()
        .await?;
    let supported = crate::modules::engagement::handlers::viewer_lists::device_supported(
        plan.as_ref().and_then(|value| value.plan_type.as_deref()),
        request.header("user-agent").unwrap_or_default(),
    );

    let movies = owned_entertainment(
        &movie_ids,
        "movie",
        is_tv,
        supported,
        child_profile,
        filters.is_restricted,
    )
    .await?;
    let tvshows = owned_entertainment(
        &show_ids,
        "tvshow",
        is_tv,
        supported,
        child_profile,
        filters.is_restricted,
    )
    .await?;
    let videos = owned_videos(&video_ids, is_tv, supported, child_profile, filters.is_restricted).await?;
    let episodes = owned_episodes(&episode_ids, is_tv, supported, filters.is_restricted).await?;
    let seasons = owned_seasons(&season_ids, is_tv, supported).await?;

    Ok(Json(json!({ "status": true, "data": { "movies": movies, "tvshows": tvshows, "videos": videos, "seasons": seasons, "episodes": episodes } })).into_response())
}

async fn owned_entertainment(
    ids: &[String],
    kind: &str,
    is_tv: bool,
    supported: i32,
    child_profile: bool,
    is_restricted: Option<i64>,
) -> laravel::Result<Vec<Value>> {
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let mut query = db::table("entertainments")
        .select([
            "CAST(id AS CHAR) as id",
            "name",
            "name_bn",
            "type",
            "release_date",
            "poster_url",
            "poster_tv_url",
            "trailer_url",
            "trailer_url_type",
            "is_restricted",
            "IMDb_rating as imdb_rating",
            "blurhash",
        ])
        .filter(col("id").is_in(ids.to_vec()))
        .filter(col("type").eq(kind))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if child_profile {
        query = query.filter(col("is_restricted").eq(0));
    }
    if let Some(is_restricted) = is_restricted {
        query = query.filter(col("is_restricted").eq(is_restricted));
    }
    let records: Vec<Entertainment> = query.get().await?;
    Ok(records.into_iter().map(|item| {
        let poster = if is_tv { item.poster_tv_url.clone().or(item.poster_url.clone()) } else { item.poster_url.clone() };
        let trailer = trailer_url(item.trailer_url.clone(), item.trailer_url_type.as_deref(), kind);
        json!({ "id": item.id, "poster_image": public_asset_url(poster, kind, "image"), "poster_tv_image": public_asset_url(item.poster_tv_url, kind, "image"), "blurhash": item.blurhash, "details": { "name": item.name, "title": item.name, "name_bn": item.name_bn, "name_en": item.name, "type": item.r#type, "release_date": item.release_date, "access": "pay-per-view", "imdb_rating": item.imdb_rating, "is_restricted": item.is_restricted.unwrap_or(0), "is_device_supported": supported, "has_content_access": 1, "required_plan_level": 0 }, "trailer_data": { "trailer_url_type": item.trailer_url_type, "trailer_url": trailer } })
    }).collect())
}

async fn owned_videos(
    ids: &[String],
    is_tv: bool,
    supported: i32,
    child_profile: bool,
    is_restricted: Option<i64>,
) -> laravel::Result<Vec<Value>> {
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let ids = ids.iter().filter_map(|id| id.parse::<i64>().ok()).collect::<Vec<_>>();
    let mut query = db::table("videos")
        .select([
            "id",
            "name",
            "name_bn",
            "release_date",
            "poster_url",
            "poster_tv_url",
            "trailer_url",
            "trailer_url_type",
            "is_restricted",
        ])
        .filter(col("id").is_in(ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if child_profile {
        query = query.filter(col("is_restricted").eq(0));
    }
    if let Some(is_restricted) = is_restricted {
        query = query.filter(col("is_restricted").eq(is_restricted));
    }
    let records: Vec<Video> = query.get().await?;
    Ok(records
        .into_iter()
        .map(|item| {
            item_json(
                item.id,
                item.name,
                item.name_bn,
                item.release_date,
                item.poster_url,
                item.poster_tv_url,
                item.trailer_url,
                item.trailer_url_type,
                item.is_restricted,
                "video",
                is_tv,
                supported,
                None,
            )
        })
        .collect())
}

async fn owned_episodes(
    ids: &[String],
    is_tv: bool,
    supported: i32,
    is_restricted: Option<i64>,
) -> laravel::Result<Vec<Value>> {
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let ids = ids.iter().filter_map(|id| id.parse::<i64>().ok()).collect::<Vec<_>>();
    let mut query = db::table("episodes")
        .select([
            "id",
            "name",
            "name_bn",
            "release_date",
            "poster_url",
            "poster_tv_url",
            "trailer_url",
            "trailer_url_type",
            "is_restricted",
            "season_id",
            "duration",
        ])
        .filter(col("id").is_in(ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if let Some(is_restricted) = is_restricted {
        query = query.filter(col("is_restricted").eq(is_restricted));
    }
    let records: Vec<Episode> = query.get().await?;
    Ok(records
        .into_iter()
        .map(|item| {
            item_json(
                item.id,
                item.name,
                item.name_bn,
                item.release_date,
                item.poster_url,
                item.poster_tv_url,
                item.trailer_url,
                item.trailer_url_type,
                item.is_restricted,
                "episode",
                is_tv,
                supported,
                Some(json!({ "tv_show_data": { "id": item.season_id, "season_id": item.season_id }, "duration": item.duration })),
            )
        })
        .collect())
}

async fn owned_seasons(ids: &[String], is_tv: bool, supported: i32) -> laravel::Result<Vec<Value>> {
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let ids = ids.iter().filter_map(|id| id.parse::<i64>().ok()).collect::<Vec<_>>();
    let records: Vec<Season> = db::table("seasons")
        .select(["id", "name", "poster_url", "poster_tv_url", "entertainment_id"])
        .filter(col("id").is_in(ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    Ok(records.into_iter().map(|item| {
        let poster = if is_tv { item.poster_tv_url.clone().or(item.poster_url.clone()) } else { item.poster_url.clone() };
        json!({ "id": item.id, "poster_image": public_asset_url(poster, "season", "image"), "poster_tv_image": public_asset_url(item.poster_tv_url, "season", "image"), "details": { "name": item.name, "title": item.name, "type": "season", "access": "pay-per-view", "is_device_supported": supported, "has_content_access": 1, "required_plan_level": 0, "tv_show_data": { "id": item.entertainment_id } }, "trailer_data": [], "download_data": [], "rental_data": [] })
    }).collect())
}

#[allow(clippy::too_many_arguments)]
fn item_json(
    id: i64,
    name: Option<String>,
    name_bn: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    trailer: Option<String>,
    trailer_type: Option<String>,
    restricted: Option<i64>,
    kind: &str,
    is_tv: bool,
    supported: i32,
    extra: Option<Value>,
) -> Value {
    let poster = if is_tv {
        poster_tv_url.clone().or(poster_url.clone())
    } else {
        poster_url.clone()
    };
    let mut details = json!({ "name": name, "title": name, "name_bn": name_bn, "name_en": name, "type": kind, "release_date": release_date, "access": "pay-per-view", "is_restricted": restricted.unwrap_or(0), "is_device_supported": supported, "has_content_access": 1, "required_plan_level": 0 });
    if let Some(extra) = extra
        && kind == "episode"
    {
        details["tv_show_data"] = extra["tv_show_data"].clone();
        details["duration"] = extra["duration"].clone();
    }
    let trailer = trailer_url(trailer, trailer_type.as_deref(), kind);
    let duration = details.get("duration").cloned().unwrap_or(Value::Null);
    json!({ "id": id, "poster_image": public_asset_url(poster, kind, "image"), "poster_tv_image": public_asset_url(poster_tv_url, kind, "image"), "duration": duration, "details": details, "trailer_data": { "trailer_url_type": trailer_type, "trailer_url": trailer }, "download_data": [], "rental_data": [] })
}

fn trailer_url(url: Option<String>, url_type: Option<&str>, kind: &str) -> Option<String> {
    if url_type == Some("Local") {
        public_asset_url(url, kind, "video")
    } else {
        url
    }
}
