use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[derive(db::FromRow)]
struct CatalogRecord {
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
    plan_id: Option<i64>,
    plan_level: Option<i64>,
    language: Option<String>,
    imdb_rating_legacy: Option<String>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    poster_url: Option<String>,
    thumbnail_url: Option<String>,
    poster_tv_url: Option<String>,
    is_restricted: Option<i64>,
    blurhash: Option<String>,
}

#[derive(Serialize)]
struct CatalogItem {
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
    plan_id: Option<i64>,
    plan_level: Option<i64>,
    language: Option<String>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_image: Option<String>,
    poster_tv_image: Option<String>,
    thumbnail_image: Option<String>,
    is_restricted: bool,
    is_watch_list: bool,
    genres: Vec<Genre>,
    show_premium_badge: bool,
    is_purchased: bool,
    is_pay_per_view: bool,
    is_paid: bool,
    blurhash: Option<String>,
}

#[derive(db::FromRow)]
struct GenreRecord {
    entertainment_id: String,
    id: String,
    name: Option<String>,
}

#[derive(Clone, Serialize)]
struct Genre {
    id: String,
    name: Option<String>,
}

#[derive(Serialize)]
struct ContentListItem {
    id: String,
    poster_image: Option<String>,
    poster_tv_image: Option<String>,
    details: ContentListDetails,
}

#[derive(Serialize)]
struct ContentListDetails {
    name: Option<String>,
    #[serde(rename = "type")]
    content_type: Option<String>,
    is_device_supported: i64,
    access: Option<String>,
    imdb_rating: Option<String>,
    has_content_access: i64,
    required_plan_level: i64,
    season_data: Option<serde_json::Value>,
    tv_show_data: Option<serde_json::Value>,
    is_restricted: i64,
}

#[derive(db::FromRow)]
struct LegacyContentRecord {
    id: String,
    name: Option<String>,
    content_type: Option<String>,
    access: Option<String>,
    plan_id: Option<i64>,
    imdb_rating: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    is_restricted: Option<i64>,
}

#[derive(db::FromRow)]
struct CustomSectionRecord {
    setting_type: Option<String>,
    value: Option<String>,
}

#[laravel::query]
pub struct CatalogFilters {
    pub search: Option<String>,
    pub genre_id: Option<String>,
    pub is_restricted: Option<i64>,
    pub cursor: Option<String>,
    #[default = 10]
    pub per_page: u32,
}

#[laravel::query]
pub struct ContentListFilters {
    #[serde(rename = "type", alias = "content_type")]
    pub r#type: Option<String>,
    pub search: Option<String>,
    pub genre_id: Option<String>,
    pub language: Option<String>,
    pub actor_id: Option<String>,
    pub director_id: Option<String>,
    pub is_restricted: Option<i64>,
    pub is_released: Option<i64>,
    #[default = 1]
    pub page: u32,
    #[default = 10]
    pub per_page: u32,
}

pub async fn movies(Query(filters): Query<CatalogFilters>) -> laravel::Result<Json<serde_json::Value>> {
    list("movie", filters).await
}

pub async fn tv_shows(Query(filters): Query<CatalogFilters>) -> laravel::Result<Json<serde_json::Value>> {
    list("tvshow", filters).await
}

pub async fn content_list(Query(filters): Query<ContentListFilters>) -> laravel::Result<Response> {
    use laravel::http::StatusCode;

    let requested_type = filters
        .r#type
        .as_deref()
        .map(str::trim)
        .map(str::to_owned)
        .filter(|value| !value.is_empty());
    let Some(requested_type) = requested_type else {
        return Ok(error_response(StatusCode::BAD_REQUEST, "Type parameter is required."));
    };
    let (content_type, latest_only, custom_ids, ranking) = match requested_type.as_str() {
        "movie" | "latest_movie" | "latest-movies" => (
            "movie",
            matches!(requested_type.as_str(), "latest_movie" | "latest-movies"),
            None,
            None,
        ),
        "tvshow" => ("tvshow", false, None, None),
        "popular-movies" | "popular_movie" => ("movie", false, None, Some("popular-movies")),
        "popular-tv-shows" | "popular_tvshow" => ("tvshow", false, None, Some("popular-tv-shows")),
        "based-on-likes" | "based_on_likes" => ("movie", false, None, Some("based-on-likes")),
        "top-rated-movies" | "based_on_imdb" => ("movie", false, None, Some("top-rated-movies")),
        "trending-movies" | "trending_in_country" => {
            return Ok(
                Json(serde_json::json!({ "status": true, "data": [], "message": "movie_list" })).into_response(),
            );
        }
        "video" | "episode" | "channel" | "livetv" | "live_tv" | "popular_video" | "most-watched-videos" => {
            let kind = match requested_type.as_str() {
                "livetv" | "live_tv" => "channel",
                "popular_video" | "most-watched-videos" => "video",
                other => other,
            };
            let ranking = matches!(requested_type.as_str(), "popular_video" | "most-watched-videos")
                .then_some("most-watched-videos");
            return list_non_entertainment(kind, filters, None, ranking).await;
        }
        _ => {
            let section: Option<CustomSectionRecord> = db::table("mobile_settings")
                .select(["type as setting_type", "value"])
                .filter(col("slug").eq(requested_type.as_str()))
                .filter(col("deleted_at").is_null())
                .first()
                .await?;
            let Some(section) = section.filter(|item| {
                matches!(
                    item.setting_type.as_deref(),
                    Some("movie" | "tvshow" | "video" | "channel")
                )
            }) else {
                return Ok(error_response(
                    StatusCode::BAD_REQUEST,
                    "Unsupported content type. Supported public feeds are movie, latest-movie, TV show, video, episode, channel, and configured custom sections.",
                ));
            };
            let kind = section.setting_type.unwrap_or_default();
            let ids = section
                .value
                .and_then(|raw| serde_json::from_str::<serde_json::Value>(&raw).ok())
                .map(value_ids)
                .unwrap_or_default();
            if kind == "video" || kind == "channel" {
                return list_non_entertainment(&kind, filters, Some(ids), None).await;
            }
            (if kind == "movie" { "movie" } else { "tvshow" }, false, Some(ids), None)
        }
    };

    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let mut query = db::table("entertainments")
        .left_join("plan", col("plan.id").eq(col("entertainments.plan_id")))
        .select([
            "entertainments.id",
            "entertainments.name",
            "entertainments.name_bn",
            "entertainments.slug",
            "entertainments.description",
            "entertainments.description_bn",
            "entertainments.type as content_type",
            "entertainments.trailer_url_type",
            "entertainments.trailer_url",
            "entertainments.movie_access",
            "entertainments.plan_id",
            "plan.level as plan_level",
            "entertainments.language",
            "entertainments.IMDb_rating as imdb_rating_legacy",
            "entertainments.imdb_rating",
            "entertainments.duration",
            "entertainments.release_date",
            "entertainments.poster_url",
            "entertainments.thumbnail_url",
            "entertainments.poster_tv_url",
            "entertainments.is_restricted",
            "entertainments.blurhash",
        ])
        .filter(col("entertainments.type").eq(content_type))
        .filter(col("entertainments.status").eq(1))
        .filter(col("entertainments.deleted_at").is_null());

    if content_type == "tvshow" {
        query = query.filter(db::exists(
            db::table("seasons")
                .filter(col("seasons.entertainment_id").eq(col("entertainments.id")))
                .filter(col("seasons.status").eq(1))
                .filter(col("seasons.deleted_at").is_null())
                .filter(db::exists(
                    db::table("episodes")
                        .filter(col("episodes.season_id").eq(col("seasons.id")))
                        .filter(col("episodes.status").eq(1))
                        .filter(col("episodes.deleted_at").is_null()),
                )),
        ));
    }

    if let Some(ranking) = ranking {
        if ranking == "top-rated-movies" {
            query = query
                .filter(db::raw!("CAST(entertainments.IMDb_rating AS DECIMAL(3,1)) >= 8.0"))
                .order_by(db::raw!("CAST(entertainments.IMDb_rating AS DECIMAL(3,1))").desc())
                .order_by(col("entertainments.id").desc());
        } else {
            let (table, filter_likes) = if ranking == "based-on-likes" {
                ("likes", true)
            } else {
                ("entertainment_views", false)
            };
            let mut counts = db::table(table)
                .select(("entertainment_id", col("id").count().alias("ranking_count")))
                .filter(col("deleted_at").is_null());
            if filter_likes {
                counts = counts.filter(col("is_like").eq(1)).filter(col("type").eq("movie"));
            }
            let counts = counts.group_by(["entertainment_id"]);
            query = query
                .join(
                    db::sub(counts, "content_rank"),
                    col("content_rank.entertainment_id").eq(col("entertainments.id")),
                )
                .order_by(col("content_rank.ranking_count").desc())
                .order_by(col("entertainments.id").desc());
        }
    }

    if let Some(ids) = custom_ids.as_ref() {
        if ids.is_empty() {
            return Ok(Json(serde_json::json!({
                "status": true,
                "data": [],
                "message": if content_type == "movie" { "movie_list" } else { "tvshow_list" },
            }))
            .into_response());
        }
        query = query.filter(col("entertainments.id").is_in(ids));
    }

    if let Some(restricted) = filters.is_restricted {
        query = query.filter(col("entertainments.is_restricted").eq(restricted));
    }
    if filters.is_released == Some(1) {
        query = query.filter(col("entertainments.release_date").le(laravel::now()));
    }
    if let Some(search) = filters
        .search
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
    {
        let pattern = format!("%{search}%");
        query = query
            .filter(col("entertainments.name").like(pattern.clone()) | col("entertainments.name_bn").like(pattern));
    }
    if let Some(language) = filters
        .language
        .as_deref()
        .map(str::trim)
        .filter(|v| !v.is_empty() && *v != "null")
    {
        query = query.filter(col("entertainments.language").eq(language));
    }
    if let Some(genre_id) = filters
        .genre_id
        .as_deref()
        .map(str::trim)
        .filter(|v| !v.is_empty() && *v != "null")
    {
        query = query.filter(db::exists(
            db::table("entertainment_gener_mapping as egm")
                .filter(col("egm.entertainment_id").eq(col("entertainments.id")))
                .filter(col("egm.genre_id").eq(genre_id))
                .filter(col("egm.deleted_at").is_null()),
        ));
    }
    if let Some(actor_id) = filters
        .actor_id
        .as_deref()
        .map(str::trim)
        .filter(|v| !v.is_empty() && *v != "null")
    {
        query = query.filter(db::exists(
            db::table("entertainment_talent_mapping as etm")
                .join("cast_crew as cc", col("cc.id").eq(col("etm.talent_id")))
                .filter(col("etm.entertainment_id").eq(col("entertainments.id")))
                .filter(col("etm.talent_id").eq(actor_id))
                .filter(col("cc.type").eq("actor")),
        ));
    }
    if let Some(director_id) = filters
        .director_id
        .as_deref()
        .map(str::trim)
        .filter(|v| !v.is_empty() && *v != "null")
    {
        query = query.filter(db::exists(
            db::table("entertainment_talent_mapping as etm")
                .join("cast_crew as cc", col("cc.id").eq(col("etm.talent_id")))
                .filter(col("etm.entertainment_id").eq(col("entertainments.id")))
                .filter(col("etm.talent_id").eq(director_id))
                .filter(col("cc.type").eq("director")),
        ));
    }
    if latest_only {
        let today = laravel::now().format("%Y-%m-%d").to_string();
        let year_ago = year_before(&today);
        query = query.filter(col("entertainments.release_date").ge(year_ago));
    }
    if ranking.is_none() {
        query = query.order_by(col("entertainments.id").desc());
    }
    let mut records = if custom_ids.is_some() {
        query.limit(100).get::<CatalogRecord>().await?
    } else {
        query.paginate::<CatalogRecord>(per_page).await?.into_items()
    };
    if let Some(ids) = custom_ids.as_ref() {
        let positions: HashMap<&str, usize> = ids.iter().enumerate().map(|(index, id)| (id.as_str(), index)).collect();
        records.sort_by_key(|record| positions.get(record.id.as_str()).copied().unwrap_or(usize::MAX));
        let offset = usize::try_from(filters.page.saturating_sub(1))
            .unwrap_or(usize::MAX)
            .saturating_mul(per_page as usize);
        records = records.into_iter().skip(offset).take(per_page as usize).collect();
    }
    let items: Vec<ContentListItem> = records
        .into_iter()
        .map(|record| {
            let asset_type = record.content_type.as_deref().unwrap_or(content_type);
            let id = record.id;
            let required_plan_level = record.plan_id.unwrap_or_default();
            ContentListItem {
                poster_image: public_asset_url(record.poster_url, asset_type, "image"),
                poster_tv_image: public_asset_url(record.poster_tv_url, asset_type, "image"),
                details: ContentListDetails {
                    name: record.name,
                    content_type: record.content_type,
                    is_device_supported: 0,
                    access: record.movie_access,
                    imdb_rating: record.imdb_rating_legacy.or(record.imdb_rating),
                    has_content_access: 0,
                    required_plan_level,
                    season_data: None,
                    tv_show_data: None,
                    is_restricted: record.is_restricted.unwrap_or_default(),
                },
                id,
            }
        })
        .collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "data": items,
        "message": if content_type == "movie" { "movie_list" } else { "tvshow_list" },
    }))
    .into_response())
}

async fn list_non_entertainment(
    kind: &str,
    filters: ContentListFilters,
    custom_ids: Option<Vec<String>>,
    ranking: Option<&str>,
) -> laravel::Result<Response> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let today = laravel::now().format("%Y-%m-%d").to_string();
    let mut query = match kind {
        "video" => db::table("videos")
            .select([
                "id",
                "name",
                "'video' as content_type",
                "access",
                "plan_id",
                "IMDb_rating as imdb_rating",
                "poster_url",
                "poster_tv_url",
                "is_restricted",
            ])
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null()),
        "episode" => db::table("episodes")
            .select([
                "episodes.id",
                "episodes.name",
                "'episode' as content_type",
                "episodes.access",
                "episodes.plan_id",
                "episodes.IMDb_rating as imdb_rating",
                "episodes.poster_url",
                "episodes.poster_tv_url",
                "episodes.is_restricted",
            ])
            .join(
                "entertainments",
                col("entertainments.id").eq(col("episodes.entertainment_id")),
            )
            .filter(col("episodes.status").eq(1))
            .filter(col("episodes.deleted_at").is_null())
            .filter(col("entertainments.status").eq(1))
            .filter(col("entertainments.deleted_at").is_null()),
        "channel" => db::table("live_tv_channel")
            .select([
                "id",
                "name",
                "'livetv' as content_type",
                "access",
                "plan_id",
                "NULL as imdb_rating",
                "poster_url",
                "poster_tv_url",
                "0 as is_restricted",
            ])
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null()),
        _ => unreachable!("kind is normalized before querying"),
    };

    if ranking == Some("most-watched-videos") {
        let watch_counts = db::table("user_watch_histories")
            .select(("entertainment_id", col("id").count().alias("watch_count")))
            .filter(col("entertainment_type").eq("video"))
            .filter(col("deleted_at").is_null())
            .group_by(["entertainment_id"]);
        query = query
            .join(
                db::sub(watch_counts, "video_watch_counts"),
                col("video_watch_counts.entertainment_id").eq(col("videos.id")),
            )
            .order_by(col("video_watch_counts.watch_count").desc())
            .order_by(col("videos.id").desc());
    }

    if let Some(restricted) = filters.is_restricted.filter(|_| kind != "channel") {
        let column = if kind == "episode" {
            "episodes.is_restricted"
        } else {
            "videos.is_restricted"
        };
        query = query.filter(col(column).eq(restricted));
    }
    if let Some(ids) = custom_ids.as_ref() {
        if ids.is_empty() {
            return Ok(Json(serde_json::json!({
                "status": true,
                "data": [],
                "message": if kind == "video" { "video_list" } else { "livetv_list" },
            }))
            .into_response());
        }
        let id_column = match kind {
            "episode" => "episodes.id",
            "channel" => "live_tv_channel.id",
            _ => "videos.id",
        };
        query = query.filter(col(id_column).is_in(ids));
    }
    if filters.is_released == Some(1) && kind != "channel" {
        let column = if kind == "episode" {
            "episodes.release_date"
        } else {
            "videos.release_date"
        };
        query = query.filter(col(column).le(today));
    }
    if let Some(search) = filters.search.as_deref().map(str::trim).filter(|term| !term.is_empty()) {
        let column = match kind {
            "episode" => "episodes.name",
            "channel" => "live_tv_channel.name",
            _ => "videos.name",
        };
        query = query.filter(col(column).like(format!("%{search}%")));
    }
    if kind == "video" {
        if let Some(genre_id) = filters
            .genre_id
            .as_deref()
            .filter(|id| !id.trim().is_empty() && *id != "null")
        {
            query = query.filter(db::exists(
                db::table("video_genre_mapping as vgm")
                    .filter(col("vgm.video_id").eq(col("videos.id")))
                    .filter(col("vgm.genre_id").eq(genre_id)),
            ));
        }
    } else if kind == "episode" {
        if let Some(language) = filters
            .language
            .as_deref()
            .filter(|value| !value.trim().is_empty() && *value != "null")
        {
            query = query.filter(col("entertainments.language").eq(language));
        }
        if let Some(genre_id) = filters
            .genre_id
            .as_deref()
            .filter(|id| !id.trim().is_empty() && *id != "null")
        {
            query = query.filter(db::exists(
                db::table("entertainment_gener_mapping as egm")
                    .filter(col("egm.entertainment_id").eq(col("episodes.entertainment_id")))
                    .filter(col("egm.genre_id").eq(genre_id))
                    .filter(col("egm.deleted_at").is_null()),
            ));
        }
        for (talent_filter, talent_type) in [(&filters.actor_id, "actor"), (&filters.director_id, "director")] {
            if let Some(talent_id) = talent_filter
                .as_deref()
                .filter(|id| !id.trim().is_empty() && *id != "null")
            {
                query = query.filter(db::exists(
                    db::table("entertainment_talent_mapping as etm")
                        .join("cast_crew as cc", col("cc.id").eq(col("etm.talent_id")))
                        .filter(col("etm.entertainment_id").eq(col("episodes.entertainment_id")))
                        .filter(col("etm.talent_id").eq(talent_id))
                        .filter(col("cc.type").eq(talent_type))
                        .filter(col("etm.deleted_at").is_null())
                        .filter(col("cc.deleted_at").is_null()),
                ));
            }
        }
    } else if kind == "channel"
        && [
            filters.genre_id.as_deref(),
            filters.language.as_deref(),
            filters.actor_id.as_deref(),
            filters.director_id.as_deref(),
        ]
        .into_iter()
        .flatten()
        .any(|value| !value.trim().is_empty() && value != "null")
    {
        return Ok(error_response(
            StatusCode::BAD_REQUEST,
            "The requested filter is not supported for Live TV channels.",
        ));
    }

    let id_column = match kind {
        "episode" => "episodes.id",
        "channel" => "live_tv_channel.id",
        _ => "videos.id",
    };
    if ranking.is_none() {
        query = query.order_by(col(id_column).desc());
    }
    let mut records = if custom_ids.is_some() {
        query.limit(100).get::<LegacyContentRecord>().await?
    } else {
        query.paginate::<LegacyContentRecord>(per_page).await?.into_items()
    };
    if let Some(ids) = custom_ids.as_ref() {
        let positions: HashMap<&str, usize> = ids.iter().enumerate().map(|(index, id)| (id.as_str(), index)).collect();
        records.sort_by_key(|record| positions.get(record.id.as_str()).copied().unwrap_or(usize::MAX));
        let offset = usize::try_from(filters.page.saturating_sub(1))
            .unwrap_or(usize::MAX)
            .saturating_mul(per_page as usize);
        records = records.into_iter().skip(offset).take(per_page as usize).collect();
    }
    let items: Vec<ContentListItem> = records
        .into_iter()
        .map(|record| ContentListItem {
            id: record.id,
            poster_image: public_asset_url(
                record.poster_url,
                if kind == "channel" { "livetv" } else { kind },
                "image",
            ),
            poster_tv_image: public_asset_url(
                record.poster_tv_url,
                if kind == "channel" { "livetv" } else { kind },
                "image",
            ),
            details: ContentListDetails {
                name: record.name,
                content_type: record.content_type,
                is_device_supported: 0,
                access: record.access,
                imdb_rating: record.imdb_rating,
                has_content_access: 0,
                required_plan_level: record.plan_id.unwrap_or_default(),
                season_data: None,
                tv_show_data: None,
                is_restricted: record.is_restricted.unwrap_or_default(),
            },
        })
        .collect();
    Ok(Json(serde_json::json!({
        "status": true,
        "data": items,
        "message": match kind { "video" => "video_list", "episode" => "episode_list", _ => "livetv_list" },
    }))
    .into_response())
}

fn error_response(status: laravel::http::StatusCode, message: &str) -> Response {
    (status, Json(serde_json::json!({ "status": false, "message": message }))).into_response()
}

fn value_ids(value: serde_json::Value) -> Vec<String> {
    value
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|item| match item {
            serde_json::Value::String(value) => Some(value.clone()),
            serde_json::Value::Number(value) => Some(value.to_string()),
            _ => None,
        })
        .take(100)
        .collect()
}

fn year_before(date: &str) -> String {
    let Some((year, month_day)) = date.split_once('-') else {
        return date.to_owned();
    };
    match year.parse::<i32>() {
        Ok(year) => format!("{}-{month_day}", year - 1),
        Err(_) => date.to_owned(),
    }
}

async fn list(content_type: &'static str, filters: CatalogFilters) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let search = filters.search.as_deref().map(str::trim).filter(|term| !term.is_empty());

    let mut query = db::table("entertainments")
        .left_join("plan", col("plan.id").eq(col("entertainments.plan_id")))
        .select([
            "entertainments.id",
            "entertainments.name",
            "entertainments.name_bn",
            "entertainments.slug",
            "entertainments.description",
            "entertainments.description_bn",
            "entertainments.type as content_type",
            "entertainments.trailer_url_type",
            "entertainments.trailer_url",
            "entertainments.movie_access",
            "entertainments.plan_id",
            "plan.level as plan_level",
            "entertainments.language",
            "entertainments.IMDb_rating as imdb_rating_legacy",
            "entertainments.imdb_rating",
            "entertainments.duration",
            "entertainments.release_date",
            "entertainments.poster_url",
            "entertainments.thumbnail_url",
            "entertainments.poster_tv_url",
            "entertainments.is_restricted",
            "entertainments.blurhash",
        ])
        .filter(col("entertainments.type").eq(content_type))
        .filter(col("entertainments.status").eq(1))
        .filter(col("entertainments.deleted_at").is_null());

    if content_type == "movie" {
        query = query.filter(
            col("entertainments.release_date").le(laravel::now()) | col("entertainments.release_date").is_null(),
        );
    } else {
        query = query.filter(col("entertainments.release_date").le(laravel::now()));
    }

    if let Some(genre_id) = filters.genre_id {
        let genre_content = db::table("entertainment_gener_mapping")
            .select(["entertainment_id"])
            .filter(col("genre_id").eq(genre_id))
            .filter(col("deleted_at").is_null());
        query = query.filter(col("entertainments.id").is_in(genre_content));
    }

    if let Some(is_restricted) = filters.is_restricted {
        query = query.filter(col("entertainments.is_restricted").eq(is_restricted));
    }

    if let Some(search) = search {
        let pattern = format!("%{search}%");
        let name_matches = col("entertainments.name").like(pattern.clone());

        if content_type == "tvshow" {
            let genre_matches = db::exists(
                db::table("entertainment_gener_mapping as egm")
                    .join("genres as g", col("g.id").eq(col("egm.genre_id")))
                    .filter(col("egm.entertainment_id").eq(col("entertainments.id")))
                    .filter(col("g.name").like(pattern)),
            );
            query = query.filter(name_matches | genre_matches);
        } else {
            query = query.filter(name_matches);
        }
    }

    if let Some(cursor) = filters.cursor.filter(|_| content_type == "tvshow") {
        query = query.filter(col("entertainments.id").lt(cursor));
    }

    let page = query
        .order_by(col("entertainments.id").desc())
        .simple_paginate::<CatalogRecord>(per_page)
        .await?;
    let has_more = page.has_more_pages();
    let mut records = page.into_items();
    let next_cursor = if has_more {
        records.last().map(|record| record.id.to_string())
    } else {
        None
    };
    let genres_by_content = load_genres(&records).await?;
    let items: Vec<CatalogItem> = records
        .drain(..)
        .map(|record| {
            let genres = genres_by_content.get(&record.id).cloned().unwrap_or_default();
            CatalogItem::from_record(record, genres)
        })
        .collect();

    let mut response = serde_json::json!({
        "status": true,
        "data": items,
    });

    if content_type == "tvshow" {
        response["has_more"] = serde_json::json!(has_more);
        response["hasMore"] = serde_json::json!(has_more);
        response["next_cursor"] = serde_json::json!(next_cursor);
        response["per_page"] = serde_json::json!(per_page);
    }

    Ok(Json(response))
}

async fn load_genres(records: &[CatalogRecord]) -> laravel::Result<HashMap<String, Vec<Genre>>> {
    let ids: Vec<String> = records.iter().map(|record| record.id.clone()).collect();
    if ids.is_empty() {
        return Ok(HashMap::new());
    }

    let rows: Vec<GenreRecord> = db::table("entertainment_gener_mapping as egm")
        .join("genres as g", col("g.id").eq(col("egm.genre_id")))
        .select(["egm.entertainment_id", "g.id", "g.name"])
        .filter(col("egm.entertainment_id").is_in(&ids))
        .filter(col("egm.deleted_at").is_null())
        .filter(col("g.deleted_at").is_null())
        .order_by(col("g.id"))
        .get()
        .await?;

    let mut genres_by_content: HashMap<String, Vec<Genre>> = HashMap::new();
    for row in rows {
        genres_by_content.entry(row.entertainment_id).or_default().push(Genre {
            id: row.id,
            name: row.name,
        });
    }

    Ok(genres_by_content)
}

impl CatalogItem {
    fn from_record(record: CatalogRecord, genres: Vec<Genre>) -> Self {
        let asset_type = record.content_type.clone().unwrap_or_else(|| "movie".to_owned());
        let name = record.name.clone();
        let movie_access = record.movie_access.clone();
        let is_paid = movie_access.as_deref() == Some("paid");
        let is_pay_per_view = movie_access.as_deref() == Some("pay-per-view");

        Self {
            id: record.id,
            name: name.clone(),
            title: name.clone(),
            name_bn: record.name_bn,
            name_en: name,
            slug: record.slug,
            description: record.description.clone(),
            description_bn: record.description_bn,
            description_en: record.description,
            kind: record.content_type,
            trailer_url_type: record.trailer_url_type,
            trailer_url: record.trailer_url,
            movie_access,
            plan_id: record.plan_id,
            plan_level: record.plan_level,
            language: record.language,
            imdb_rating: record.imdb_rating_legacy.or(record.imdb_rating),
            duration: record.duration,
            release_date: record.release_date.map(|date| date.to_string()),
            poster_image: public_asset_url(record.poster_url.clone(), &asset_type, "image"),
            poster_tv_image: public_asset_url(record.poster_tv_url.clone(), &asset_type, "image"),
            thumbnail_image: public_asset_url(record.thumbnail_url, &asset_type, "image"),
            is_restricted: record.is_restricted.unwrap_or_default() != 0,
            is_watch_list: false,
            genres,
            show_premium_badge: is_paid && !is_pay_per_view && record.plan_level.unwrap_or_default() > 0,
            is_purchased: false,
            is_pay_per_view,
            is_paid,
            blurhash: record.blurhash,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::{CatalogItem, CatalogRecord, ContentListDetails, ContentListItem, value_ids};

    #[test]
    fn generic_content_list_matches_mobile_poster_response_shape_without_personal_state() {
        let item = ContentListItem {
            id: "movie-1".into(),
            poster_image: Some("poster.jpg".into()),
            poster_tv_image: None,
            details: ContentListDetails {
                name: Some("Sample".into()),
                content_type: Some("movie".into()),
                is_device_supported: 0,
                access: Some("free".into()),
                imdb_rating: Some("8.1".into()),
                has_content_access: 0,
                required_plan_level: 2,
                season_data: None,
                tv_show_data: None,
                is_restricted: 0,
            },
        };

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["id"], "movie-1");
        assert_eq!(json["poster_image"], "poster.jpg");
        assert_eq!(json["details"]["type"], "movie");
        assert_eq!(json["details"]["is_device_supported"], 0);
        assert_eq!(json["details"]["has_content_access"], 0);
        assert!(json["details"].get("is_watch_list").is_none());
    }

    #[test]
    fn custom_section_ids_accept_strings_and_numbers_and_ignore_other_values() {
        assert_eq!(
            value_ids(serde_json::json!(["show-2", 7, null, true])),
            vec!["show-2", "7"]
        );
    }

    #[test]
    fn public_item_keeps_php_catalog_field_names_and_hides_user_state() {
        let item = CatalogItem::from_record(
            CatalogRecord {
                id: "019a7c11-2d72-7a20-a65f-11aa22334455".into(),
                name: Some("Sample".into()),
                name_bn: Some("নমুনা".into()),
                slug: Some("sample".into()),
                description: Some("Description".into()),
                description_bn: None,
                content_type: Some("movie".into()),
                trailer_url_type: Some("YouTube".into()),
                trailer_url: Some("https://video.example/trailer".into()),
                movie_access: Some("paid".into()),
                plan_id: Some(2),
                plan_level: Some(2),
                language: Some("bn".into()),
                imdb_rating_legacy: None,
                imdb_rating: Some("8.1".into()),
                duration: None,
                release_date: None,
                poster_url: Some("https://images.example/poster.jpg".into()),
                thumbnail_url: None,
                poster_tv_url: None,
                is_restricted: Some(0),
                blurhash: None,
            },
            Vec::new(),
        );

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["id"], "019a7c11-2d72-7a20-a65f-11aa22334455");
        assert_eq!(json["type"], "movie");
        assert_eq!(json["name_en"], "Sample");
        assert_eq!(json["poster_image"], "https://images.example/poster.jpg");
        assert_eq!(json["imdb_rating"], "8.1");
        assert_eq!(json["is_watch_list"], false);
        assert_eq!(json["is_purchased"], false);
        assert_eq!(json["is_paid"], true);
    }
}
