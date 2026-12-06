use std::collections::{HashMap, HashSet};

use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::{delete, get, post, put},
    Json, Router,
};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::{FromRow, MySql, MySqlPool, QueryBuilder};

use crate::{
    shared::{
        authenticate, authenticate_optional, ok_response, pagination_bounds, storage_url, AuthUser,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/watch-list", get(watch_list))
        .route("/api/v3/watch-list", get(watch_list_v3))
        .route("/api/save-watchlist", post(save_watchlist))
        .route("/api/delete-watchlist", post(delete_watchlist))
        .route(
            "/api/watch-list/{entertainment_id}",
            delete(remove_watchlist),
        )
        .route("/api/continuewatch-list", get(continuewatch_list))
        .route("/api/v3/continuewatch-list", get(continuewatch_list_v3))
        .route("/api/save-continuewatch", post(save_continuewatch))
        .route("/api/delete-continuewatch", post(delete_continuewatch))
        .route("/api/get-rating", get(get_rating))
        .route("/api/save-rating", post(save_rating))
        .route("/api/delete-rating", post(delete_rating))
        .route("/api/update-rating", put(update_rating))
        .route("/api/save-likes", post(save_likes))
        .route("/api/save-reminder", post(save_reminder))
        .route("/api/delete-reminder", post(delete_reminder))
        .route(
            "/api/save-entertainment-views",
            post(save_entertainment_views),
        )
        .route("/api/search-list", get(search_list))
        .route("/api/v3/search-list", get(search_history_list_v3))
        .route("/api/v3/popular-search-list", get(popular_search_list_v3))
        .route("/api/v3/get-search", get(get_search_v3))
        .route("/api/v3/get-search-data", get(get_search_data_v3))
        .route("/api/save-search", post(save_search))
        .route("/api/delete-search", get(delete_search))
        .route("/api/gallery-list", get(gallery_list))
}

#[derive(Debug, Deserialize)]
pub struct WatchlistQuery {
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveWatchlistPayload {
    pub entertainment_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub entertainment_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DeleteIdsPayload {
    pub id: Option<Value>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub entertainment_type: Option<String>,
    pub episode_id: Option<u64>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct RemoveWatchlistQuery {
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveContinueWatchPayload {
    pub entertainment_id: Option<u64>,
    pub entertainment_type: Option<String>,
    pub episode_id: Option<u64>,
    pub watched_time: Option<String>,
    pub total_watched_time: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct RatingListQuery {
    pub entertainment_id: Option<u64>,
    pub movie_id: Option<u64>,
    pub sort: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveRatingPayload {
    pub entertainment_id: Option<u64>,
    pub rating: Option<f64>,
    pub review: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct UpdateRatingPayload {
    pub id: Option<u64>,
    pub rating: Option<f64>,
    pub review: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct DeleteIdPayload {
    pub id: Option<Value>,
}

#[derive(Debug, Deserialize)]
pub struct SaveLikesPayload {
    pub entertainment_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub is_like: Option<i8>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveReminderPayload {
    pub entertainment_id: Option<u64>,
    pub release_date: Option<String>,
    pub is_remind: Option<i8>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveViewPayload {
    pub entertainment_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SearchListQuery {
    pub search: Option<String>,
    pub search_type: Option<String>,
    pub genre_id: Option<String>,
    pub actor_id: Option<String>,
    pub director_id: Option<String>,
    pub language: Option<String>,
    pub access: Option<String>,
    pub is_restricted: Option<i8>,
    pub profile_id: Option<u64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveSearchPayload {
    pub search_query: Option<String>,
    pub search_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DeleteSearchQuery {
    pub id: Option<u64>,
    #[serde(rename = "type")]
    pub action_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, FromRow)]
struct WatchlistRow {
    id: u64,
    entertainment_id: u64,
    user_id: u64,
    profile_id: Option<u64>,
    content_type: Option<String>,
    ent_name: Option<String>,
    ent_name_bn: Option<String>,
    ent_slug: Option<String>,
    ent_desc: Option<String>,
    ent_desc_bn: Option<String>,
    ent_poster: Option<String>,
    ent_poster_tv: Option<String>,
    ent_access: Option<String>,
    ent_plan_id: Option<u64>,
    ent_plan_level: Option<i64>,
    ent_imdb: Option<String>,
    ent_duration: Option<String>,
    ent_release_date: Option<String>,
    ent_trailer_type: Option<String>,
    ent_trailer_url: Option<String>,
    vid_name: Option<String>,
    vid_name_bn: Option<String>,
    vid_slug: Option<String>,
    vid_desc: Option<String>,
    vid_desc_bn: Option<String>,
    vid_poster: Option<String>,
    vid_poster_tv: Option<String>,
    vid_access: Option<String>,
    vid_plan_id: Option<u64>,
    vid_plan_level: Option<i64>,
    vid_imdb: Option<String>,
    vid_duration: Option<String>,
    vid_release_date: Option<String>,
    vid_trailer_type: Option<String>,
    vid_trailer_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct ContinueWatchRow {
    id: u64,
    entertainment_id: u64,
    user_id: u64,
    profile_id: Option<u64>,
    entertainment_type: Option<String>,
    episode_id: Option<u64>,
    watched_time: Option<String>,
    total_watched_time: Option<String>,
    ent_name: Option<String>,
    ent_slug: Option<String>,
    ent_desc: Option<String>,
    ent_poster: Option<String>,
    ent_thumb: Option<String>,
    ep_name: Option<String>,
    ep_poster: Option<String>,
    ep_season_id: Option<u64>,
    season_name: Option<String>,
    vid_name: Option<String>,
    vid_slug: Option<String>,
    vid_desc: Option<String>,
    vid_poster: Option<String>,
    vid_thumb: Option<String>,
}

#[derive(Debug, FromRow)]
struct ReviewRow {
    id: u64,
    entertainment_id: u64,
    user_id: u64,
    rating: Option<f64>,
    review: Option<String>,
    created_at: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
    user_avatar: Option<String>,
}

#[derive(Debug, FromRow)]
struct SearchHistoryRow {
    id: u64,
    user_id: u64,
    profile_id: Option<u64>,
    search_query: Option<String>,
    search_id: Option<u64>,
    content_type: Option<String>,
}

#[derive(Debug, FromRow)]
struct PopularSearchRow {
    search_id: u64,
    content_type: Option<String>,
    search_query: Option<String>,
    total: i64,
    ent_name: Option<String>,
    ent_slug: Option<String>,
    ep_name: Option<String>,
    vid_name: Option<String>,
    vid_slug: Option<String>,
}

#[derive(Debug, FromRow)]
struct EntertainmentSearchRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    content_type: Option<String>,
    movie_access: Option<String>,
    plan_id: Option<u64>,
    plan_level: Option<i64>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    blurhash: Option<String>,
    is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
struct VideoSearchRow {
    id: u64,
    name: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    access: Option<String>,
    plan_id: Option<u64>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct ChannelSearchRow {
    id: u64,
    name: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    access: Option<String>,
    plan_id: Option<u64>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    category_name: Option<String>,
}

async fn resolve_active_profile(
    pool: &MySqlPool,
    user: &AuthUser,
    requested_profile_id: Option<u64>,
) -> Result<u64, ApiError> {
    let active: Option<Option<u64>> = sqlx::query_scalar(
        "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? LIMIT 1",
    )
    .bind(user.id)
    .bind(user.token_id)
    .fetch_optional(pool)
    .await?;

    let active_id = active.flatten().ok_or(ApiError::Forbidden)?;
    if let Some(req_id) = requested_profile_id {
        if req_id != active_id {
            return Err(ApiError::Forbidden);
        }
    }
    Ok(active_id)
}

async fn is_child_profile(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
) -> Result<bool, ApiError> {
    let flag: Option<Option<i8>> = sqlx::query_scalar(
        "SELECT is_child_profile FROM user_multi_profiles WHERE id = ? AND user_id = ? LIMIT 1",
    )
    .bind(profile_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(flag.flatten().unwrap_or(0) != 0)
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

fn parse_id_list(raw: Option<&Value>) -> Vec<u64> {
    let Some(val) = raw else {
        return Vec::new();
    };
    match val {
        Value::Number(n) => n.as_u64().into_iter().collect(),
        Value::String(s) => s
            .split(',')
            .filter_map(|part| part.trim().parse::<u64>().ok())
            .collect(),
        Value::Array(arr) => arr
            .iter()
            .filter_map(|item| match item {
                Value::Number(n) => n.as_u64(),
                Value::String(s) => s.trim().parse::<u64>().ok(),
                _ => None,
            })
            .collect(),
        _ => Vec::new(),
    }
}

async fn user_plan_and_purchases(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<(u64, HashMap<String, HashSet<u64>>), ApiError> {
    let plan_id: Option<u64> = sqlx::query_scalar(
        "SELECT plan_id FROM subscriptions WHERE user_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;

    let rows: Vec<(u64, Option<String>)> = sqlx::query_as(
        "SELECT movie_id, type FROM pay_per_views \
         WHERE user_id = ? AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;

    let mut purchased: HashMap<String, HashSet<u64>> = HashMap::new();
    for (mid, t) in rows {
        if let Some(t) = t {
            purchased.entry(t).or_default().insert(mid);
        }
    }

    Ok((plan_id.unwrap_or(0), purchased))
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
                .is_some_and(|set| set.contains(&content_id));
            (if has { 1 } else { 0 }, 0)
        }
        _ => (0, 0),
    }
}

async fn query_watchlist_rows(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    content_type: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<WatchlistRow>, ApiError> {
    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT w.id, w.entertainment_id, w.user_id, w.profile_id, w.type AS content_type, \
                e.name AS ent_name, e.name_bn AS ent_name_bn, e.slug AS ent_slug, \
                e.description AS ent_desc, e.description_bn AS ent_desc_bn, \
                e.poster_url AS ent_poster, e.poster_tv_url AS ent_poster_tv, \
                e.movie_access AS ent_access, e.plan_id AS ent_plan_id, ep.level AS ent_plan_level, \
                CAST(e.IMDb_rating AS CHAR) AS ent_imdb, e.duration AS ent_duration, \
                CAST(e.release_date AS CHAR) AS ent_release_date, \
                e.trailer_url_type AS ent_trailer_type, e.trailer_url AS ent_trailer_url, \
                v.name AS vid_name, v.name_bn AS vid_name_bn, v.slug AS vid_slug, \
                v.description AS vid_desc, v.description_bn AS vid_desc_bn, \
                v.poster_url AS vid_poster, v.poster_tv_url AS vid_poster_tv, \
                v.access AS vid_access, v.plan_id AS vid_plan_id, vp.level AS vid_plan_level, \
                CAST(v.IMDb_rating AS CHAR) AS vid_imdb, v.duration AS vid_duration, \
                CAST(v.release_date AS CHAR) AS vid_release_date, \
                v.trailer_url_type AS vid_trailer_type, v.trailer_url AS vid_trailer_url \
         FROM watchlists w \
         LEFT JOIN entertainments e ON w.type IN ('movie', 'tvshow') AND e.id = w.entertainment_id AND e.status = 1 AND e.deleted_at IS NULL \
         LEFT JOIN plan ep ON ep.id = e.plan_id \
         LEFT JOIN videos v ON w.type = 'video' AND v.id = w.entertainment_id AND v.status = 1 AND v.deleted_at IS NULL \
         LEFT JOIN plan vp ON vp.id = v.plan_id \
         WHERE w.deleted_at IS NULL AND w.user_id = ",
    );
    qb.push_bind(user_id);
    qb.push(" AND w.profile_id = ").push_bind(profile_id);

    match content_type {
        Some("movie") => {
            qb.push(" AND w.type = 'movie' AND e.id IS NOT NULL");
        }
        Some("tvshow") => {
            qb.push(" AND w.type = 'tvshow' AND e.id IS NOT NULL");
        }
        Some("video") => {
            qb.push(" AND w.type = 'video' AND v.id IS NOT NULL");
        }
        _ => {
            qb.push(" AND ((w.type IN ('movie', 'tvshow') AND e.id IS NOT NULL) OR (w.type = 'video' AND v.id IS NOT NULL))");
        }
    }

    qb.push(" ORDER BY w.updated_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    Ok(qb.build_query_as::<WatchlistRow>().fetch_all(pool).await?)
}

async fn watch_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = query_watchlist_rows(
        &state.pool,
        user.id,
        profile_id,
        q.content_type.as_deref(),
        per_page,
        offset,
    )
    .await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let ctype = r.content_type.as_deref().unwrap_or("movie");
            let (
                name,
                slug,
                desc,
                poster,
                poster_tv,
                access,
                plan_id,
                plan_level,
                imdb,
                duration,
                release_date,
                trailer_type,
                trailer_url,
            ) = if ctype == "video" {
                (
                    r.vid_name,
                    r.vid_slug,
                    r.vid_desc,
                    storage_url(r.vid_poster.as_deref(), "image", "video"),
                    storage_url(r.vid_poster_tv.as_deref(), "image", "video"),
                    r.vid_access,
                    r.vid_plan_id,
                    r.vid_plan_level,
                    r.vid_imdb,
                    r.vid_duration,
                    r.vid_release_date,
                    r.vid_trailer_type,
                    r.vid_trailer_url,
                )
            } else {
                (
                    r.ent_name,
                    r.ent_slug,
                    r.ent_desc,
                    storage_url(r.ent_poster.as_deref(), "image", ctype),
                    storage_url(r.ent_poster_tv.as_deref(), "image", ctype),
                    r.ent_access,
                    r.ent_plan_id,
                    r.ent_plan_level,
                    r.ent_imdb,
                    r.ent_duration,
                    r.ent_release_date,
                    r.ent_trailer_type,
                    r.ent_trailer_url,
                )
            };

            json!({
                "id": r.id,
                "entertainment_id": r.entertainment_id,
                "user_id": r.user_id,
                "profile_id": r.profile_id,
                "entertainment_type": ctype,
                "name": name,
                "slug": slug,
                "description": desc,
                "poster_image": poster,
                "poster_tv_image": poster_tv,
                "access": access,
                "plan_id": plan_id,
                "plan_level": plan_level,
                "imdb_rating": imdb,
                "duration": duration,
                "release_date": release_date,
                "trailer_url_type": trailer_type,
                "trailer_url": trailer_url,
                "is_watch_list": true,
            })
        })
        .collect();

    Ok(ok_response(
        "Watchlist retrieved successfully.",
        json!(data),
    ))
}

async fn watch_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;
    let device_type = detect_device_type(&headers);
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);
    let (user_plan_id, purchased) = user_plan_and_purchases(&state.pool, user.id).await?;

    let rows = query_watchlist_rows(
        &state.pool,
        user.id,
        profile_id,
        q.content_type.as_deref(),
        per_page,
        offset,
    )
    .await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let ctype = r.content_type.as_deref().unwrap_or("movie");
            let (
                name,
                name_bn,
                slug,
                desc,
                desc_bn,
                poster,
                poster_tv,
                access,
                plan_id,
                imdb,
                duration,
                release_date,
            ) = if ctype == "video" {
                let p = if device_type == "tv" {
                    storage_url(r.vid_poster_tv.as_deref(), "image", "video")
                } else {
                    storage_url(r.vid_poster.as_deref(), "image", "video")
                };
                (
                    r.vid_name,
                    r.vid_name_bn,
                    r.vid_slug,
                    r.vid_desc,
                    r.vid_desc_bn,
                    p,
                    storage_url(r.vid_poster_tv.as_deref(), "image", "video"),
                    r.vid_access,
                    r.vid_plan_id,
                    r.vid_imdb,
                    r.vid_duration,
                    r.vid_release_date,
                )
            } else {
                let p = if device_type == "tv" {
                    storage_url(r.ent_poster_tv.as_deref(), "image", ctype)
                } else {
                    storage_url(r.ent_poster.as_deref(), "image", ctype)
                };
                (
                    r.ent_name,
                    r.ent_name_bn,
                    r.ent_slug,
                    r.ent_desc,
                    r.ent_desc_bn,
                    p,
                    storage_url(r.ent_poster_tv.as_deref(), "image", ctype),
                    r.ent_access,
                    r.ent_plan_id,
                    r.ent_imdb,
                    r.ent_duration,
                    r.ent_release_date,
                )
            };

            let (has_access, required_level) = compute_access(
                access.as_deref(),
                plan_id,
                r.entertainment_id,
                ctype,
                user_plan_id,
                &purchased,
            );

            json!({
                "id": r.entertainment_id,
                "watchlist_id": r.id,
                "entertainment_id": r.entertainment_id,
                "entertainment_type": ctype,
                "poster_image": poster,
                "poster_tv_image": poster_tv,
                "details": {
                    "name": name,
                    "name_bn": name_bn,
                    "slug": slug,
                    "description": desc,
                    "description_bn": desc_bn,
                    "type": ctype,
                    "access": access,
                    "imdb_rating": imdb,
                    "duration": duration,
                    "release_date": release_date,
                    "is_device_supported": 1,
                    "has_content_access": has_access,
                    "required_plan_level": required_level,
                    "is_watch_list": true,
                }
            })
        })
        .collect();

    Ok(ok_response(
        "Watchlist retrieved successfully.",
        json!(data),
    ))
}

async fn save_watchlist(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveWatchlistPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, payload.profile_id).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;

    let mut tx = state.pool.begin().await?;
    let ctype = if payload.content_type.as_deref() == Some("video") {
        let exists: Option<u64> =
            sqlx::query_scalar("SELECT id FROM videos WHERE id = ? AND deleted_at IS NULL LIMIT 1")
                .bind(ent_id)
                .fetch_optional(&mut *tx)
                .await?;
        if exists.is_none() {
            return Err(ApiError::NotFound);
        }
        "video".to_owned()
    } else {
        let ent_type: Option<Option<String>> = sqlx::query_scalar(
            "SELECT type FROM entertainments WHERE id = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(ent_id)
        .fetch_optional(&mut *tx)
        .await?;
        let Some(db_type) = ent_type else {
            return Err(ApiError::NotFound);
        };
        payload
            .entertainment_type
            .filter(|s| !s.trim().is_empty())
            .or(db_type)
            .unwrap_or_else(|| "movie".to_owned())
    };

    let existing: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM watchlists \
         WHERE entertainment_id = ? AND user_id = ? AND profile_id = ? AND type = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user.id)
    .bind(profile_id)
    .bind(&ctype)
    .fetch_optional(&mut *tx)
    .await?;

    if let Some(id) = existing {
        sqlx::query(
            "UPDATE watchlists SET deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(id)
        .execute(&mut *tx)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO watchlists (entertainment_id, user_id, profile_id, type, created_at, updated_at) \
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(ent_id)
        .bind(user.id)
        .bind(profile_id)
        .bind(&ctype)
        .execute(&mut *tx)
        .await?;
    }

    tx.commit().await?;
    Ok(ok_response("Added to watchlist successfully.", Value::Null))
}

async fn delete_watchlist(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdsPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, payload.profile_id).await?;
    let ids = parse_id_list(payload.id.as_ref());
    if ids.is_empty() {
        return Err(ApiError::BadRequest("id is required"));
    }

    let mut tx = state.pool.begin().await?;

    let mut del_by_id = QueryBuilder::<MySql>::new("DELETE FROM watchlists WHERE user_id = ");
    del_by_id.push_bind(user.id);
    del_by_id.push(" AND profile_id = ").push_bind(profile_id);
    del_by_id.push(" AND id IN (");
    let mut sep = del_by_id.separated(", ");
    for id in &ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let res = del_by_id.build().execute(&mut *tx).await?;

    if res.rows_affected() == 0 {
        let mut del_by_ent = QueryBuilder::<MySql>::new("DELETE FROM watchlists WHERE user_id = ");
        del_by_ent.push_bind(user.id);
        del_by_ent.push(" AND profile_id = ").push_bind(profile_id);
        if let Some(ref ctype) = payload.content_type {
            if !ctype.is_empty() {
                del_by_ent.push(" AND type = ").push_bind(ctype);
            }
        }
        del_by_ent.push(" AND entertainment_id IN (");
        let mut sep = del_by_ent.separated(", ");
        for id in &ids {
            sep.push_bind(*id);
        }
        sep.push_unseparated(")");
        let res2 = del_by_ent.build().execute(&mut *tx).await?;
        if res2.rows_affected() == 0 {
            return Err(ApiError::NotFound);
        }
    }

    tx.commit().await?;
    Ok(ok_response("Removed from watchlist", Value::Null))
}

async fn remove_watchlist(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(entertainment_id): Path<u64>,
    Query(q): Query<RemoveWatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;

    let mut tx = state.pool.begin().await?;
    let res = if let Some(ref ctype) = q.content_type {
        sqlx::query(
            "DELETE FROM watchlists WHERE entertainment_id = ? AND user_id = ? AND profile_id = ? AND type = ?",
        )
        .bind(entertainment_id)
        .bind(user.id)
        .bind(profile_id)
        .bind(ctype)
        .execute(&mut *tx)
        .await?
    } else {
        sqlx::query(
            "DELETE FROM watchlists WHERE entertainment_id = ? AND user_id = ? AND profile_id = ?",
        )
        .bind(entertainment_id)
        .bind(user.id)
        .bind(profile_id)
        .execute(&mut *tx)
        .await?
    };

    if res.rows_affected() == 0 {
        return Err(ApiError::NotFound);
    }
    tx.commit().await?;
    Ok(ok_response(
        "Removed from watchlist successfully.",
        Value::Null,
    ))
}

async fn query_continuewatch(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    per_page: u64,
    offset: u64,
) -> Result<Vec<ContinueWatchRow>, ApiError> {
    let rows: Vec<ContinueWatchRow> = sqlx::query_as(
        "SELECT cw.id, cw.entertainment_id, cw.user_id, cw.profile_id, cw.entertainment_type, \
                cw.episode_id, cw.watched_time, cw.total_watched_time, \
                e.name AS ent_name, e.slug AS ent_slug, e.description AS ent_desc, \
                e.poster_url AS ent_poster, e.thumbnail_url AS ent_thumb, \
                ep.name AS ep_name, ep.poster_url AS ep_poster, ep.season_id AS ep_season_id, \
                s.name AS season_name, \
                v.name AS vid_name, v.slug AS vid_slug, v.description AS vid_desc, \
                v.poster_url AS vid_poster, v.thumbnail_url AS vid_thumb \
         FROM continue_watches cw \
         LEFT JOIN entertainments e ON cw.entertainment_type IN ('movie', 'tvshow') AND e.id = cw.entertainment_id AND e.status = 1 AND e.deleted_at IS NULL \
         LEFT JOIN episodes ep ON cw.entertainment_type = 'tvshow' AND cw.episode_id IS NOT NULL AND ep.id = cw.episode_id AND ep.deleted_at IS NULL \
         LEFT JOIN seasons s ON s.id = ep.season_id \
         LEFT JOIN videos v ON cw.entertainment_type = 'video' AND v.id = cw.entertainment_id AND v.status = 1 AND v.deleted_at IS NULL \
         WHERE cw.deleted_at IS NULL \
           AND cw.watched_time IS NOT NULL AND cw.total_watched_time IS NOT NULL \
           AND cw.user_id = ? AND cw.profile_id = ? \
           AND (e.id IS NOT NULL OR ep.id IS NOT NULL OR v.id IS NOT NULL) \
         ORDER BY cw.updated_at DESC \
         LIMIT ? OFFSET ?",
    )
    .bind(user_id)
    .bind(profile_id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

async fn continuewatch_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = query_continuewatch(&state.pool, user.id, profile_id, per_page, offset).await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let etype = r.entertainment_type.as_deref().unwrap_or("movie");
            let (name, slug, desc, poster) = match etype {
                "video" => (
                    r.vid_name,
                    r.vid_slug,
                    r.vid_desc,
                    storage_url(r.vid_poster.as_deref(), "image", "video"),
                ),
                "tvshow" if r.ep_name.is_some() => (
                    r.ep_name.clone(),
                    r.ent_slug,
                    r.ent_desc,
                    storage_url(r.ep_poster.as_deref(), "image", "episode"),
                ),
                _ => (
                    r.ent_name,
                    r.ent_slug,
                    r.ent_desc,
                    storage_url(r.ent_poster.as_deref(), "image", etype),
                ),
            };
            json!({
                "id": r.id,
                "entertainment_id": r.entertainment_id,
                "user_id": r.user_id,
                "profile_id": r.profile_id,
                "entertainment_type": etype,
                "episode_id": r.episode_id,
                "watched_time": r.watched_time,
                "total_watched_time": r.total_watched_time,
                "name": name,
                "slug": slug,
                "description": desc,
                "poster_image": poster,
            })
        })
        .collect();

    Ok(ok_response("Continue watch list", json!(data)))
}

async fn continuewatch_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = query_continuewatch(&state.pool, user.id, profile_id, per_page, offset).await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let etype = r.entertainment_type.as_deref().unwrap_or("movie");
            let (thumb, tv_show_data) = if etype == "tvshow" && r.ep_name.is_some() {
                let t = storage_url(r.ep_poster.as_deref(), "image", "episode");
                let tsd = json!({
                    "id": r.ep_season_id,
                    "episode_name": r.ep_name,
                    "season_name": r.season_name,
                    "season_id": r.ep_season_id,
                });
                (t, tsd)
            } else if etype == "video" {
                (
                    storage_url(
                        r.vid_thumb.as_deref().or(r.vid_poster.as_deref()),
                        "image",
                        "video",
                    ),
                    Value::Null,
                )
            } else {
                (
                    storage_url(
                        r.ent_thumb.as_deref().or(r.ent_poster.as_deref()),
                        "image",
                        etype,
                    ),
                    Value::Null,
                )
            };

            json!({
                "id": r.id,
                "entertainment_id": r.entertainment_id,
                "entertainment_type": etype,
                "episode_id": r.episode_id,
                "watched_time": r.watched_time,
                "total_watched_time": r.total_watched_time,
                "thumbnail_image": thumb,
                "tv_show_data": tv_show_data,
            })
        })
        .collect();

    Ok(ok_response("Continue watch list", json!(data)))
}

async fn save_continuewatch(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveContinueWatchPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let watched = payload.watched_time.as_deref().unwrap_or("");
    if watched.is_empty() || watched == "00:00:00" {
        return Ok(ok_response("Saved successfully", Value::Null));
    }

    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, payload.profile_id).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;
    let raw_type = payload.entertainment_type.as_deref().unwrap_or("movie");
    let etype = if raw_type == "episode" {
        "tvshow"
    } else {
        raw_type
    };
    let total_watched = payload
        .total_watched_time
        .as_deref()
        .filter(|s| !s.is_empty())
        .unwrap_or("00:00:01");

    let mut tx = state.pool.begin().await?;
    let existing: Option<u64> = if let Some(ep_id) = payload.episode_id {
        sqlx::query_scalar(
            "SELECT id FROM continue_watches \
             WHERE entertainment_id = ? AND user_id = ? AND entertainment_type = ? \
               AND profile_id = ? AND episode_id = ? \
             LIMIT 1 FOR UPDATE",
        )
        .bind(ent_id)
        .bind(user.id)
        .bind(etype)
        .bind(profile_id)
        .bind(ep_id)
        .fetch_optional(&mut *tx)
        .await?
    } else {
        sqlx::query_scalar(
            "SELECT id FROM continue_watches \
             WHERE entertainment_id = ? AND user_id = ? AND entertainment_type = ? \
               AND profile_id = ? AND episode_id IS NULL \
             LIMIT 1 FOR UPDATE",
        )
        .bind(ent_id)
        .bind(user.id)
        .bind(etype)
        .bind(profile_id)
        .fetch_optional(&mut *tx)
        .await?
    };

    if let Some(id) = existing {
        sqlx::query(
            "UPDATE continue_watches \
             SET watched_time = ?, total_watched_time = ?, deleted_at = NULL, updated_at = UTC_TIMESTAMP() \
             WHERE id = ?",
        )
        .bind(watched)
        .bind(total_watched)
        .bind(id)
        .execute(&mut *tx)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO continue_watches \
             (entertainment_id, user_id, entertainment_type, profile_id, episode_id, watched_time, total_watched_time, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(ent_id)
        .bind(user.id)
        .bind(etype)
        .bind(profile_id)
        .bind(payload.episode_id)
        .bind(watched)
        .bind(total_watched)
        .execute(&mut *tx)
        .await?;
    }

    tx.commit().await?;
    Ok(ok_response("Saved successfully", Value::Null))
}

async fn delete_continuewatch(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdsPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, payload.profile_id).await?;
    let ids = parse_id_list(payload.id.as_ref());
    if ids.is_empty() {
        return Ok(ok_response("Continue watching item removed", Value::Null));
    }

    let mut tx = state.pool.begin().await?;
    let mut del_by_id = QueryBuilder::<MySql>::new("DELETE FROM continue_watches WHERE user_id = ");
    del_by_id.push_bind(user.id);
    del_by_id.push(" AND profile_id = ").push_bind(profile_id);
    del_by_id.push(" AND id IN (");
    let mut sep = del_by_id.separated(", ");
    for id in &ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let res = del_by_id.build().execute(&mut *tx).await?;

    if res.rows_affected() == 0 {
        let mut del_by_ent =
            QueryBuilder::<MySql>::new("DELETE FROM continue_watches WHERE user_id = ");
        del_by_ent.push_bind(user.id);
        del_by_ent.push(" AND profile_id = ").push_bind(profile_id);
        if let Some(ep_id) = payload.episode_id {
            del_by_ent.push(" AND episode_id = ").push_bind(ep_id);
        }
        if let Some(ref raw_type) = payload.entertainment_type {
            if !raw_type.is_empty() {
                let etype = if raw_type == "episode" {
                    "tvshow"
                } else {
                    raw_type.as_str()
                };
                del_by_ent
                    .push(" AND entertainment_type = ")
                    .push_bind(etype);
            }
        }
        del_by_ent.push(" AND entertainment_id IN (");
        let mut sep = del_by_ent.separated(", ");
        for id in &ids {
            sep.push_bind(*id);
        }
        sep.push_unseparated(")");
        let _ = del_by_ent.build().execute(&mut *tx).await?;
    }

    tx.commit().await?;
    Ok(ok_response("Continue watching item removed", Value::Null))
}

async fn get_rating(
    State(state): State<AppState>,
    Query(q): Query<RatingListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);
    let target_id = q.entertainment_id.or(q.movie_id);

    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT r.id, r.entertainment_id, r.user_id, CAST(r.rating AS DOUBLE) AS rating, r.review, \
                CAST(r.created_at AS CHAR) AS created_at, \
                u.first_name, u.last_name, u.file_url AS user_avatar \
         FROM reviews r \
         LEFT JOIN users u ON u.id = r.user_id \
         WHERE r.deleted_at IS NULL",
    );
    if let Some(eid) = target_id {
        qb.push(" AND r.entertainment_id = ").push_bind(eid);
    }
    if q.sort.as_deref() == Some("top_star") {
        qb.push(" ORDER BY r.rating DESC");
    } else {
        qb.push(" ORDER BY r.updated_at DESC");
    }
    qb.push(" LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<ReviewRow> = qb
        .build_query_as::<ReviewRow>()
        .fetch_all(&state.pool)
        .await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let username = match (r.first_name.as_deref(), r.last_name.as_deref()) {
                (Some(f), Some(l)) if !f.is_empty() || !l.is_empty() => {
                    format!("{f} {l}").trim().to_owned()
                }
                (Some(f), _) if !f.is_empty() => f.to_owned(),
                _ => "User".to_owned(),
            };
            json!({
                "id": r.id,
                "entertainment_id": r.entertainment_id,
                "user_id": r.user_id,
                "rating": r.rating,
                "review": r.review,
                "username": username,
                "profile_image": storage_url(r.user_avatar.as_deref(), "image", "users"),
                "created_at": r.created_at,
            })
        })
        .collect();

    Ok(ok_response("Review list", json!(data)))
}

async fn save_rating(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveRatingPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;
    let rating = payload
        .rating
        .filter(|r| (1.0..=5.0).contains(r))
        .ok_or(ApiError::BadRequest("rating must be between 1 and 5"))?;
    if let Some(ref text) = payload.review {
        if text.len() > 1000 {
            return Err(ApiError::BadRequest(
                "review must be at most 1000 characters",
            ));
        }
    }

    let mut tx = state.pool.begin().await?;
    let existing: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM reviews WHERE user_id = ? AND entertainment_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(user.id)
    .bind(ent_id)
    .fetch_optional(&mut *tx)
    .await?;

    let msg = if let Some(id) = existing {
        sqlx::query(
            "UPDATE reviews SET rating = ?, review = ?, deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(rating)
        .bind(&payload.review)
        .bind(id)
        .execute(&mut *tx)
        .await?;
        "Rating updated successfully."
    } else {
        sqlx::query(
            "INSERT INTO reviews (user_id, entertainment_id, rating, review, created_at, updated_at) \
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(user.id)
        .bind(ent_id)
        .bind(rating)
        .bind(&payload.review)
        .execute(&mut *tx)
        .await?;
        "Rating added successfully."
    };

    tx.commit().await?;
    Ok(ok_response(msg, Value::Null))
}

async fn update_rating(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<UpdateRatingPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let review_id = payload.id.ok_or(ApiError::BadRequest("id is required"))?;

    let mut tx = state.pool.begin().await?;
    let owner: Option<u64> = sqlx::query_scalar(
        "SELECT user_id FROM reviews WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(review_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(owner_id) = owner else {
        return Err(ApiError::NotFound);
    };
    if owner_id != user.id {
        return Err(ApiError::Forbidden);
    }

    if let Some(rating) = payload.rating {
        if !(1.0..=5.0).contains(&rating) {
            return Err(ApiError::BadRequest("rating must be between 1 and 5"));
        }
        sqlx::query("UPDATE reviews SET rating = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(rating)
            .bind(review_id)
            .execute(&mut *tx)
            .await?;
    }
    if let Some(ref review_text) = payload.review {
        sqlx::query("UPDATE reviews SET review = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(review_text)
            .bind(review_id)
            .execute(&mut *tx)
            .await?;
    }

    tx.commit().await?;
    Ok(ok_response(
        "Rating updated successfully!",
        json!({ "id": review_id, "rating": payload.rating, "review": payload.review }),
    ))
}

async fn delete_rating(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let ids = parse_id_list(payload.id.as_ref());
    let review_id = ids
        .into_iter()
        .next()
        .ok_or(ApiError::BadRequest("id is required"))?;

    let mut tx = state.pool.begin().await?;
    let row: Option<(u64, u64)> = sqlx::query_as(
        "SELECT user_id, entertainment_id FROM reviews WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(review_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some((owner_id, ent_id)) = row else {
        return Err(ApiError::NotFound);
    };
    if owner_id != user.id {
        return Err(ApiError::Forbidden);
    }

    sqlx::query("UPDATE reviews SET deleted_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(review_id)
        .execute(&mut *tx)
        .await?;

    let rating_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM reviews WHERE entertainment_id = ? AND deleted_at IS NULL",
    )
    .bind(ent_id)
    .fetch_one(&mut *tx)
    .await?;

    tx.commit().await?;
    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "Rating deleted successfully.",
            "data": Value::Null,
            "rating_count": rating_count,
        })),
    ))
}

async fn save_likes(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveLikesPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, payload.profile_id).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;
    let is_like = payload.is_like.unwrap_or(1);
    let ctype = payload.content_type.as_deref().unwrap_or("movie");

    let mut tx = state.pool.begin().await?;
    let existing: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM likes WHERE entertainment_id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user.id)
    .fetch_optional(&mut *tx)
    .await?;

    if let Some(id) = existing {
        sqlx::query(
            "UPDATE likes SET is_like = ?, profile_id = ?, type = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(is_like)
        .bind(profile_id)
        .bind(ctype)
        .bind(id)
        .execute(&mut *tx)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO likes (entertainment_id, user_id, profile_id, type, is_like, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(ent_id)
        .bind(user.id)
        .bind(profile_id)
        .bind(ctype)
        .bind(is_like)
        .execute(&mut *tx)
        .await?;
    }

    tx.commit().await?;
    let msg = if is_like == 1 {
        "Liked successfully."
    } else {
        "Unliked successfully."
    };
    Ok(ok_response(msg, Value::Null))
}

async fn save_reminder(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveReminderPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, payload.profile_id).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;

    let mut tx = state.pool.begin().await?;
    let ent_release: Option<Option<String>> = sqlx::query_scalar(
        "SELECT CAST(release_date AS CHAR) FROM entertainments WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(ent_id)
    .fetch_optional(&mut *tx)
    .await?;

    let release_date = payload.release_date.or_else(|| ent_release.flatten());
    let is_remind = payload.is_remind.unwrap_or(1);

    let existing: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_reminders WHERE entertainment_id = ? AND user_id = ? AND profile_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user.id)
    .bind(profile_id)
    .fetch_optional(&mut *tx)
    .await?;

    let msg = if let Some(id) = existing {
        sqlx::query(
            "UPDATE user_reminders SET release_date = ?, is_remind = ?, deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(&release_date)
        .bind(is_remind)
        .bind(id)
        .execute(&mut *tx)
        .await?;
        "Reminder updated successfully."
    } else {
        sqlx::query(
            "INSERT INTO user_reminders (entertainment_id, user_id, profile_id, release_date, is_remind, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(ent_id)
        .bind(user.id)
        .bind(profile_id)
        .bind(&release_date)
        .bind(is_remind)
        .execute(&mut *tx)
        .await?;
        "Reminder added successfully."
    };

    tx.commit().await?;
    Ok(ok_response(msg, Value::Null))
}

async fn delete_reminder(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let ids = parse_id_list(payload.id.as_ref());
    if ids.is_empty() {
        return Err(ApiError::BadRequest("id is required"));
    }

    let mut tx = state.pool.begin().await?;
    let mut qb = QueryBuilder::<MySql>::new("DELETE FROM user_reminders WHERE user_id = ");
    qb.push_bind(user.id);
    qb.push(" AND entertainment_id IN (");
    let mut sep = qb.separated(", ");
    for id in &ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    qb.build().execute(&mut *tx).await?;
    tx.commit().await?;

    Ok(ok_response("Reminder removed successfully.", Value::Null))
}

async fn save_entertainment_views(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveViewPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;

    let mut tx = state.pool.begin().await?;
    let existing: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM entertainment_views WHERE entertainment_id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user.id)
    .fetch_optional(&mut *tx)
    .await?;

    if existing.is_some() {
        tx.commit().await?;
        return Ok(ok_response("Already viewed.", Value::Null));
    }

    sqlx::query(
        "INSERT INTO entertainment_views (entertainment_id, user_id, created_at, updated_at) \
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ent_id)
    .bind(user.id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(ok_response("View added successfully.", Value::Null))
}

async fn search_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let mut child_only = false;
    if let Some(ref u) = auth {
        if let Ok(pid) = resolve_active_profile(&state.pool, u, q.profile_id).await {
            child_only = is_child_profile(&state.pool, u.id, pid).await?;
        }
    }
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT e.id, e.name, e.name_bn, e.slug, e.description, e.description_bn, e.type AS content_type, \
                e.movie_access, e.plan_id, p.level AS plan_level, CAST(e.IMDb_rating AS CHAR) AS imdb_rating, \
                e.duration, CAST(e.release_date AS CHAR) AS release_date, e.trailer_url_type, e.trailer_url, \
                e.poster_url, e.poster_tv_url, e.blurhash, e.is_restricted \
         FROM entertainments e \
         LEFT JOIN plan p ON p.id = e.plan_id \
         WHERE e.deleted_at IS NULL AND e.status = 1 AND e.type = 'movie'",
    );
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
    qb.push(" ORDER BY e.updated_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<EntertainmentSearchRow> = qb
        .build_query_as::<EntertainmentSearchRow>()
        .fetch_all(&state.pool)
        .await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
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
                "duration": r.duration,
                "release_date": r.release_date,
                "poster_image": storage_url(r.poster_url.as_deref(), "image", "movie"),
                "poster_tv_image": storage_url(r.poster_tv_url.as_deref(), "image", "movie"),
                "is_restricted": r.is_restricted,
            })
        })
        .collect();

    Ok(ok_response("Search list", json!(data)))
}

async fn search_history_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT id, user_id, profile_id, search_query, search_id, type AS content_type \
         FROM user_search_histories WHERE user_id = ",
    );
    qb.push_bind(user.id);
    qb.push(" AND profile_id = ").push_bind(profile_id);
    if let Some(ref s) = q.search {
        let trimmed = s.trim();
        if !trimmed.is_empty() {
            qb.push(" AND search_query LIKE ")
                .push_bind(format!("%{trimmed}%"));
        }
    }
    qb.push(" ORDER BY id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<SearchHistoryRow> = qb
        .build_query_as::<SearchHistoryRow>()
        .fetch_all(&state.pool)
        .await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            json!({
                "id": r.id,
                "user_id": r.user_id,
                "profile_id": r.profile_id,
                "search_query": r.search_query,
                "search_id": r.search_id,
                "type": r.content_type,
            })
        })
        .collect();

    Ok(ok_response("Search history list", json!(data)))
}

async fn popular_search_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;
    let child_only = is_child_profile(&state.pool, user.id, profile_id).await?;
    let per_page = q.per_page.unwrap_or(5).clamp(1, 50);

    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT h.search_id, h.type AS content_type, MAX(h.search_query) AS search_query, COUNT(*) AS total, \
                e.name AS ent_name, e.slug AS ent_slug, \
                ep.name AS ep_name, \
                v.name AS vid_name, v.slug AS vid_slug \
         FROM user_search_histories h \
         LEFT JOIN entertainments e ON h.type IN ('movie', 'tvshow') AND e.id = h.search_id AND e.deleted_at IS NULL AND e.status = 1",
    );
    if child_only {
        qb.push(" AND e.is_restricted = 0");
    }
    qb.push(" LEFT JOIN episodes ep ON h.type = 'episode' AND ep.id = h.search_id AND ep.deleted_at IS NULL AND ep.status = 1");
    if child_only {
        qb.push(" AND ep.is_restricted = 0");
    }
    qb.push(" LEFT JOIN videos v ON h.type = 'video' AND v.id = h.search_id AND v.deleted_at IS NULL AND v.status = 1");
    if child_only {
        qb.push(" AND v.is_restricted = 0");
    }
    qb.push(
        " WHERE h.search_id IS NOT NULL \
          AND ((h.type IN ('movie', 'tvshow') AND e.id IS NOT NULL AND e.name IS NOT NULL AND e.slug IS NOT NULL) \
            OR (h.type = 'episode' AND ep.id IS NOT NULL) \
            OR (h.type = 'video' AND v.id IS NOT NULL AND v.name IS NOT NULL AND v.slug IS NOT NULL)) \
          GROUP BY h.search_id, h.type, e.name, e.slug, ep.name, v.name, v.slug \
          ORDER BY total DESC LIMIT ",
    );
    qb.push_bind(per_page);

    let rows: Vec<PopularSearchRow> = qb
        .build_query_as::<PopularSearchRow>()
        .fetch_all(&state.pool)
        .await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let fallback_name = match r.content_type.as_deref() {
                Some("movie") | Some("tvshow") => r.ent_name,
                Some("episode") => r.ep_name,
                Some("video") => r.vid_name,
                _ => None,
            };
            let sq = r.search_query.filter(|s| !s.is_empty()).or(fallback_name);
            json!({
                "search_id": r.search_id,
                "type": r.content_type,
                "search_query": sq,
            })
        })
        .collect();

    Ok(ok_response("Popular search list", json!(data)))
}

async fn run_search_v3(
    state: &AppState,
    headers: &HeaderMap,
    q: &SearchListQuery,
    log_history: bool,
) -> Result<Value, ApiError> {
    let auth = authenticate_optional(state, headers).await;
    let mut child_only = false;
    let mut active_profile_id: Option<u64> = None;
    if let Some(ref u) = auth {
        if let Ok(pid) = resolve_active_profile(&state.pool, u, q.profile_id).await {
            active_profile_id = Some(pid);
            child_only = is_child_profile(&state.pool, u.id, pid).await?;
        }
    }

    let search_term = q.search.as_deref().map(str::trim).unwrap_or("");
    let has_filters = !search_term.is_empty()
        || q.genre_id.as_deref().is_some_and(|s| !s.is_empty())
        || q.actor_id.as_deref().is_some_and(|s| !s.is_empty())
        || q.director_id.as_deref().is_some_and(|s| !s.is_empty())
        || q.access.as_deref().is_some_and(|s| !s.is_empty())
        || q.language.as_deref().is_some_and(|s| !s.is_empty());

    if !has_filters {
        return Ok(json!({
            "status": true,
            "message": "Search list",
            "movieList": [],
            "tvshowList": [],
            "videoList": [],
            "seasonList": [],
            "episodeList": [],
            "channelList": [],
        }));
    }

    if log_history && !search_term.is_empty() {
        if let (Some(ref u), Some(pid)) = (&auth, active_profile_id) {
            let exists: Option<u64> = sqlx::query_scalar(
                "SELECT id FROM user_search_histories WHERE user_id = ? AND profile_id = ? AND search_query = ? LIMIT 1",
            )
            .bind(u.id)
            .bind(pid)
            .bind(search_term)
            .fetch_optional(&state.pool)
            .await?;

            if exists.is_none() {
                let ent: Option<(u64, Option<String>)> = sqlx::query_as(
                    "SELECT id, type FROM entertainments WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1",
                )
                .bind(format!("%{search_term}%"))
                .fetch_optional(&state.pool)
                .await?;
                let (sid, stype) = match ent {
                    Some((id, t)) => (
                        Some(id),
                        Some(if t.as_deref() == Some("movie") {
                            "movie"
                        } else {
                            "tvshow"
                        }),
                    ),
                    None => {
                        let vid: Option<u64> = sqlx::query_scalar(
                            "SELECT id FROM videos WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1",
                        )
                        .bind(format!("%{search_term}%"))
                        .fetch_optional(&state.pool)
                        .await?;
                        (vid, vid.map(|_| "video"))
                    }
                };
                let _ = sqlx::query(
                    "INSERT INTO user_search_histories (user_id, search_query, profile_id, search_id, type, created_at, updated_at) \
                     VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                )
                .bind(u.id)
                .bind(search_term)
                .bind(pid)
                .bind(sid)
                .bind(stype)
                .execute(&state.pool)
                .await;
            }
        }
    }

    let device_type = detect_device_type(headers);
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);
    let include_types: HashSet<String> = q
        .search_type
        .as_deref()
        .map(|s| {
            s.split(',')
                .map(|t| t.trim().to_lowercase())
                .filter(|t| !t.is_empty())
                .collect()
        })
        .unwrap_or_default();
    let wants = |t: &str| include_types.is_empty() || include_types.contains(t);

    let mut movie_list = Vec::new();
    let mut tvshow_list = Vec::new();
    for (ent_type, target) in [("movie", &mut movie_list), ("tvshow", &mut tvshow_list)] {
        if !wants(ent_type) {
            continue;
        }
        let mut qb = QueryBuilder::<MySql>::new(
            "SELECT e.id, e.name, e.name_bn, e.slug, e.description, e.description_bn, e.type AS content_type, \
                    e.movie_access, e.plan_id, p.level AS plan_level, CAST(e.IMDb_rating AS CHAR) AS imdb_rating, \
                    e.duration, CAST(e.release_date AS CHAR) AS release_date, e.trailer_url_type, e.trailer_url, \
                    e.poster_url, e.poster_tv_url, e.blurhash, e.is_restricted \
             FROM entertainments e \
             LEFT JOIN plan p ON p.id = e.plan_id \
             WHERE e.deleted_at IS NULL AND e.status = 1 AND e.type = ",
        );
        qb.push_bind(ent_type);
        if child_only {
            qb.push(" AND e.is_restricted = 0");
        } else if let Some(r) = q.is_restricted {
            qb.push(" AND e.is_restricted = ").push_bind(r);
        }
        if !search_term.is_empty() {
            qb.push(" AND (e.name LIKE ")
                .push_bind(format!("%{search_term}%"))
                .push(" OR EXISTS (SELECT 1 FROM entertainment_gener_mapping egm JOIN genres g ON g.id = egm.genre_id WHERE egm.entertainment_id = e.id AND g.name LIKE ")
                .push_bind(format!("%{search_term}%"))
                .push("))");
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
        qb.push(" ORDER BY e.id DESC LIMIT ")
            .push_bind(per_page)
            .push(" OFFSET ")
            .push_bind(offset);

        let rows: Vec<EntertainmentSearchRow> = qb
            .build_query_as::<EntertainmentSearchRow>()
            .fetch_all(&state.pool)
            .await?;

        for r in rows {
            let poster = if device_type == "tv" {
                storage_url(r.poster_tv_url.as_deref(), "image", ent_type)
            } else {
                storage_url(r.poster_url.as_deref(), "image", ent_type)
            };
            target.push(json!({
                "id": r.id,
                "poster_image": poster,
                "details": {
                    "name": r.name,
                    "name_bn": r.name_bn,
                    "slug": r.slug,
                    "description": r.description,
                    "type": ent_type,
                    "access": r.movie_access,
                    "imdb_rating": r.imdb_rating,
                    "duration": r.duration,
                    "release_date": r.release_date,
                    "is_restricted": r.is_restricted,
                }
            }));
        }
    }

    let mut video_list = Vec::new();
    if wants("video") {
        let mut qb = QueryBuilder::<MySql>::new(
            "SELECT id, name, slug, description, access, plan_id, CAST(IMDb_rating AS CHAR) AS imdb_rating, \
                    duration, CAST(release_date AS CHAR) AS release_date, poster_url, poster_tv_url \
             FROM videos WHERE deleted_at IS NULL AND status = 1",
        );
        if child_only {
            qb.push(" AND is_restricted = 0");
        }
        if !search_term.is_empty() {
            qb.push(" AND name LIKE ")
                .push_bind(format!("%{search_term}%"));
        }
        qb.push(" ORDER BY id DESC LIMIT ")
            .push_bind(per_page)
            .push(" OFFSET ")
            .push_bind(offset);

        let rows: Vec<VideoSearchRow> = qb
            .build_query_as::<VideoSearchRow>()
            .fetch_all(&state.pool)
            .await?;
        for r in rows {
            let poster = if device_type == "tv" {
                storage_url(r.poster_tv_url.as_deref(), "image", "video")
            } else {
                storage_url(r.poster_url.as_deref(), "image", "video")
            };
            video_list.push(json!({
                "id": r.id,
                "poster_image": poster,
                "details": {
                    "name": r.name,
                    "slug": r.slug,
                    "description": r.description,
                    "type": "video",
                    "access": r.access,
                    "imdb_rating": r.imdb_rating,
                    "duration": r.duration,
                    "release_date": r.release_date,
                }
            }));
        }
    }

    let mut channel_list = Vec::new();
    if wants("livetv") || wants("channel") {
        let mut qb = QueryBuilder::<MySql>::new(
            "SELECT c.id, c.name, c.slug, c.description, c.access, c.plan_id, c.poster_url, c.poster_tv_url, \
                    cat.name AS category_name \
             FROM live_tv_channels c \
             LEFT JOIN live_tv_categories cat ON cat.id = c.category_id \
             WHERE c.deleted_at IS NULL AND c.status = 1",
        );
        if !search_term.is_empty() {
            qb.push(" AND c.name LIKE ")
                .push_bind(format!("%{search_term}%"));
        }
        qb.push(" ORDER BY c.id DESC LIMIT ")
            .push_bind(per_page)
            .push(" OFFSET ")
            .push_bind(offset);

        let rows: Vec<ChannelSearchRow> = qb
            .build_query_as::<ChannelSearchRow>()
            .fetch_all(&state.pool)
            .await?;
        for r in rows {
            let poster = if device_type == "tv" {
                storage_url(r.poster_tv_url.as_deref(), "image", "livetv")
            } else {
                storage_url(r.poster_url.as_deref(), "image", "livetv")
            };
            channel_list.push(json!({
                "id": r.id,
                "poster_image": poster,
                "details": {
                    "name": r.name,
                    "slug": r.slug,
                    "description": r.description,
                    "type": "livetv",
                    "access": r.access,
                    "category": r.category_name,
                }
            }));
        }
    }

    Ok(json!({
        "status": true,
        "message": "Search list",
        "movieList": movie_list,
        "tvshowList": tvshow_list,
        "videoList": video_list,
        "channelList": channel_list,
        "seasonList": [],
        "episodeList": [],
        "actors_list": [],
        "directors_list": [],
    }))
}

async fn get_search_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let body = run_search_v3(&state, &headers, &q, false).await?;
    Ok((StatusCode::OK, Json(body)))
}

async fn get_search_data_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let body = run_search_v3(&state, &headers, &q, true).await?;
    Ok((StatusCode::OK, Json(body)))
}

async fn save_search(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveSearchPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, payload.profile_id).await?;
    let search_query = payload
        .search_query
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty() && s.len() <= 200)
        .ok_or(ApiError::BadRequest(
            "search_query is required (max 200 chars)",
        ))?;

    let mut tx = state.pool.begin().await?;
    let existing: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_search_histories \
         WHERE user_id = ? AND profile_id = ? AND search_query = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(user.id)
    .bind(profile_id)
    .bind(search_query)
    .fetch_optional(&mut *tx)
    .await?;

    if existing.is_none() {
        let ent: Option<(u64, Option<String>)> = sqlx::query_as(
            "SELECT id, type FROM entertainments WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(format!("%{search_query}%"))
        .fetch_optional(&mut *tx)
        .await?;

        let (search_id, ctype) = match ent {
            Some((id, t)) => (
                Some(id),
                Some(if t.as_deref() == Some("movie") {
                    "movie".to_owned()
                } else {
                    "tvshow".to_owned()
                }),
            ),
            None => {
                let vid: Option<u64> = sqlx::query_scalar(
                    "SELECT id FROM videos WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1",
                )
                .bind(format!("%{search_query}%"))
                .fetch_optional(&mut *tx)
                .await?;
                match vid {
                    Some(id) => (Some(id), Some("video".to_owned())),
                    None => (payload.search_id, payload.content_type),
                }
            }
        };

        sqlx::query(
            "INSERT INTO user_search_histories \
             (user_id, search_query, profile_id, search_id, type, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(user.id)
        .bind(search_query)
        .bind(profile_id)
        .bind(search_id)
        .bind(ctype)
        .execute(&mut *tx)
        .await?;
    }

    tx.commit().await?;
    Ok(ok_response("Search saved successfully.", Value::Null))
}

async fn delete_search(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DeleteSearchQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let profile_id = resolve_active_profile(&state.pool, &user, q.profile_id).await?;

    let mut tx = state.pool.begin().await?;
    if q.action_type.as_deref() == Some("clear_all") {
        sqlx::query("DELETE FROM user_search_histories WHERE user_id = ? AND profile_id = ?")
            .bind(user.id)
            .bind(profile_id)
            .execute(&mut *tx)
            .await?;
        tx.commit().await?;
        return Ok(ok_response("Search history cleared.", Value::Null));
    }

    let id = q.id.ok_or(ApiError::BadRequest("id is required"))?;
    let res = sqlx::query(
        "DELETE FROM user_search_histories WHERE id = ? AND user_id = ? AND profile_id = ?",
    )
    .bind(id)
    .bind(user.id)
    .bind(profile_id)
    .execute(&mut *tx)
    .await?;

    if res.rows_affected() == 0 {
        return Err(ApiError::NotFound);
    }
    tx.commit().await?;
    Ok(ok_response("Deleted successfully.", Value::Null))
}

async fn gallery_list(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let _user = authenticate(&state, &headers).await?;
    Ok(ok_response("Gallery list", json!([])))
}
