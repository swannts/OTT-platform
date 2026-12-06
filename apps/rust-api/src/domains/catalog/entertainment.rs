use std::collections::{HashMap, HashSet};

use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::get,
    Json, Router,
};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::{FromRow, MySql, MySqlPool, QueryBuilder};

use crate::{
    shared::{
        authenticate_optional, get_settings, ok_response, pagination_bounds, storage_url, AuthUser,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/movie-list", get(movie_list_v3))
        .route("/api/v3/tvshow-list", get(tvshow_list_v3))
        .route("/api/v3/content-list", get(content_list_v3))
        .route("/api/v3/episode-list", get(episode_list_v3))
        .route("/api/v3/content-details", get(content_details_v3))
        .route("/api/movie-details", get(movie_details))
        .route("/api/v2/movie-details", get(movie_details_v2))
        .route("/api/tvshow-list", get(tvshow_list))
        .route("/api/v2/tvshow-list", get(tvshow_list_v2))
        .route("/api/tvshow-details", get(tvshow_details))
        .route("/api/v2/tvshow-details", get(tvshow_details_v2))
        .route("/api/episode-list", get(episode_list))
        .route("/api/episode-details", get(episode_details))
        .route("/api/v2/episode-details", get(episode_details_v2))
        .route("/api/coming-soon", get(coming_soon))
        .route("/api/genre-content-list", get(genre_content_list))
        .route("/api/tvshows/{tvshow}/plan-level", get(tvshow_plan_level))
}

#[derive(Debug, Deserialize)]
pub struct EntertainmentListQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub cursor: Option<u64>,
    pub search: Option<String>,
    pub genre_id: Option<String>,
    pub actor_id: Option<String>,
    pub director_id: Option<String>,
    pub language: Option<String>,
    pub access: Option<String>,
    pub is_restricted: Option<i8>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub content_type_alt: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct ContentListV3Query {
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    #[serde(rename = "content_type")]
    pub content_type_new: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub is_restricted: Option<i8>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DetailsQuery {
    pub id: Option<u64>,
    pub movie_id: Option<u64>,
    pub tvshow_id: Option<u64>,
    pub episode_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
    pub device_id: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct EpisodeListQuery {
    pub tvshow_id: Option<u64>,
    pub season_id: Option<u64>,
    pub search: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, FromRow)]
struct EntRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    content_type: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    video_upload_type: Option<String>,
    video_url_input: Option<String>,
    movie_access: Option<String>,
    imdb_rating: Option<String>,
    content_rating: Option<String>,
    plan_id: Option<u64>,
    plan_level: Option<i64>,
    language: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    thumbnail_url: Option<String>,
    bunny_video_url: Option<String>,
    blurhash: Option<String>,
    is_restricted: Option<i8>,
    status: Option<i8>,
}

#[derive(Debug, FromRow)]
struct EpisodeRow {
    id: u64,
    entertainment_id: u64,
    season_id: Option<u64>,
    episode_number: Option<String>,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    access: Option<String>,
    plan_id: Option<u64>,
    plan_level: Option<i64>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    video_upload_type: Option<String>,
    video_url_input: Option<String>,
    imdb_rating: Option<String>,
    is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
struct VideoRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    access: Option<String>,
    plan_id: Option<u64>,
    plan_level: Option<i64>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    video_upload_type: Option<String>,
    video_url_input: Option<String>,
    imdb_rating: Option<String>,
    is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
struct SeasonRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    total_episode: i64,
}

#[derive(Debug, FromRow)]
struct StreamQualityRow {
    id: u64,
    url_type: Option<String>,
    url: Option<String>,
    quality: Option<String>,
}

#[derive(Debug, FromRow)]
struct GenreMapRow {
    entertainment_id: u64,
    genre_id: u64,
    genre_name: Option<String>,
}

async fn resolve_user_context(
    pool: &MySqlPool,
    headers: &HeaderMap,
    state: &AppState,
    requested_profile_id: Option<u64>,
) -> Result<
    (
        Option<AuthUser>,
        Option<u64>,
        bool,
        u64,
        i64,
        HashMap<String, HashSet<u64>>,
    ),
    ApiError,
> {
    let auth = authenticate_optional(state, headers).await;
    let Some(ref u) = auth else {
        return Ok((None, None, false, 0, 0, HashMap::new()));
    };

    let active_profile: Option<Option<u64>> = sqlx::query_scalar(
        "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? LIMIT 1",
    )
    .bind(u.id)
    .bind(u.token_id)
    .fetch_optional(pool)
    .await?;

    let profile_id = active_profile
        .flatten()
        .filter(|pid| requested_profile_id.map_or(true, |req| req == *pid));

    let child_profile = if let Some(pid) = profile_id {
        let flag: Option<Option<i8>> = sqlx::query_scalar(
            "SELECT is_child_profile FROM user_multi_profiles WHERE id = ? AND user_id = ? LIMIT 1",
        )
        .bind(pid)
        .bind(u.id)
        .fetch_optional(pool)
        .await?;
        flag.flatten().unwrap_or(0) != 0
    } else {
        false
    };

    let sub: Option<(u64, Option<i64>)> = sqlx::query_as(
        "SELECT s.plan_id, p.level \
         FROM subscriptions s \
         LEFT JOIN plan p ON p.id = s.plan_id \
         WHERE s.user_id = ? AND s.status = 'active' \
         ORDER BY s.id DESC LIMIT 1",
    )
    .bind(u.id)
    .fetch_optional(pool)
    .await?;
    let (user_plan_id, user_plan_level) = sub.map_or((0, 0), |(pid, lvl)| (pid, lvl.unwrap_or(0)));

    let ppv_rows: Vec<(u64, Option<String>)> = sqlx::query_as(
        "SELECT movie_id, type FROM pay_per_views \
         WHERE user_id = ? AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP())",
    )
    .bind(u.id)
    .fetch_all(pool)
    .await?;
    let mut purchased: HashMap<String, HashSet<u64>> = HashMap::new();
    for (mid, t) in ppv_rows {
        if let Some(t) = t {
            purchased.entry(t).or_default().insert(mid);
        }
    }

    Ok((
        auth,
        profile_id,
        child_profile,
        user_plan_id,
        user_plan_level,
        purchased,
    ))
}

fn detect_device_type(headers: &HeaderMap) -> String {
    headers
        .get("device-type")
        .and_then(|v| v.to_str().ok())
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("mobile")
        .to_owned()
}

fn compute_access(
    access: Option<&str>,
    plan_id: Option<u64>,
    content_id: u64,
    content_type: &str,
    user_plan_id: u64,
    purchased: &HashMap<String, HashSet<u64>>,
) -> (i8, u64) {
    match access.unwrap_or("").trim().to_lowercase().as_str() {
        "free" => (1, 0),
        "paid" => {
            let req = plan_id.unwrap_or(0);
            (if user_plan_id >= req { 1 } else { 0 }, req)
        }
        "pay-per-view" => {
            let has = purchased
                .get(content_type)
                .is_some_and(|s| s.contains(&content_id));
            (if has { 1 } else { 0 }, 0)
        }
        _ => (0, 0),
    }
}

async fn load_genres_map(
    pool: &MySqlPool,
    ids: &[u64],
) -> Result<HashMap<u64, Vec<Value>>, ApiError> {
    if ids.is_empty() {
        return Ok(HashMap::new());
    }
    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT egm.entertainment_id, g.id AS genre_id, g.name AS genre_name \
         FROM entertainment_gener_mapping egm \
         JOIN genres g ON g.id = egm.genre_id AND g.deleted_at IS NULL \
         WHERE egm.entertainment_id IN (",
    );
    let mut sep = qb.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let rows: Vec<GenreMapRow> = qb.build_query_as::<GenreMapRow>().fetch_all(pool).await?;
    let mut map: HashMap<u64, Vec<Value>> = HashMap::new();
    for r in rows {
        map.entry(r.entertainment_id).or_default().push(json!({
            "id": r.genre_id,
            "name": r.genre_name,
        }));
    }
    Ok(map)
}

async fn load_watchlist_set(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    ids: &[u64],
    content_type: Option<&str>,
) -> Result<HashSet<u64>, ApiError> {
    if ids.is_empty() {
        return Ok(HashSet::new());
    }
    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT entertainment_id FROM watchlists WHERE deleted_at IS NULL AND user_id = ",
    );
    qb.push_bind(user_id);
    qb.push(" AND profile_id = ").push_bind(profile_id);
    if let Some(ct) = content_type {
        qb.push(" AND type = ").push_bind(ct);
    }
    qb.push(" AND entertainment_id IN (");
    let mut sep = qb.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let rows: Vec<(u64,)> = qb.build_query_as::<(u64,)>().fetch_all(pool).await?;
    Ok(rows.into_iter().map(|r| r.0).collect())
}

fn format_ent_v3(
    r: &EntRow,
    device_type: &str,
    user_plan_level: i64,
    purchased: &HashMap<String, HashSet<u64>>,
    genres_map: &HashMap<u64, Vec<Value>>,
    watchlist_set: &HashSet<u64>,
) -> Value {
    let ctype = r.content_type.as_deref().unwrap_or("movie");
    let access = r.movie_access.as_deref().unwrap_or("");
    let is_ppv = access == "pay-per-view";
    let is_paid = access == "paid";
    let plan_level = r.plan_level.unwrap_or(0);
    let show_premium_badge = !is_ppv && is_paid && plan_level > user_plan_level;
    let is_purchased = is_ppv && purchased.get(ctype).is_some_and(|s| s.contains(&r.id));

    let poster_raw =
        if device_type == "tv" && r.poster_tv_url.as_deref().is_some_and(|s| !s.is_empty()) {
            r.poster_tv_url.as_deref()
        } else {
            r.poster_url.as_deref()
        };
    let trailer_url = if r.trailer_url_type.as_deref() == Some("Local") {
        storage_url(r.trailer_url.as_deref(), "video", ctype)
    } else {
        r.trailer_url.clone()
    };

    json!({
        "id": r.id,
        "name": r.name,
        "title": r.name,
        "name_bn": r.name_bn,
        "name_en": r.name,
        "slug": r.slug,
        "description": r.description,
        "description_bn": r.description_bn,
        "description_en": r.description,
        "type": ctype,
        "trailer_url_type": r.trailer_url_type,
        "trailer_url": trailer_url,
        "movie_access": r.movie_access,
        "imdb_rating": r.imdb_rating,
        "plan_id": r.plan_id,
        "plan_level": plan_level,
        "language": r.language,
        "duration": r.duration,
        "release_date": r.release_date,
        "poster_image": storage_url(poster_raw, "image", ctype),
        "is_watch_list": watchlist_set.contains(&r.id),
        "genres": genres_map.get(&r.id).cloned().unwrap_or_default(),
        "show_premium_badge": show_premium_badge,
        "is_purchased": is_purchased,
        "is_pay_per_view": is_ppv,
        "is_paid": is_paid,
        "blurhash": r.blurhash,
    })
}

const ENT_SELECT: &str = "\
    SELECT e.id, e.name, e.name_bn, e.slug, e.description, e.description_bn, e.type AS content_type, \
           e.trailer_url_type, e.trailer_url, e.video_upload_type, e.video_url_input, \
           e.movie_access, CAST(e.IMDb_rating AS CHAR) AS imdb_rating, e.content_rating, \
           e.plan_id, p.level AS plan_level, e.language, e.duration, \
           CAST(e.release_date AS CHAR) AS release_date, e.poster_url, e.poster_tv_url, \
           e.thumbnail_url, e.bunny_video_url, e.blurhash, e.is_restricted, e.status \
    FROM entertainments e \
    LEFT JOIN plan p ON p.id = e.plan_id";

async fn movie_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (auth, profile_id, child_only, _, user_plan_level, purchased) =
        resolve_user_context(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let mut qb = QueryBuilder::<MySql>::new(format!(
        "{ENT_SELECT} WHERE e.deleted_at IS NULL AND e.status = 1 \
         AND (e.release_date IS NULL OR e.release_date <= CURRENT_DATE())"
    ));

    let has_lang = q.language.as_deref().is_some_and(|s| !s.is_empty());
    let has_genre = q.genre_id.as_deref().is_some_and(|s| !s.is_empty());
    let has_actor = q.actor_id.as_deref().is_some_and(|s| !s.is_empty());
    if !has_lang && !has_genre && !has_actor {
        qb.push(" AND e.type = 'movie'");
    }
    if child_only {
        qb.push(" AND e.is_restricted = 0");
    } else if let Some(r) = q.is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    if let Some(ref s) = q.search {
        let trimmed = s.trim();
        if !trimmed.is_empty() {
            qb.push(" AND e.name LIKE ")
                .push_bind(format!("%{trimmed}%"));
        }
    }
    if let Some(ref gid) = q.genre_id {
        if !gid.is_empty() {
            qb.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_gener_mapping WHERE genre_id = ")
                .push_bind(gid)
                .push(")");
        }
    }
    if let Some(ref aid) = q.actor_id {
        if !aid.is_empty() {
            let settings = get_settings(&state.pool, &["movie", "tvshow"]).await?;
            let movie_on = settings.get("movie").and_then(|v| v.as_deref()) == Some("1");
            let tv_on = settings.get("tvshow").and_then(|v| v.as_deref()) == Some("1");
            qb.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_talent_mapping WHERE talent_id = ")
                .push_bind(aid)
                .push(")");
            match (movie_on, tv_on) {
                (true, true) => {
                    qb.push(" AND e.type IN ('movie', 'tvshow')");
                }
                (true, false) => {
                    qb.push(" AND e.type = 'movie'");
                }
                (false, true) => {
                    qb.push(" AND e.type = 'tvshow'");
                }
                (false, false) => {}
            }
        }
    }
    if let Some(ref lang) = q.language {
        if !lang.is_empty() {
            qb.push(" AND e.language = ").push_bind(lang);
        }
    }

    qb.push(" ORDER BY e.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<EntRow> = qb.build_query_as::<EntRow>().fetch_all(&state.pool).await?;
    let ids: Vec<u64> = rows.iter().map(|r| r.id).collect();
    let genres_map = load_genres_map(&state.pool, &ids).await?;
    let watchlist_set = match (auth, profile_id) {
        (Some(u), Some(pid)) => {
            load_watchlist_set(&state.pool, u.id, pid, &ids, Some("movie")).await?
        }
        _ => HashSet::new(),
    };

    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            format_ent_v3(
                r,
                &device_type,
                user_plan_level,
                &purchased,
                &genres_map,
                &watchlist_set,
            )
        })
        .collect();

    Ok(ok_response("Movie list", json!(data)))
}

async fn tvshow_list_query(
    state: &AppState,
    headers: &HeaderMap,
    q: &EntertainmentListQuery,
    v3: bool,
) -> Result<(Vec<Value>, bool, Option<String>, u64), ApiError> {
    let (auth, profile_id, child_only, _, user_plan_level, purchased) =
        resolve_user_context(&state.pool, headers, state, q.profile_id).await?;
    let device_type = detect_device_type(headers);
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let mut qb = QueryBuilder::<MySql>::new(format!(
        "{ENT_SELECT} WHERE e.deleted_at IS NULL AND e.status = 1 AND e.type = 'tvshow' \
         AND (e.release_date IS NULL OR e.release_date <= CURRENT_DATE()) \
         AND EXISTS (SELECT 1 FROM episodes ep WHERE ep.entertainment_id = e.id)"
    ));

    if child_only {
        qb.push(" AND e.is_restricted = 0");
    } else if let Some(r) = q.is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    if let Some(ref s) = q.search {
        let trimmed = s.trim();
        if !trimmed.is_empty() {
            qb.push(" AND (e.name LIKE ")
                .push_bind(format!("%{trimmed}%"))
                .push(" OR EXISTS (SELECT 1 FROM entertainment_gener_mapping egm JOIN genres g ON g.id = egm.genre_id WHERE egm.entertainment_id = e.id AND g.name LIKE ")
                .push_bind(format!("%{trimmed}%"))
                .push("))");
        }
    }
    if let Some(cursor) = q.cursor {
        qb.push(" AND e.id < ").push_bind(cursor);
    }

    qb.push(" ORDER BY e.id DESC LIMIT ")
        .push_bind(per_page + 1);
    if q.cursor.is_none() {
        qb.push(" OFFSET ").push_bind(offset);
    }

    let mut rows: Vec<EntRow> = qb.build_query_as::<EntRow>().fetch_all(&state.pool).await?;
    let has_more = rows.len() as u64 > per_page;
    if has_more {
        rows.truncate(per_page as usize);
    }
    let next_cursor = if has_more {
        rows.last().map(|r| r.id.to_string())
    } else {
        None
    };

    let ids: Vec<u64> = rows.iter().map(|r| r.id).collect();
    let genres_map = load_genres_map(&state.pool, &ids).await?;
    let watchlist_set = match (auth, profile_id) {
        (Some(u), Some(pid)) => {
            load_watchlist_set(&state.pool, u.id, pid, &ids, Some("tvshow")).await?
        }
        _ => HashSet::new(),
    };

    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            if v3 {
                format_ent_v3(
                    r,
                    &device_type,
                    user_plan_level,
                    &purchased,
                    &genres_map,
                    &watchlist_set,
                )
            } else {
                json!({
                    "id": r.id,
                    "name": r.name,
                    "slug": r.slug,
                    "description": r.description,
                    "type": r.content_type,
                    "movie_access": r.movie_access,
                    "plan_id": r.plan_id,
                    "plan_level": r.plan_level,
                    "imdb_rating": r.imdb_rating,
                    "release_date": r.release_date,
                    "poster_image": storage_url(r.poster_url.as_deref(), "image", "tvshow"),
                    "poster_tv_image": storage_url(r.poster_tv_url.as_deref(), "image", "tvshow"),
                    "is_watch_list": watchlist_set.contains(&r.id),
                    "genres": genres_map.get(&r.id).cloned().unwrap_or_default(),
                })
            }
        })
        .collect();

    Ok((data, has_more, next_cursor, per_page))
}

async fn tvshow_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (data, _, _, _) = tvshow_list_query(&state, &headers, &q, false).await?;
    Ok(ok_response("TV show list", json!(data)))
}

async fn tvshow_list_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (data, _, _, _) = tvshow_list_query(&state, &headers, &q, false).await?;
    Ok(ok_response("TV show list", json!(data)))
}

async fn tvshow_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (data, has_more, next_cursor, per_page) =
        tvshow_list_query(&state, &headers, &q, true).await?;
    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "TV show list",
            "data": data,
            "has_more": has_more,
            "hasMore": has_more,
            "next_cursor": next_cursor,
            "per_page": per_page,
        })),
    ))
}

async fn content_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ContentListV3Query>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let requested_type = q
        .content_type_new
        .as_deref()
        .or(q.content_type.as_deref())
        .ok_or(ApiError::BadRequest("type parameter is required"))?;

    let normalized = match requested_type {
        "latest_movie" => "latest-movies",
        "popular_movie" => "popular-movies",
        "popular_tvshow" => "popular-tv-shows",
        "popular_video" => "most-watched-videos",
        "based_on_likes" => "based-on-likes",
        "based_on_imdb" => "top-rated-movies",
        "trending_in_country" => "trending-movies",
        other => other,
    };

    let mut base_type = match normalized {
        "latest-movies" | "popular-movies" | "top-rated-movies" | "based-on-likes"
        | "trending-movies" => Some("movie"),
        "popular-tv-shows" => Some("tvshow"),
        "most-watched-videos" => Some("video"),
        "movie" | "tvshow" | "episode" | "video" => Some(normalized),
        _ => None,
    };

    let mut custom_ids: Vec<u64> = Vec::new();
    if base_type.is_none() {
        let row: Option<(Option<String>, Option<String>)> = sqlx::query_as(
            "SELECT type, value FROM mobile_settings \
             WHERE slug = ? AND type IS NOT NULL AND type != '' AND deleted_at IS NULL LIMIT 1",
        )
        .bind(normalized)
        .fetch_optional(&state.pool)
        .await?;

        if let Some((Some(t), val)) = row {
            if matches!(t.as_str(), "movie" | "tvshow" | "video" | "channel") {
                base_type = Some(match t.as_str() {
                    "movie" => "movie",
                    "tvshow" => "tvshow",
                    "video" => "video",
                    _ => "channel",
                });
                if let Some(raw) = val {
                    if let Ok(parsed) = serde_json::from_str::<Vec<Value>>(&raw) {
                        custom_ids = parsed
                            .into_iter()
                            .filter_map(|v| v.as_u64().or_else(|| v.as_str()?.parse::<u64>().ok()))
                            .collect();
                    }
                }
                if custom_ids.is_empty() {
                    return Ok(ok_response("Content list", json!([])));
                }
            }
        }
    }

    let Some(btype) = base_type else {
        return Err(ApiError::BadRequest("Invalid content type."));
    };

    let (auth, profile_id, child_only, user_plan_id, _, purchased) =
        resolve_user_context(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    if btype == "video" {
        let mut qb = QueryBuilder::<MySql>::new(
            "SELECT v.id, v.name, v.name_bn, v.slug, v.description, v.description_bn, \
                    v.access, v.plan_id, p.level AS plan_level, v.duration, \
                    CAST(v.release_date AS CHAR) AS release_date, v.poster_url, v.poster_tv_url, \
                    v.trailer_url_type, v.trailer_url, v.video_upload_type, v.video_url_input, \
                    CAST(v.IMDb_rating AS CHAR) AS imdb_rating, v.is_restricted \
             FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
             WHERE v.deleted_at IS NULL AND v.status = 1",
        );
        if child_only {
            qb.push(" AND v.is_restricted = 0");
        } else if let Some(r) = q.is_restricted {
            qb.push(" AND v.is_restricted = ").push_bind(r);
        }
        if !custom_ids.is_empty() {
            qb.push(" AND v.id IN (");
            let mut sep = qb.separated(", ");
            for id in &custom_ids {
                sep.push_bind(*id);
            }
            sep.push_unseparated(")");
        }
        qb.push(" ORDER BY v.id DESC LIMIT ")
            .push_bind(per_page)
            .push(" OFFSET ")
            .push_bind(offset);

        let rows: Vec<VideoRow> = qb
            .build_query_as::<VideoRow>()
            .fetch_all(&state.pool)
            .await?;
        let data: Vec<Value> = rows
            .into_iter()
            .map(|r| {
                let (has_access, req_level) = compute_access(
                    r.access.as_deref(),
                    r.plan_id,
                    r.id,
                    "video",
                    user_plan_id,
                    &purchased,
                );
                let poster = if device_type == "tv" {
                    storage_url(r.poster_tv_url.as_deref(), "image", "video")
                } else {
                    storage_url(r.poster_url.as_deref(), "image", "video")
                };
                json!({
                    "id": r.id,
                    "poster_image": poster,
                    "details": {
                        "name": r.name,
                        "name_bn": r.name_bn,
                        "type": "video",
                        "access": r.access,
                        "imdb_rating": r.imdb_rating,
                        "duration": r.duration,
                        "release_date": r.release_date,
                        "is_device_supported": 1,
                        "has_content_access": has_access,
                        "required_plan_level": req_level,
                    }
                })
            })
            .collect();
        return Ok(ok_response("Content list", json!(data)));
    }

    let mut qb = QueryBuilder::<MySql>::new(format!(
        "{ENT_SELECT} WHERE e.deleted_at IS NULL AND e.status = 1 AND e.type = "
    ));
    qb.push_bind(btype);
    if btype == "tvshow" {
        qb.push(
            " AND EXISTS (SELECT 1 FROM seasons s WHERE s.entertainment_id = e.id AND s.status = 1 AND s.deleted_at IS NULL \
              AND EXISTS (SELECT 1 FROM episodes ep WHERE ep.season_id = s.id AND ep.status = 1 AND ep.deleted_at IS NULL))",
        );
    }
    if child_only {
        qb.push(" AND e.is_restricted = 0");
    } else if let Some(r) = q.is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    if !custom_ids.is_empty() {
        qb.push(" AND e.id IN (");
        let mut sep = qb.separated(", ");
        for id in &custom_ids {
            sep.push_bind(*id);
        }
        sep.push_unseparated(")");
    }
    match normalized {
        "top-rated-movies" => {
            qb.push(" ORDER BY CAST(e.IMDb_rating AS DECIMAL(4,2)) DESC, e.id DESC")
        }
        _ => qb.push(" ORDER BY e.id DESC"),
    };
    qb.push(" LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<EntRow> = qb.build_query_as::<EntRow>().fetch_all(&state.pool).await?;
    let ids: Vec<u64> = rows.iter().map(|r| r.id).collect();
    let watchlist_set = match (auth, profile_id) {
        (Some(u), Some(pid)) => {
            load_watchlist_set(&state.pool, u.id, pid, &ids, Some(btype)).await?
        }
        _ => HashSet::new(),
    };

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let (has_access, req_level) = compute_access(
                r.movie_access.as_deref(),
                r.plan_id,
                r.id,
                btype,
                user_plan_id,
                &purchased,
            );
            let poster = if device_type == "tv" {
                storage_url(r.poster_tv_url.as_deref(), "image", btype)
            } else {
                storage_url(r.poster_url.as_deref(), "image", btype)
            };
            json!({
                "id": r.id,
                "poster_image": poster,
                "details": {
                    "name": r.name,
                    "name_bn": r.name_bn,
                    "type": btype,
                    "access": r.movie_access,
                    "imdb_rating": r.imdb_rating,
                    "release_date": r.release_date,
                    "is_restricted": r.is_restricted,
                    "is_watch_list": watchlist_set.contains(&r.id),
                    "is_device_supported": 1,
                    "has_content_access": has_access,
                    "required_plan_level": req_level,
                }
            })
        })
        .collect();

    Ok(ok_response("Content list", json!(data)))
}

async fn episode_list_impl(
    state: &AppState,
    headers: &HeaderMap,
    q: &EpisodeListQuery,
    v3: bool,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, _, user_plan_id, _, purchased) =
        resolve_user_context(&state.pool, headers, state, q.profile_id).await?;
    let device_type = detect_device_type(headers);
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT ep.id, ep.entertainment_id, ep.season_id, CAST(ep.episode_number AS CHAR) AS episode_number, \
                ep.name, ep.name_bn, ep.slug, ep.description, ep.description_bn, ep.access, \
                ep.plan_id, p.level AS plan_level, ep.duration, CAST(ep.release_date AS CHAR) AS release_date, \
                ep.poster_url, ep.poster_tv_url, ep.trailer_url_type, ep.trailer_url, \
                ep.video_upload_type, ep.video_url_input, CAST(ep.IMDb_rating AS CHAR) AS imdb_rating, ep.is_restricted \
         FROM episodes ep \
         LEFT JOIN plan p ON p.id = ep.plan_id \
         WHERE ep.deleted_at IS NULL AND ep.status = 1",
    );

    if let Some(tid) = q.tvshow_id {
        qb.push(" AND ep.entertainment_id = ").push_bind(tid);
    }
    if let Some(sid) = q.season_id {
        qb.push(" AND ep.season_id = ").push_bind(sid);
    }
    if let Some(ref s) = q.search {
        let trimmed = s.trim();
        if !trimmed.is_empty() {
            qb.push(" AND ep.name LIKE ")
                .push_bind(format!("%{trimmed}%"));
        }
    }

    if q.season_id.is_some() {
        qb.push(" ORDER BY CAST(ep.episode_number AS UNSIGNED) ASC, ep.id ASC");
    } else {
        qb.push(" ORDER BY ep.id ASC");
    }
    qb.push(" LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<EpisodeRow> = qb
        .build_query_as::<EpisodeRow>()
        .fetch_all(&state.pool)
        .await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|ep| {
            let (has_access, req_level) = compute_access(
                ep.access.as_deref(),
                ep.plan_id,
                ep.id,
                "episode",
                user_plan_id,
                &purchased,
            );
            let poster = if v3 && device_type == "tv" {
                storage_url(ep.poster_tv_url.as_deref(), "image", "episode")
            } else {
                storage_url(ep.poster_url.as_deref(), "image", "episode")
            };
            json!({
                "id": ep.id,
                "entertainment_id": ep.entertainment_id,
                "season_id": ep.season_id,
                "episode_number": ep.episode_number,
                "name": ep.name,
                "name_bn": ep.name_bn,
                "slug": ep.slug,
                "description": ep.description,
                "access": ep.access,
                "plan_id": ep.plan_id,
                "plan_level": ep.plan_level,
                "duration": ep.duration,
                "release_date": ep.release_date,
                "poster_image": poster,
                "imdb_rating": ep.imdb_rating,
                "is_restricted": ep.is_restricted,
                "is_device_supported": 1,
                "has_content_access": has_access,
                "required_plan_level": req_level,
            })
        })
        .collect();

    Ok(ok_response("Episode list", json!(data)))
}

async fn episode_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EpisodeListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    episode_list_impl(&state, &headers, &q, false).await
}

async fn episode_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EpisodeListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    episode_list_impl(&state, &headers, &q, true).await
}

async fn load_entertainment_details(
    state: &AppState,
    headers: &HeaderMap,
    id: u64,
    expected_type: Option<&str>,
    profile_id_param: Option<u64>,
) -> Result<Value, ApiError> {
    let (auth, profile_id, child_only, user_plan_id, _, purchased) =
        resolve_user_context(&state.pool, headers, state, profile_id_param).await?;
    let device_type = detect_device_type(headers);

    let sql = format!("{ENT_SELECT} WHERE e.id = ? AND e.deleted_at IS NULL LIMIT 1");
    let ent: EntRow = sqlx::query_as(&sql)
        .bind(id)
        .fetch_optional(&state.pool)
        .await?
        .ok_or(ApiError::NotFound)?;

    if child_only && ent.is_restricted.unwrap_or(0) == 1 {
        return Err(ApiError::Forbidden);
    }
    if let Some(exp) = expected_type {
        if ent.content_type.as_deref() != Some(exp) {
            return Err(ApiError::NotFound);
        }
    }

    let ctype = ent.content_type.as_deref().unwrap_or("movie");
    let genres_map = load_genres_map(&state.pool, &[ent.id]).await?;
    let genres = genres_map.get(&ent.id).cloned().unwrap_or_default();

    let is_watch_list = match (auth.as_ref(), profile_id) {
        (Some(u), Some(pid)) => load_watchlist_set(&state.pool, u.id, pid, &[ent.id], Some(ctype))
            .await?
            .contains(&ent.id),
        _ => false,
    };

    let (has_access, req_level) = compute_access(
        ent.movie_access.as_deref(),
        ent.plan_id,
        ent.id,
        ctype,
        user_plan_id,
        &purchased,
    );

    let qualities: Vec<StreamQualityRow> = sqlx::query_as(
        "SELECT id, type AS url_type, url, quality FROM entertainment_stream_content_mappings \
         WHERE entertainment_id = ? AND deleted_at IS NULL",
    )
    .bind(ent.id)
    .fetch_all(&state.pool)
    .await?;

    let mut video_qualities: Vec<Value> = if has_access == 1 {
        qualities
            .into_iter()
            .map(|q| json!({ "id": q.id, "url_type": q.url_type, "url": q.url, "quality": q.quality }))
            .collect()
    } else {
        Vec::new()
    };
    if has_access == 1 && video_qualities.is_empty() && ent.video_url_input.is_some() {
        let url = if ent.video_upload_type.as_deref() == Some("Local") {
            storage_url(ent.video_url_input.as_deref(), "video", ctype)
        } else {
            ent.video_url_input.clone()
        };
        video_qualities.push(json!({
            "quality": "default_quality",
            "url_type": ent.video_upload_type,
            "url": url,
        }));
    }

    let seasons: Vec<SeasonRow> = if ctype == "tvshow" {
        sqlx::query_as(
            "SELECT s.id, s.name, s.name_bn, \
                    (SELECT COUNT(*) FROM episodes ep WHERE ep.season_id = s.id AND ep.deleted_at IS NULL AND ep.status = 1) AS total_episode \
             FROM seasons s WHERE s.entertainment_id = ? AND s.deleted_at IS NULL AND s.status = 1 ORDER BY s.id ASC",
        )
        .bind(ent.id)
        .fetch_all(&state.pool)
        .await?
    } else {
        Vec::new()
    };

    let poster = if device_type == "tv" {
        storage_url(ent.poster_tv_url.as_deref(), "image", ctype)
    } else {
        storage_url(ent.poster_url.as_deref(), "image", ctype)
    };

    Ok(json!({
        "id": ent.id,
        "name": ent.name,
        "name_bn": ent.name_bn,
        "slug": ent.slug,
        "description": ent.description,
        "description_bn": ent.description_bn,
        "type": ctype,
        "movie_access": ent.movie_access,
        "plan_id": ent.plan_id,
        "plan_level": ent.plan_level.unwrap_or(0),
        "imdb_rating": ent.imdb_rating,
        "content_rating": ent.content_rating,
        "language": ent.language,
        "duration": ent.duration,
        "release_date": ent.release_date,
        "poster_image": poster,
        "thumbnail_image": storage_url(ent.thumbnail_url.as_deref().or(ent.poster_url.as_deref()), "image", ctype),
        "trailer_url_type": ent.trailer_url_type,
        "trailer_url": ent.trailer_url,
        "is_watch_list": is_watch_list,
        "is_restricted": ent.is_restricted,
        "is_device_supported": 1,
        "has_content_access": has_access,
        "required_plan_level": req_level,
        "genres": genres,
        "video_qualities": video_qualities,
        "seasons": seasons.into_iter().map(|s| json!({
            "id": s.id,
            "name": s.name,
            "name_bn": s.name_bn,
            "season_id": s.id,
            "total_episode": s.total_episode,
        })).collect::<Vec<_>>(),
    }))
}

async fn movie_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let id = q
        .movie_id
        .or(q.id)
        .ok_or(ApiError::BadRequest("movie_id is required"))?;
    let data =
        load_entertainment_details(&state, &headers, id, Some("movie"), q.profile_id).await?;
    Ok(ok_response("Movie details", data))
}

async fn movie_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    movie_details(State(state), headers, Query(q)).await
}

async fn tvshow_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let id = q
        .tvshow_id
        .or(q.id)
        .ok_or(ApiError::BadRequest("tvshow_id is required"))?;
    let data =
        load_entertainment_details(&state, &headers, id, Some("tvshow"), q.profile_id).await?;
    Ok(ok_response("TV show details", data))
}

async fn tvshow_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    tvshow_details(State(state), headers, Query(q)).await
}

async fn episode_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let id = q
        .episode_id
        .or(q.id)
        .ok_or(ApiError::BadRequest("episode_id is required"))?;
    let (_, _, child_only, user_plan_id, _, purchased) =
        resolve_user_context(&state.pool, &headers, &state, q.profile_id).await?;

    let ep: EpisodeRow = sqlx::query_as(
        "SELECT ep.id, ep.entertainment_id, ep.season_id, CAST(ep.episode_number AS CHAR) AS episode_number, \
                ep.name, ep.name_bn, ep.slug, ep.description, ep.description_bn, ep.access, \
                ep.plan_id, p.level AS plan_level, ep.duration, CAST(ep.release_date AS CHAR) AS release_date, \
                ep.poster_url, ep.poster_tv_url, ep.trailer_url_type, ep.trailer_url, \
                ep.video_upload_type, ep.video_url_input, CAST(ep.IMDb_rating AS CHAR) AS imdb_rating, ep.is_restricted \
         FROM episodes ep LEFT JOIN plan p ON p.id = ep.plan_id \
         WHERE ep.id = ? AND ep.deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    if child_only && ep.is_restricted.unwrap_or(0) == 1 {
        return Err(ApiError::Forbidden);
    }

    let (has_access, req_level) = compute_access(
        ep.access.as_deref(),
        ep.plan_id,
        ep.id,
        "episode",
        user_plan_id,
        &purchased,
    );

    let qualities: Vec<StreamQualityRow> = sqlx::query_as(
        "SELECT id, type AS url_type, url, quality FROM episode_stream_content_mappings \
         WHERE episode_id = ? AND deleted_at IS NULL",
    )
    .bind(ep.id)
    .fetch_all(&state.pool)
    .await?;

    let video_qualities: Vec<Value> = if has_access == 1 {
        qualities
            .into_iter()
            .map(|q| json!({ "id": q.id, "url_type": q.url_type, "url": q.url, "quality": q.quality }))
            .collect()
    } else {
        Vec::new()
    };

    let genres_map = load_genres_map(&state.pool, &[ep.entertainment_id]).await?;
    Ok(ok_response(
        "Episode details",
        json!({
            "id": ep.id,
            "entertainment_id": ep.entertainment_id,
            "season_id": ep.season_id,
            "episode_number": ep.episode_number,
            "name": ep.name,
            "name_bn": ep.name_bn,
            "slug": ep.slug,
            "description": ep.description,
            "access": ep.access,
            "plan_id": ep.plan_id,
            "plan_level": ep.plan_level.unwrap_or(0),
            "duration": ep.duration,
            "release_date": ep.release_date,
            "poster_image": storage_url(ep.poster_url.as_deref(), "image", "episode"),
            "imdb_rating": ep.imdb_rating,
            "is_device_supported": 1,
            "has_content_access": has_access,
            "required_plan_level": req_level,
            "genre_data": genres_map.get(&ep.entertainment_id).cloned().unwrap_or_default(),
            "video_qualities": video_qualities,
        }),
    ))
}

async fn episode_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    episode_details(State(state), headers, Query(q)).await
}

async fn content_details_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let id = q.id.ok_or(ApiError::BadRequest("id is required"))?;
    let ctype = q
        .content_type
        .as_deref()
        .ok_or(ApiError::BadRequest("type is required"))?;

    match ctype {
        "movie" | "tvshow" => {
            let data =
                load_entertainment_details(&state, &headers, id, Some(ctype), q.profile_id).await?;
            Ok(ok_response("Content details", json!({ "details": data })))
        }
        "episode" => {
            let (_, Json(val)) = episode_details(
                State(state),
                headers,
                Query(DetailsQuery {
                    id: Some(id),
                    movie_id: None,
                    tvshow_id: None,
                    episode_id: Some(id),
                    content_type: Some("episode".to_owned()),
                    profile_id: q.profile_id,
                    device_id: q.device_id,
                }),
            )
            .await?;
            Ok(ok_response(
                "Content details",
                json!({ "details": val.get("data").cloned().unwrap_or(Value::Null) }),
            ))
        }
        "video" => {
            let (_, _, child_only, user_plan_id, _, purchased) =
                resolve_user_context(&state.pool, &headers, &state, q.profile_id).await?;
            let vid: VideoRow = sqlx::query_as(
                "SELECT v.id, v.name, v.name_bn, v.slug, v.description, v.description_bn, \
                        v.access, v.plan_id, p.level AS plan_level, v.duration, \
                        CAST(v.release_date AS CHAR) AS release_date, v.poster_url, v.poster_tv_url, \
                        v.trailer_url_type, v.trailer_url, v.video_upload_type, v.video_url_input, \
                        CAST(v.IMDb_rating AS CHAR) AS imdb_rating, v.is_restricted \
                 FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
                 WHERE v.id = ? AND v.deleted_at IS NULL LIMIT 1",
            )
            .bind(id)
            .fetch_optional(&state.pool)
            .await?
            .ok_or(ApiError::NotFound)?;

            if child_only && vid.is_restricted.unwrap_or(0) == 1 {
                return Err(ApiError::Forbidden);
            }
            let (has_access, req_level) = compute_access(
                vid.access.as_deref(),
                vid.plan_id,
                vid.id,
                "video",
                user_plan_id,
                &purchased,
            );
            Ok(ok_response(
                "Content details",
                json!({
                    "details": {
                        "id": vid.id,
                        "name": vid.name,
                        "name_bn": vid.name_bn,
                        "slug": vid.slug,
                        "description": vid.description,
                        "type": "video",
                        "access": vid.access,
                        "plan_id": vid.plan_id,
                        "plan_level": vid.plan_level.unwrap_or(0),
                        "duration": vid.duration,
                        "release_date": vid.release_date,
                        "poster_image": storage_url(vid.poster_url.as_deref(), "image", "video"),
                        "imdb_rating": vid.imdb_rating,
                        "is_device_supported": 1,
                        "has_content_access": has_access,
                        "required_plan_level": req_level,
                    }
                }),
            ))
        }
        _ => Err(ApiError::BadRequest("Invalid content type.")),
    }
}

async fn coming_soon(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, child_only, _, _, _) =
        resolve_user_context(&state.pool, &headers, &state, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);
    let ctype = q.content_type.as_deref().unwrap_or("all");

    let mut items: Vec<Value> = Vec::new();
    if matches!(ctype, "all" | "movie" | "tvshow") {
        let mut qb = QueryBuilder::<MySql>::new(format!(
            "{ENT_SELECT} WHERE e.deleted_at IS NULL AND e.status = 1 AND e.release_date > CURRENT_DATE()"
        ));
        if ctype == "all" {
            qb.push(" AND e.type IN ('movie', 'tvshow')");
        } else {
            qb.push(" AND e.type = ").push_bind(ctype);
        }
        if child_only {
            qb.push(" AND e.is_restricted = 0");
        } else if let Some(r) = q.is_restricted {
            qb.push(" AND e.is_restricted = ").push_bind(r);
        }
        qb.push(" ORDER BY e.release_date ASC LIMIT ")
            .push_bind(per_page)
            .push(" OFFSET ")
            .push_bind(offset);

        let rows: Vec<EntRow> = qb.build_query_as::<EntRow>().fetch_all(&state.pool).await?;
        for r in rows {
            let t = r.content_type.as_deref().unwrap_or("movie");
            items.push(json!({
                "id": r.id,
                "name": r.name,
                "slug": r.slug,
                "description": r.description,
                "type": t,
                "release_date": r.release_date,
                "poster_image": storage_url(r.poster_url.as_deref(), "image", t),
                "trailer_url_type": r.trailer_url_type,
                "trailer_url": r.trailer_url,
            }));
        }
    }

    if matches!(ctype, "all" | "video") {
        let mut qb = QueryBuilder::<MySql>::new(
            "SELECT id, name, name_bn, slug, description, description_bn, access, plan_id, \
                    CAST(NULL AS SIGNED) AS plan_level, duration, CAST(release_date AS CHAR) AS release_date, \
                    poster_url, poster_tv_url, trailer_url_type, trailer_url, video_upload_type, \
                    video_url_input, CAST(IMDb_rating AS CHAR) AS imdb_rating, is_restricted \
             FROM videos WHERE deleted_at IS NULL AND status = 1 AND release_date > CURRENT_DATE()",
        );
        if child_only {
            qb.push(" AND is_restricted = 0");
        } else if let Some(r) = q.is_restricted {
            qb.push(" AND is_restricted = ").push_bind(r);
        }
        qb.push(" ORDER BY release_date ASC LIMIT ")
            .push_bind(per_page)
            .push(" OFFSET ")
            .push_bind(offset);

        let rows: Vec<VideoRow> = qb
            .build_query_as::<VideoRow>()
            .fetch_all(&state.pool)
            .await?;
        for r in rows {
            items.push(json!({
                "id": r.id,
                "name": r.name,
                "slug": r.slug,
                "description": r.description,
                "type": "video",
                "release_date": r.release_date,
                "poster_image": storage_url(r.poster_url.as_deref(), "image", "video"),
                "trailer_url_type": r.trailer_url_type,
                "trailer_url": r.trailer_url,
            }));
        }
    }

    Ok(ok_response("Coming soon list", json!(items)))
}

async fn genre_content_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (auth, profile_id, child_only, _, user_plan_level, purchased) =
        resolve_user_context(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let mut qb = QueryBuilder::<MySql>::new(format!(
        "{ENT_SELECT} WHERE e.deleted_at IS NULL AND e.status = 1 \
         AND (e.release_date IS NULL OR e.release_date <= CURRENT_DATE())"
    ));

    if let Some(ref ct) = q.content_type {
        if !ct.is_empty() && ct != "all" {
            qb.push(" AND e.type = ").push_bind(ct);
        }
    }
    if let Some(ref gid) = q.genre_id {
        if !gid.is_empty() {
            qb.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_gener_mapping WHERE genre_id = ")
                .push_bind(gid)
                .push(")");
        }
    }
    if let Some(ref aid) = q.actor_id {
        if !aid.is_empty() {
            qb.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_talent_mapping WHERE talent_id = ")
                .push_bind(aid)
                .push(")");
        }
    }
    if let Some(ref did) = q.director_id {
        if !did.is_empty() {
            qb.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_talent_mapping WHERE talent_id = ")
                .push_bind(did)
                .push(")");
        }
    }
    if let Some(ref lang) = q.language {
        if !lang.is_empty() {
            qb.push(" AND e.language = ").push_bind(lang);
        }
    }
    if let Some(ref acc) = q.access {
        if !acc.is_empty() {
            qb.push(" AND e.movie_access = ").push_bind(acc);
        }
    }
    if child_only {
        qb.push(" AND e.is_restricted = 0");
    } else if let Some(r) = q.is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    if let Some(ref s) = q.search {
        let trimmed = s.trim();
        if !trimmed.is_empty() {
            qb.push(" AND e.name LIKE ")
                .push_bind(format!("%{trimmed}%"));
        }
    }
    qb.push(" ORDER BY e.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<EntRow> = qb.build_query_as::<EntRow>().fetch_all(&state.pool).await?;
    let ids: Vec<u64> = rows.iter().map(|r| r.id).collect();
    let genres_map = load_genres_map(&state.pool, &ids).await?;
    let watchlist_set = match (auth, profile_id) {
        (Some(u), Some(pid)) => load_watchlist_set(&state.pool, u.id, pid, &ids, None).await?,
        _ => HashSet::new(),
    };

    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            format_ent_v3(
                r,
                &device_type,
                user_plan_level,
                &purchased,
                &genres_map,
                &watchlist_set,
            )
        })
        .collect();

    Ok(ok_response("Content list", json!(data)))
}

async fn tvshow_plan_level(
    State(state): State<AppState>,
    Path(tvshow_id): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let level: Option<Option<i64>> = sqlx::query_scalar(
        "SELECT p.level FROM entertainments e \
         LEFT JOIN plan p ON p.id = e.plan_id \
         WHERE e.id = ? AND e.deleted_at IS NULL LIMIT 1",
    )
    .bind(tvshow_id)
    .fetch_optional(&state.pool)
    .await?;

    Ok((StatusCode::OK, Json(json!({ "level": level.flatten() }))))
}
