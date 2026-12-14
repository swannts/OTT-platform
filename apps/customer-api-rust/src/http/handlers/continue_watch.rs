use std::collections::HashSet;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json};
use std::collections::HashMap;

use crate::http::assets::public_asset_url;
use crate::http::handlers::customer_auth::{CustomerViewer, resolve_customer_viewer};

#[laravel::input]
#[derive(Default)]
struct SaveProgressInput {
    entertainment_id: Option<Value>,
    #[serde(alias = "type")]
    entertainment_type: Option<String>,
    watched_time: Option<Value>,
    #[serde(alias = "total_time")]
    total_watched_time: Option<Value>,
    episode_id: Option<Value>,
    profile_id: Option<i64>,
}

#[laravel::input]
#[derive(Default)]
struct DeleteProgressInput {
    id: Option<Value>,
    entertainment_type: Option<String>,
    episode_id: Option<Value>,
    profile_id: Option<i64>,
}

#[derive(db::FromRow)]
struct OwnedProfile {
    id: i64,
}

#[derive(db::FromRow)]
struct ViewerProfileFlags {
    is_child_profile: Option<i64>,
}

#[derive(db::FromRow)]
struct ProgressId {
    id: i64,
}

#[laravel::query]
pub struct ContinueWatchFilters {
    pub profile_id: Option<i64>,
    pub is_restricted: Option<i64>,
    #[default = 10]
    pub per_page: u32,
    #[default = 1]
    pub page: u32,
}

#[derive(db::FromRow)]
struct ContinueWatchRow {
    id: i64,
    entertainment_id: Option<String>,
    entertainment_type: Option<String>,
    episode_id: Option<String>,
    watched_time: Option<String>,
    total_watched_time: Option<String>,
}

#[derive(db::FromRow)]
struct CatalogMedia {
    id: String,
    name: Option<String>,
    thumbnail_url: Option<String>,
    poster_url: Option<String>,
}

#[derive(db::FromRow)]
struct StandaloneVideo {
    id: i64,
    name: Option<String>,
    poster_url: Option<String>,
}

#[derive(db::FromRow)]
struct WatchedEpisode {
    id: String,
    name: Option<String>,
    poster_url: Option<String>,
    season_id: Option<String>,
    season_name: Option<String>,
}

#[derive(Serialize)]
struct ContinueWatchItem {
    id: i64,
    thumbnail_image: Option<String>,
    details: ContinueWatchDetails,
    trailer_data: TrailerData,
}

#[derive(Serialize)]
struct ContinueWatchDetails {
    id: String,
    episode_id: Option<String>,
    name: Option<String>,
    #[serde(rename = "type")]
    item_type: String,
    watched_duration: String,
    total_duration: String,
    tv_show_data: Option<Value>,
}

#[derive(Serialize)]
struct TrailerData {
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
}

pub async fn index(Query(filters): Query<ContinueWatchFilters>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let Some(profile_id) = owned_active_profile(&viewer, filters.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let profile_flags: Option<ViewerProfileFlags> = db::table("user_multi_profiles")
        .select(["is_child_profile"])
        .filter(col("id").eq(profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let is_child_profile = profile_flags.and_then(|flags| flags.is_child_profile).unwrap_or(0) != 0;
    let restriction_filter = if is_child_profile {
        Some(0)
    } else {
        filters.is_restricted
    };
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let page = u64::from(filters.page.max(1));
    let entries: Vec<ContinueWatchRow> = db::table("continue_watch")
        .select([
            "id",
            "entertainment_id",
            "entertainment_type",
            "episode_id",
            "watched_time",
            "total_watched_time",
            "updated_at",
        ])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id))
        .filter(col("deleted_at").is_null())
        .filter(col("watched_time").is_not_null())
        .filter(col("total_watched_time").is_not_null())
        .order_by(col("updated_at").desc())
        .order_by(col("id").desc())
        .paginate::<ContinueWatchRow>(per_page)
        .page(page)
        .await?
        .into_items();

    let movie_ids = content_ids(&entries, "movie");
    let video_ids = content_ids(&entries, "video")
        .iter()
        .filter_map(|id| id.parse::<i64>().ok())
        .collect::<Vec<_>>();
    let episode_ids = entries
        .iter()
        .filter(|entry| entry.entertainment_type.as_deref() == Some("tvshow"))
        .filter_map(|entry| entry.episode_id.clone())
        .collect::<Vec<_>>();
    let mut movie_query = db::table("entertainments")
        .select(["id", "name", "thumbnail_url", "poster_url"])
        .filter(col("id").is_in(&movie_ids))
        .filter(col("type").eq("movie"))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if let Some(is_restricted) = restriction_filter {
        movie_query = movie_query.filter(col("is_restricted").eq(is_restricted));
    }
    let movies: Vec<CatalogMedia> = if movie_ids.is_empty() {
        Vec::new()
    } else {
        movie_query.get().await?
    };
    let mut video_query = db::table("videos")
        .select(["id", "name", "poster_url"])
        .filter(col("id").is_in(&video_ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if let Some(is_restricted) = restriction_filter {
        video_query = video_query.filter(col("is_restricted").eq(is_restricted));
    }
    let videos: Vec<StandaloneVideo> = if video_ids.is_empty() {
        Vec::new()
    } else {
        video_query.get().await?
    };
    let mut episode_query = db::table("episodes")
        .left_join("seasons", col("seasons.id").eq(col("episodes.season_id")))
        .select([
            "episodes.id",
            "episodes.name",
            "episodes.poster_url",
            "episodes.season_id",
            "seasons.name as season_name",
        ])
        .filter(col("episodes.id").is_in(&episode_ids))
        .filter(col("episodes.status").eq(1))
        .filter(col("episodes.deleted_at").is_null())
        .filter(col("seasons.deleted_at").is_null());
    if let Some(is_restricted) = restriction_filter {
        episode_query = episode_query.filter(col("episodes.is_restricted").eq(is_restricted));
    }
    let episodes: Vec<WatchedEpisode> = if episode_ids.is_empty() {
        Vec::new()
    } else {
        episode_query.get().await?
    };

    let movies = movies
        .into_iter()
        .map(|media| (media.id.clone(), media))
        .collect::<HashMap<_, _>>();
    let videos = videos
        .into_iter()
        .map(|media| (media.id.to_string(), media))
        .collect::<HashMap<_, _>>();
    let episodes = episodes
        .into_iter()
        .map(|media| (media.id.clone(), media))
        .collect::<HashMap<_, _>>();
    let items = entries
        .into_iter()
        .filter_map(|entry| map_continue_watch(entry, &movies, &videos, &episodes))
        .collect::<Vec<_>>();

    Ok(Json(json!({ "status": true, "message": "Continue watching list", "data": items })).into_response())
}

pub async fn store(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: SaveProgressInput = input_body(&request)?;
    let Some(profile_id) = owned_active_profile(&viewer, input.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let Some(entertainment_id) = input
        .entertainment_id
        .as_ref()
        .and_then(as_identifier)
        .filter(|value| value.len() <= 36)
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "An entertainment_id is required.",
        ));
    };
    let Some(raw_type) = input.entertainment_type.as_deref() else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "An entertainment_type is required.",
        ));
    };
    let item_type = if raw_type == "episode" { "tvshow" } else { raw_type };
    if !matches!(item_type, "movie" | "tvshow" | "video") {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The entertainment_type is invalid.",
        ));
    }
    let Some(watched_time) = input.watched_time.as_ref().and_then(as_duration) else {
        return Ok(Json(json!({ "status": true, "message": "Continue watching progress saved." })).into_response());
    };
    if is_zero_duration(&watched_time) {
        return Ok(Json(json!({ "status": true, "message": "Continue watching progress saved." })).into_response());
    }

    let total_watched_time = input
        .total_watched_time
        .as_ref()
        .and_then(as_duration)
        .unwrap_or_else(|| "00:00:01".to_owned());
    let episode_id = input.episode_id.as_ref().and_then(as_identifier);
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let mut matching = db::table("continue_watch")
        .filter(col("entertainment_id").eq(entertainment_id.as_str()))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id))
        .filter(col("entertainment_type").eq(item_type))
        .filter(col("deleted_at").is_null());
    matching = if let Some(episode_id) = episode_id.as_deref() {
        matching.filter(col("episode_id").eq(episode_id))
    } else {
        matching.filter(col("episode_id").is_null())
    };
    if matching.exists().await? {
        matching
            .update(db::values! {
                watched_time: watched_time,
                total_watched_time: total_watched_time,
                updated_at: now,
            })
            .await?;
    } else {
        db::table("continue_watch")
            .insert(db::values! {
                entertainment_id: entertainment_id.as_str(),
                user_id: viewer.user_id,
                profile_id: profile_id,
                entertainment_type: item_type,
                episode_id: episode_id.as_deref(),
                watched_time: watched_time,
                total_watched_time: total_watched_time,
                created_at: now.clone(),
                updated_at: now,
            })
            .await?;
    }

    Ok(Json(json!({ "status": true, "message": "Continue watching progress saved." })).into_response())
}

pub async fn destroy(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: DeleteProgressInput = input_body(&request)?;
    let profile_id = input
        .profile_id
        .or_else(|| query_param(&request, "profile_id").and_then(|value| value.parse().ok()));
    let Some(profile_id) = owned_active_profile(&viewer, profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let raw_ids = input
        .id
        .clone()
        .or_else(|| query_param(&request, "id").map(Value::String));
    let Some(ids) = raw_ids.as_ref().and_then(parse_ids) else {
        return Ok(Json(json!({ "status": true, "message": "Continue watching item removed." })).into_response());
    };

    let row_ids = ids.iter().filter_map(|id| id.parse::<i64>().ok()).collect::<Vec<_>>();
    let owned_rows: Vec<ProgressId> = if row_ids.is_empty() {
        Vec::new()
    } else {
        db::table("continue_watch")
            .select(["id"])
            .filter(col("id").is_in(&row_ids))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("profile_id").eq(profile_id))
            .filter(col("deleted_at").is_null())
            .get()
            .await?
    };
    let mut owned_ids = owned_rows.into_iter().map(|row| row.id).collect::<HashSet<_>>();

    if owned_ids.is_empty() {
        let item_type = input
            .entertainment_type
            .as_deref()
            .map(|value| if value == "episode" { "tvshow" } else { value });
        let mut fallback = db::table("continue_watch")
            .select(["id"])
            .filter(col("entertainment_id").is_in(&ids))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("profile_id").eq(profile_id))
            .filter(col("deleted_at").is_null());
        if let Some(item_type) = item_type.filter(|value| !value.is_empty()) {
            fallback = fallback.filter(col("entertainment_type").eq(item_type));
        }
        if let Some(episode_id) = input.episode_id.as_ref().and_then(as_identifier) {
            fallback = fallback.filter(col("episode_id").eq(episode_id));
        }
        let fallback_rows: Vec<ProgressId> = fallback.get().await?;
        owned_ids.extend(fallback_rows.into_iter().map(|row| row.id));
    }
    if !owned_ids.is_empty() {
        let owned_ids = owned_ids.into_iter().collect::<Vec<_>>();
        db::table("continue_watch")
            .filter(col("id").is_in(&owned_ids))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("profile_id").eq(profile_id))
            .delete()
            .await?;
    }

    Ok(Json(json!({ "status": true, "message": "Continue watching item removed." })).into_response())
}

fn content_ids(entries: &[ContinueWatchRow], item_type: &str) -> Vec<String> {
    entries
        .iter()
        .filter(|entry| entry.entertainment_type.as_deref() == Some(item_type))
        .filter_map(|entry| entry.entertainment_id.clone())
        .collect::<HashSet<_>>()
        .into_iter()
        .collect()
}

fn map_continue_watch(
    entry: ContinueWatchRow,
    movies: &HashMap<String, CatalogMedia>,
    videos: &HashMap<String, StandaloneVideo>,
    episodes: &HashMap<String, WatchedEpisode>,
) -> Option<ContinueWatchItem> {
    let item_type = entry.entertainment_type.as_deref()?;
    let entertainment_id = entry.entertainment_id?;
    let (name, thumbnail, asset_type, episode_id, tv_show_data) = match item_type {
        "movie" => {
            let media = movies.get(&entertainment_id)?;
            (
                media.name.clone(),
                media.thumbnail_url.clone().or(media.poster_url.clone()),
                "movie",
                None,
                None,
            )
        }
        "video" => {
            let media = videos.get(&entertainment_id)?;
            (media.name.clone(), media.poster_url.clone(), "video", None, None)
        }
        "tvshow" => {
            let episode_id = entry.episode_id.clone()?;
            let episode = episodes.get(&episode_id)?;
            let show_data = episode.season_id.as_ref().map(|season_id| {
                json!({
                    "id": season_id,
                    "episode_name": episode.name.clone(),
                    "season_name": episode.season_name.clone(),
                    "season_id": season_id,
                })
            });
            (
                episode.name.clone(),
                episode.poster_url.clone(),
                "episode",
                Some(episode_id),
                show_data,
            )
        }
        _ => return None,
    };
    Some(ContinueWatchItem {
        id: entry.id,
        thumbnail_image: public_asset_url(thumbnail, asset_type, "image"),
        details: ContinueWatchDetails {
            id: entertainment_id,
            episode_id,
            name,
            item_type: item_type.to_owned(),
            watched_duration: entry.watched_time.unwrap_or_else(|| "00:00:01".to_owned()),
            total_duration: entry.total_watched_time.unwrap_or_else(|| "00:00:01".to_owned()),
            tv_show_data,
        },
        trailer_data: TrailerData {
            trailer_url_type: None,
            trailer_url: None,
        },
    })
}

async fn owned_active_profile(viewer: &CustomerViewer, requested: Option<i64>) -> laravel::Result<Option<i64>> {
    let Some(active_profile_id) = viewer.active_profile_id else {
        return Ok(None);
    };
    if requested.is_some_and(|profile_id| profile_id != active_profile_id) {
        return Ok(None);
    }
    let profile: Option<OwnedProfile> = db::table("user_multi_profiles")
        .select(["id"])
        .filter(col("id").eq(active_profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    Ok(profile.map(|profile| profile.id))
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn input_body<T: laravel::validation::FromInput + Default>(request: &Request) -> laravel::Result<T> {
    if request.content().is_some_and(|body| !body.is_empty()) {
        request.parse()
    } else {
        Ok(T::default())
    }
}

fn as_identifier(value: &Value) -> Option<String> {
    match value {
        Value::String(value) if !value.is_empty() && value.len() <= 4000 => Some(value.clone()),
        Value::Number(value) => Some(value.to_string()),
        _ => None,
    }
}

fn as_duration(value: &Value) -> Option<String> {
    match value {
        Value::String(value) if !value.trim().is_empty() && value.len() <= 32 => Some(value.trim().to_owned()),
        Value::Number(value) => value
            .as_i64()
            .filter(|seconds| *seconds >= 0)
            .map(|value| value.to_string()),
        _ => None,
    }
}

fn is_zero_duration(value: &str) -> bool {
    matches!(value, "0" | "00:00:00")
}

fn parse_ids(value: &Value) -> Option<Vec<String>> {
    let values = match value {
        Value::Array(values) => values.iter().collect::<Vec<_>>(),
        value => vec![value],
    };
    let mut ids = Vec::new();
    let mut seen = HashSet::new();
    for value in values {
        let raw = as_identifier(value)?;
        for id in raw.split(',').map(str::trim) {
            if id.is_empty() || id.len() > 36 {
                return None;
            }
            if seen.insert(id.to_owned()) {
                ids.push(id.to_owned());
            }
            if ids.len() > 100 {
                return None;
            }
        }
    }
    (!ids.is_empty()).then_some(ids)
}

fn query_param(request: &Request, name: &str) -> Option<String> {
    request.uri().query()?.split('&').rev().find_map(|pair| {
        let (key, value) = pair.split_once('=')?;
        (key == name).then(|| value.replace('+', " "))
    })
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{
        CatalogMedia, ContinueWatchRow, SaveProgressInput, StandaloneVideo, WatchedEpisode, as_duration, as_identifier,
        is_zero_duration, map_continue_watch, parse_ids,
    };
    use serde_json::json;
    use std::collections::HashMap;

    #[test]
    fn ids_accept_numeric_and_uuid_content_identifiers_but_bound_inputs() {
        assert_eq!(
            parse_ids(&json!("18,0194a91b-2fe4-7d1c-a152-1ed811872153")),
            Some(vec!["18".to_owned(), "0194a91b-2fe4-7d1c-a152-1ed811872153".to_owned()])
        );
        assert_eq!(
            parse_ids(&json!([19, 20])),
            Some(vec!["19".to_owned(), "20".to_owned()])
        );
        assert_eq!(parse_ids(&json!("")), None);
        assert_eq!(parse_ids(&json!(["ok", null])), None);
    }

    #[test]
    fn identifiers_accept_legacy_numeric_video_ids_and_uuid_catalog_ids() {
        assert_eq!(as_identifier(&json!(15)), Some("15".to_owned()));
        assert_eq!(
            as_identifier(&json!("0194a91b-2fe4-7d1c-a152-1ed811872153")),
            Some("0194a91b-2fe4-7d1c-a152-1ed811872153".to_owned())
        );
        assert_eq!(as_identifier(&json!(null)), None);
    }

    #[test]
    fn accepts_web_and_flutter_continue_watch_payload_shapes() {
        let web: SaveProgressInput = serde_json::from_value(json!({
            "entertainment_id": "content-uuid",
            "type": "movie",
            "watched_time": 90,
            "total_time": 3600,
        }))
        .expect("web's seconds-based payload parses");
        assert_eq!(web.entertainment_type.as_deref(), Some("movie"));
        assert_eq!(web.watched_time.as_ref().and_then(as_duration).as_deref(), Some("90"));
        assert_eq!(
            web.total_watched_time.as_ref().and_then(as_duration).as_deref(),
            Some("3600")
        );

        let flutter: SaveProgressInput = serde_json::from_value(json!({
            "entertainment_id": "content-uuid",
            "entertainment_type": "movie",
            "watched_time": "00:01:30",
            "total_watched_time": "01:00:00",
        }))
        .expect("Flutter's duration-string payload parses");
        assert_eq!(
            flutter.watched_time.as_ref().and_then(as_duration).as_deref(),
            Some("00:01:30")
        );
        assert!(is_zero_duration("0"));
        assert!(is_zero_duration("00:00:00"));
        assert!(!is_zero_duration("00:00:01"));
    }

    #[test]
    fn continue_watch_movie_response_preserves_uuid_and_falls_back_to_poster() {
        let id = "0194a91b-2fe4-7d1c-a152-1ed811872153".to_owned();
        let mut movies = HashMap::new();
        movies.insert(
            id.clone(),
            CatalogMedia {
                id: id.clone(),
                name: Some("A movie".to_owned()),
                thumbnail_url: None,
                poster_url: Some("https://cdn.example/poster.jpg".to_owned()),
            },
        );
        let item = map_continue_watch(
            ContinueWatchRow {
                id: 3,
                entertainment_id: Some(id.clone()),
                entertainment_type: Some("movie".to_owned()),
                episode_id: None,
                watched_time: Some("00:04:00".to_owned()),
                total_watched_time: Some("01:20:00".to_owned()),
            },
            &movies,
            &HashMap::<String, StandaloneVideo>::new(),
            &HashMap::<String, WatchedEpisode>::new(),
        )
        .expect("published movie is included");
        let item = serde_json::to_value(item).expect("continue-watch response serializes");
        assert_eq!(item["details"]["id"], id);
        assert_eq!(item["details"]["type"], "movie");
        assert_eq!(item["details"]["watched_duration"], "00:04:00");
        assert_eq!(item["thumbnail_image"], "https://cdn.example/poster.jpg");
        assert_eq!(item["trailer_data"]["trailer_url"], serde_json::Value::Null);
    }

    #[test]
    fn continue_watch_episode_includes_parent_season_context() {
        let show_id = "0194a91b-2fe4-7d1c-a152-1ed811872153".to_owned();
        let episode_id = "0194a91b-2fe4-7d1c-a152-1ed811872154".to_owned();
        let season_id = "0194a91b-2fe4-7d1c-a152-1ed811872155".to_owned();
        let mut episodes = HashMap::new();
        episodes.insert(
            episode_id.clone(),
            WatchedEpisode {
                id: episode_id.clone(),
                name: Some("Episode 1".to_owned()),
                poster_url: None,
                season_id: Some(season_id.clone()),
                season_name: Some("Season 1".to_owned()),
            },
        );
        let item = map_continue_watch(
            ContinueWatchRow {
                id: 4,
                entertainment_id: Some(show_id.clone()),
                entertainment_type: Some("tvshow".to_owned()),
                episode_id: Some(episode_id.clone()),
                watched_time: None,
                total_watched_time: None,
            },
            &HashMap::<String, CatalogMedia>::new(),
            &HashMap::<String, StandaloneVideo>::new(),
            &episodes,
        )
        .expect("published episode is included");
        let item = serde_json::to_value(item).expect("continue-watch response serializes");
        assert_eq!(item["details"]["id"], show_id);
        assert_eq!(item["details"]["episode_id"], episode_id);
        assert_eq!(item["details"]["tv_show_data"]["season_id"], season_id);
        assert_eq!(item["details"]["watched_duration"], "00:00:01");
    }
}
