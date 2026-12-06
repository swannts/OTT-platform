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
        authenticate, authenticate_optional, get_settings, ok_response, pagination_bounds,
        storage_url, AuthUser,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/get-tranding-data", get(get_tranding_data))
        .route("/api/v2/dashboard-detail", get(dashboard_detail_v2))
        .route(
            "/api/v2/dashboard-detail-data",
            get(dashboard_detail_data_v2),
        )
        .route("/api/v3/dashboard-detail", get(dashboard_detail_v3))
        .route(
            "/api/v3/dashboard-detail-data",
            get(dashboard_detail_data_v3),
        )
        .route("/api/v3/banner-data", get(banner_data_v3))
        .route(
            "/api/v2/web-continuewatch-list",
            get(web_continuewatch_list_v2),
        )
        .route("/api/v2/top-10-movie", get(top_10_movie_v2))
        .route("/api/web-continuewatch-list", get(web_continuewatch_list))
        .route("/api/get-pinpopup/{id}", get(get_pinpopup))
        .route("/api/content-list/{type}", get(content_list_by_type))
}

#[derive(Debug, Deserialize)]
pub struct DashboardQuery {
    pub is_restricted: Option<i8>,
    pub profile_id: Option<u64>,
    pub banner_for: Option<String>,
    pub slug: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Clone, FromRow)]
struct EntSummaryRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    content_type: Option<String>,
    movie_access: Option<String>,
    plan_id: Option<u64>,
    plan_level: Option<i64>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    blurhash: Option<String>,
    is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
struct BannerRow {
    id: u64,
    banner_for: Option<String>,
    #[sqlx(rename = "type")]
    content_type: Option<String>,
    type_id: Option<u64>,
    type_name: Option<String>,
    type_name_bn: Option<String>,
    title: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    file_url: Option<String>,
    click_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct ContinueWatchRow {
    id: u64,
    entertainment_id: u64,
    entertainment_type: Option<String>,
    episode_id: Option<u64>,
    watched_time: Option<String>,
    total_watched_time: Option<String>,
    ent_name: Option<String>,
    ent_poster: Option<String>,
    ep_name: Option<String>,
    ep_poster: Option<String>,
    vid_name: Option<String>,
    vid_poster: Option<String>,
}

#[derive(Debug, FromRow)]
struct VideoSummaryRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    access: Option<String>,
    plan_id: Option<u64>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct ChannelSummaryRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    access: Option<String>,
    plan_id: Option<u64>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    category_name: Option<String>,
}

#[derive(Debug, FromRow)]
struct GenreRow {
    id: u64,
    name: Option<String>,
    slug: Option<String>,
    file_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct PersonalityRow {
    id: u64,
    name: Option<String>,
    #[sqlx(rename = "type")]
    talent_type: Option<String>,
    file_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct CustomAdRow {
    #[sqlx(rename = "type")]
    ad_type: Option<String>,
    media: Option<String>,
    redirect_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct MobileSettingRow {
    slug: String,
    name: Option<String>,
    #[sqlx(rename = "type")]
    setting_type: Option<String>,
    value: Option<String>,
}

async fn resolve_ctx(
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

fn parse_json_ids(raw: Option<&str>) -> Vec<u64> {
    let Some(s) = raw else {
        return Vec::new();
    };
    let Ok(vals) = serde_json::from_str::<Vec<Value>>(s) else {
        return Vec::new();
    };
    vals.into_iter()
        .filter_map(|v| v.as_u64().or_else(|| v.as_str()?.parse::<u64>().ok()))
        .collect()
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

fn format_ent_summary(
    r: &EntSummaryRow,
    device_type: &str,
    user_plan_id: u64,
    user_plan_level: i64,
    purchased: &HashMap<String, HashSet<u64>>,
) -> Value {
    let ctype = r.content_type.as_deref().unwrap_or("movie");
    let (has_access, req_level) = compute_access(
        r.movie_access.as_deref(),
        r.plan_id,
        r.id,
        ctype,
        user_plan_id,
        purchased,
    );
    let access = r.movie_access.as_deref().unwrap_or("");
    let show_premium_badge = access == "paid" && r.plan_level.unwrap_or(0) > user_plan_level;
    let poster = if device_type == "tv" {
        storage_url(
            r.poster_tv_url.as_deref().or(r.poster_url.as_deref()),
            "image",
            ctype,
        )
    } else {
        storage_url(r.poster_url.as_deref(), "image", ctype)
    };
    json!({
        "id": r.id,
        "name": r.name,
        "name_bn": r.name_bn,
        "slug": r.slug,
        "description": r.description,
        "type": ctype,
        "movie_access": r.movie_access,
        "plan_id": r.plan_id,
        "plan_level": r.plan_level,
        "imdb_rating": r.imdb_rating,
        "duration": r.duration,
        "release_date": r.release_date,
        "poster_image": poster,
        "poster_tv_image": storage_url(r.poster_tv_url.as_deref(), "image", ctype),
        "trailer_url_type": r.trailer_url_type,
        "trailer_url": r.trailer_url,
        "blurhash": r.blurhash,
        "is_restricted": r.is_restricted,
        "show_premium_badge": show_premium_badge,
        "is_device_supported": 1,
        "has_content_access": has_access,
        "required_plan_level": req_level,
    })
}

async fn query_entertainments(
    pool: &MySqlPool,
    ids: Option<&[u64]>,
    content_type: Option<&str>,
    access: Option<&str>,
    child_only: bool,
    is_restricted: Option<i8>,
    limit: u64,
    offset: u64,
) -> Result<Vec<EntSummaryRow>, ApiError> {
    if let Some(id_list) = ids {
        if id_list.is_empty() {
            return Ok(Vec::new());
        }
    }

    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT e.id, e.name, e.name_bn, e.slug, e.description, e.type AS content_type, \
                e.movie_access, e.plan_id, p.level AS plan_level, CAST(e.IMDb_rating AS CHAR) AS imdb_rating, \
                e.duration, CAST(e.release_date AS CHAR) AS release_date, e.poster_url, e.poster_tv_url, \
                e.trailer_url_type, e.trailer_url, e.blurhash, e.is_restricted \
         FROM entertainments e \
         LEFT JOIN plan p ON p.id = e.plan_id \
         WHERE e.deleted_at IS NULL AND e.status = 1 \
           AND (e.release_date IS NULL OR e.release_date <= CURRENT_DATE())",
    );
    if let Some(ct) = content_type {
        qb.push(" AND e.type = ").push_bind(ct);
    }
    if let Some(acc) = access {
        qb.push(" AND e.movie_access = ").push_bind(acc);
    }
    if child_only {
        qb.push(" AND e.is_restricted = 0");
    } else if let Some(r) = is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    if let Some(id_list) = ids {
        qb.push(" AND e.id IN (");
        let mut sep = qb.separated(", ");
        for id in id_list {
            sep.push_bind(*id);
        }
        sep.push_unseparated(")");
    }
    qb.push(" ORDER BY e.id DESC LIMIT ")
        .push_bind(limit)
        .push(" OFFSET ")
        .push_bind(offset);

    Ok(qb.build_query_as::<EntSummaryRow>().fetch_all(pool).await?)
}

async fn load_mobile_settings_map(
    pool: &MySqlPool,
    slugs: &[&str],
) -> Result<HashMap<String, MobileSettingRow>, ApiError> {
    if slugs.is_empty() {
        return Ok(HashMap::new());
    }
    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT slug, name, type, value FROM mobile_settings WHERE deleted_at IS NULL AND slug IN (",
    );
    let mut sep = qb.separated(", ");
    for s in slugs {
        sep.push_bind(*s);
    }
    sep.push_unseparated(")");
    let rows: Vec<MobileSettingRow> = qb
        .build_query_as::<MobileSettingRow>()
        .fetch_all(pool)
        .await?;
    Ok(rows.into_iter().map(|r| (r.slug.clone(), r)).collect())
}

async fn load_continue_watch_items(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    limit: u64,
) -> Result<Vec<Value>, ApiError> {
    let rows: Vec<ContinueWatchRow> = sqlx::query_as(
        "SELECT cw.id, cw.entertainment_id, cw.entertainment_type, cw.episode_id, \
                cw.watched_time, cw.total_watched_time, \
                e.name AS ent_name, e.poster_url AS ent_poster, \
                ep.name AS ep_name, ep.poster_url AS ep_poster, \
                v.name AS vid_name, v.poster_url AS vid_poster \
         FROM continue_watches cw \
         LEFT JOIN entertainments e ON cw.entertainment_type IN ('movie', 'tvshow') AND e.id = cw.entertainment_id AND e.status = 1 AND e.deleted_at IS NULL \
         LEFT JOIN episodes ep ON cw.entertainment_type = 'tvshow' AND cw.episode_id IS NOT NULL AND ep.id = cw.episode_id AND ep.deleted_at IS NULL \
         LEFT JOIN videos v ON cw.entertainment_type = 'video' AND v.id = cw.entertainment_id AND v.status = 1 AND v.deleted_at IS NULL \
         WHERE cw.deleted_at IS NULL AND cw.watched_time IS NOT NULL AND cw.total_watched_time IS NOT NULL \
           AND cw.user_id = ? AND cw.profile_id = ? \
           AND (e.id IS NOT NULL OR ep.id IS NOT NULL OR v.id IS NOT NULL) \
         ORDER BY cw.updated_at DESC LIMIT ?",
    )
    .bind(user_id)
    .bind(profile_id)
    .bind(limit)
    .fetch_all(pool)
    .await?;

    Ok(rows
        .into_iter()
        .map(|r| {
            let etype = r.entertainment_type.as_deref().unwrap_or("movie");
            let (name, poster) = match etype {
                "video" => (
                    r.vid_name,
                    storage_url(r.vid_poster.as_deref(), "image", "video"),
                ),
                "tvshow" if r.ep_name.is_some() => (
                    r.ep_name,
                    storage_url(r.ep_poster.as_deref(), "image", "episode"),
                ),
                _ => (
                    r.ent_name,
                    storage_url(r.ent_poster.as_deref(), "image", etype),
                ),
            };
            json!({
                "id": r.id,
                "entertainment_id": r.entertainment_id,
                "entertainment_type": etype,
                "episode_id": r.episode_id,
                "watched_time": r.watched_time,
                "total_watched_time": r.total_watched_time,
                "name": name,
                "poster_image": poster,
            })
        })
        .collect())
}

async fn get_tranding_data(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, child_only, user_plan_id, user_plan_level, purchased) =
        resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);

    let settings = load_mobile_settings_map(&state.pool, &["popular-movies"]).await?;
    let configured_ids = parse_json_ids(
        settings
            .get("popular-movies")
            .and_then(|s| s.value.as_deref()),
    );
    let ids_opt = if configured_ids.is_empty() {
        None
    } else {
        Some(configured_ids.as_slice())
    };
    let rows = query_entertainments(
        &state.pool,
        ids_opt,
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        20,
        0,
    )
    .await?;

    let data: Vec<Value> = rows
        .iter()
        .map(|r| format_ent_summary(r, &device_type, user_plan_id, user_plan_level, &purchased))
        .collect();
    Ok(ok_response("Trending movies", json!(data)))
}

async fn dashboard_detail_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (auth, profile_id, child_only, user_plan_id, user_plan_level, purchased) =
        resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);

    let settings =
        load_mobile_settings_map(&state.pool, &["banner", "continue-watching", "top-10"]).await?;
    let cw_enabled = settings
        .get("continue-watching")
        .and_then(|s| s.value.as_deref())
        == Some("1");

    let continue_watch = match (auth, profile_id, cw_enabled) {
        (Some(u), Some(pid), true) => load_continue_watch_items(&state.pool, u.id, pid, 20).await?,
        _ => Vec::new(),
    };

    let banner_enabled = settings.get("banner").and_then(|s| s.value.as_deref()) == Some("1");
    let slider = if banner_enabled {
        let banners: Vec<BannerRow> = sqlx::query_as(
            "SELECT id, banner_for, type, type_id, type_name, type_name_bn, title, \
                    description, description_bn, poster_url, poster_tv_url, file_url, click_url \
             FROM banners WHERE deleted_at IS NULL AND status = 1 AND banner_for = 'home' \
             ORDER BY id DESC LIMIT 10",
        )
        .fetch_all(&state.pool)
        .await?;
        banners
            .into_iter()
            .map(|b| {
                json!({
                    "id": b.id,
                    "title": b.title,
                    "type": b.content_type,
                    "type_id": b.type_id,
                    "poster_image": storage_url(b.poster_url.as_deref(), "image", "banner"),
                    "poster_tv_image": storage_url(b.poster_tv_url.as_deref(), "image", "banner"),
                    "click_url": b.click_url,
                })
            })
            .collect()
    } else {
        Vec::new()
    };

    let top_ids = parse_json_ids(settings.get("top-10").and_then(|s| s.value.as_deref()));
    let top_rows = query_entertainments(
        &state.pool,
        Some(&top_ids),
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let top_10: Vec<Value> = top_rows
        .iter()
        .map(|r| format_ent_summary(r, &device_type, user_plan_id, user_plan_level, &purchased))
        .collect();
    let top_name = settings
        .get("top-10")
        .and_then(|s| s.name.clone())
        .unwrap_or_else(|| "Top 10".to_owned());

    Ok(ok_response(
        "Dashboard detail",
        json!({
            "slider": slider,
            "continue_watch": continue_watch,
            "top_10": {
                "name": top_name,
                "data": top_10,
            }
        }),
    ))
}

async fn dashboard_detail_data_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, child_only, user_plan_id, user_plan_level, purchased) =
        resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);

    let settings = load_mobile_settings_map(
        &state.pool,
        &["latest-movies", "popular-movies", "popular-tvshows"],
    )
    .await?;

    let latest_ids = parse_json_ids(
        settings
            .get("latest-movies")
            .and_then(|s| s.value.as_deref()),
    );
    let pop_movie_ids = parse_json_ids(
        settings
            .get("popular-movies")
            .and_then(|s| s.value.as_deref()),
    );
    let pop_tv_ids = parse_json_ids(
        settings
            .get("popular-tvshows")
            .and_then(|s| s.value.as_deref()),
    );

    let latest_rows = query_entertainments(
        &state.pool,
        if latest_ids.is_empty() {
            None
        } else {
            Some(&latest_ids)
        },
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let pop_movie_rows = query_entertainments(
        &state.pool,
        if pop_movie_ids.is_empty() {
            None
        } else {
            Some(&pop_movie_ids)
        },
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let pop_tv_rows = query_entertainments(
        &state.pool,
        if pop_tv_ids.is_empty() {
            None
        } else {
            Some(&pop_tv_ids)
        },
        Some("tvshow"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;

    let fmt = |rows: Vec<EntSummaryRow>| -> Vec<Value> {
        rows.iter()
            .map(|r| format_ent_summary(r, &device_type, user_plan_id, user_plan_level, &purchased))
            .collect()
    };

    Ok(ok_response(
        "Dashboard detail",
        json!({
            "based_on_likes": [],
            "based_on_views": [],
            "trending_movies": fmt(pop_movie_rows.clone()),
            "latest_movie": fmt(latest_rows),
            "popular_movie": fmt(pop_movie_rows),
            "popular_tvshow": fmt(pop_tv_rows),
            "popular_videos": [],
        }),
    ))
}

async fn dashboard_detail_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (auth, profile_id, child_only, user_plan_id, user_plan_level, purchased) =
        resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);

    let settings = load_mobile_settings_map(
        &state.pool,
        &[
            "continue-watching",
            "top-10",
            "latest-movies",
            "enjoy-in-your-native-tongue",
            "popular-movies",
        ],
    )
    .await?;

    let cw_enabled = settings
        .get("continue-watching")
        .and_then(|s| s.value.as_deref())
        == Some("1");
    let continue_watch = match (auth, profile_id, cw_enabled) {
        (Some(u), Some(pid), true) => load_continue_watch_items(&state.pool, u.id, pid, 20).await?,
        _ => Vec::new(),
    };

    let top_ids = parse_json_ids(settings.get("top-10").and_then(|s| s.value.as_deref()));
    let latest_ids = parse_json_ids(
        settings
            .get("latest-movies")
            .and_then(|s| s.value.as_deref()),
    );
    let pop_ids = parse_json_ids(
        settings
            .get("popular-movies")
            .and_then(|s| s.value.as_deref()),
    );

    let top_rows = query_entertainments(
        &state.pool,
        Some(&top_ids),
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let latest_rows = query_entertainments(
        &state.pool,
        if latest_ids.is_empty() {
            None
        } else {
            Some(&latest_ids)
        },
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let pop_rows = query_entertainments(
        &state.pool,
        if pop_ids.is_empty() {
            None
        } else {
            Some(&pop_ids)
        },
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let ppv_rows = query_entertainments(
        &state.pool,
        None,
        None,
        Some("pay-per-view"),
        child_only,
        q.is_restricted,
        20,
        0,
    )
    .await?;

    let ads: Vec<CustomAdRow> = sqlx::query_as(
        "SELECT type, media, redirect_url FROM custom_ads_settings \
         WHERE status = 1 AND placement = 'home_page' \
           AND start_date <= CURRENT_DATE() AND end_date >= CURRENT_DATE()",
    )
    .fetch_all(&state.pool)
    .await
    .unwrap_or_default();

    let fmt = |rows: &[EntSummaryRow]| -> Vec<Value> {
        rows.iter()
            .map(|r| format_ent_summary(r, &device_type, user_plan_id, user_plan_level, &purchased))
            .collect()
    };

    let sname = |slug: &str, default: &str| -> String {
        settings
            .get(slug)
            .and_then(|s| s.name.clone())
            .unwrap_or_else(|| default.to_owned())
    };

    Ok(ok_response(
        "Dashboard detail",
        json!({
            "continue_watch": continue_watch,
            "top_10": { "name": sname("top-10", "Top 10"), "data": fmt(&top_rows) },
            "latest_movie": { "name": sname("latest-movies", "Latest Movies"), "data": fmt(&latest_rows) },
            "popular_language": { "name": sname("enjoy-in-your-native-tongue", "Popular Language"), "data": [] },
            "custom_ads": ads.into_iter().map(|a| json!({
                "type": a.ad_type,
                "url": storage_url(a.media.as_deref(), a.ad_type.as_deref().unwrap_or("image"), "ads"),
                "redirect_url": a.redirect_url,
            })).collect::<Vec<_>>(),
            "popular_movie": { "name": sname("popular-movies", "Popular Movies"), "data": fmt(&pop_rows) },
            "pay_per_view": fmt(&ppv_rows),
        }),
    ))
}

async fn dashboard_detail_data_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, child_only, user_plan_id, user_plan_level, purchased) =
        resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);

    let settings = load_mobile_settings_map(
        &state.pool,
        &[
            "top-channels",
            "popular-tvshows",
            "your-favorite-personality",
            "500-free-movies",
            "genre",
            "popular-videos",
            "popular-movies",
        ],
    )
    .await?;

    let pop_movie_ids = parse_json_ids(
        settings
            .get("popular-movies")
            .and_then(|s| s.value.as_deref()),
    );
    let pop_tv_ids = parse_json_ids(
        settings
            .get("popular-tvshows")
            .and_then(|s| s.value.as_deref()),
    );

    let trending_rows = query_entertainments(
        &state.pool,
        if pop_movie_ids.is_empty() {
            None
        } else {
            Some(&pop_movie_ids)
        },
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let tv_rows = query_entertainments(
        &state.pool,
        if pop_tv_ids.is_empty() {
            None
        } else {
            Some(&pop_tv_ids)
        },
        Some("tvshow"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let free_rows = query_entertainments(
        &state.pool,
        None,
        Some("movie"),
        Some("free"),
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;

    let genres: Vec<GenreRow> = sqlx::query_as(
        "SELECT id, name, slug, file_url FROM genres WHERE deleted_at IS NULL AND status = 1 ORDER BY id DESC LIMIT 12",
    )
    .fetch_all(&state.pool)
    .await?;

    let personality: Vec<PersonalityRow> = sqlx::query_as(
        "SELECT id, name, type, file_url FROM cast_crews WHERE deleted_at IS NULL AND status = 1 ORDER BY id DESC LIMIT 12",
    )
    .fetch_all(&state.pool)
    .await?;

    let channels: Vec<ChannelSummaryRow> = sqlx::query_as(
        "SELECT c.id, c.name, c.name_bn, c.slug, c.access, c.plan_id, c.poster_url, c.poster_tv_url, cat.name AS category_name \
         FROM live_tv_channels c LEFT JOIN live_tv_categories cat ON cat.id = c.category_id \
         WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.id DESC LIMIT 10",
    )
    .fetch_all(&state.pool)
    .await?;

    let videos: Vec<VideoSummaryRow> = sqlx::query_as(
        "SELECT id, name, name_bn, slug, access, plan_id, CAST(IMDb_rating AS CHAR) AS imdb_rating, \
                duration, CAST(release_date AS CHAR) AS release_date, poster_url, poster_tv_url \
         FROM videos WHERE deleted_at IS NULL AND status = 1 ORDER BY id DESC LIMIT 10",
    )
    .fetch_all(&state.pool)
    .await?;

    let fmt_ent = |rows: &[EntSummaryRow]| -> Vec<Value> {
        rows.iter()
            .map(|r| format_ent_summary(r, &device_type, user_plan_id, user_plan_level, &purchased))
            .collect()
    };
    let sname = |slug: &str, default: &str| -> String {
        settings
            .get(slug)
            .and_then(|s| s.name.clone())
            .unwrap_or_else(|| default.to_owned())
    };

    let trending_json = fmt_ent(&trending_rows);
    Ok(ok_response(
        "Dashboard detail",
        json!({
            "based_on_last_watch": [],
            "based_on_likes": [],
            "based_on_views": [],
            "trending_movies": trending_json,
            "favorite_genres": [],
            "favorite_personality": [],
            "top_channel": {
                "name": sname("top-channels", "Top Channels"),
                "data": channels.into_iter().map(|c| json!({
                    "id": c.id,
                    "name": c.name,
                    "name_bn": c.name_bn,
                    "slug": c.slug,
                    "access": c.access,
                    "category": c.category_name,
                    "poster_image": storage_url(c.poster_url.as_deref(), "image", "livetv"),
                })).collect::<Vec<_>>(),
            },
            "popular_tvshow": { "name": sname("popular-tvshows", "Popular TV Shows"), "data": fmt_ent(&tv_rows) },
            "personality": {
                "name": sname("your-favorite-personality", "Your Favorite Personality"),
                "data": personality.into_iter().map(|p| json!({
                    "id": p.id,
                    "name": p.name,
                    "type": p.talent_type,
                    "profile_image": storage_url(p.file_url.as_deref(), "image", "castcrew"),
                })).collect::<Vec<_>>(),
            },
            "free_movie": { "name": sname("500-free-movies", "Free Movies"), "data": fmt_ent(&free_rows) },
            "genres": {
                "name": sname("genre", "Genres"),
                "data": genres.into_iter().map(|g| json!({
                    "id": g.id,
                    "name": g.name,
                    "slug": g.slug,
                    "genre_image": storage_url(g.file_url.as_deref(), "image", "genres"),
                })).collect::<Vec<_>>(),
            },
            "popular_videos": {
                "name": sname("popular-videos", "Popular Videos"),
                "data": videos.into_iter().map(|v| json!({
                    "id": v.id,
                    "name": v.name,
                    "name_bn": v.name_bn,
                    "slug": v.slug,
                    "access": v.access,
                    "imdb_rating": v.imdb_rating,
                    "duration": v.duration,
                    "release_date": v.release_date,
                    "poster_image": storage_url(v.poster_url.as_deref(), "image", "video"),
                })).collect::<Vec<_>>(),
            },
            "trending_in_country": trending_json,
            "other_section": [],
        }),
    ))
}

async fn banner_data_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, _, _, _, _) = resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);
    let mut banner_for = q.banner_for.unwrap_or_else(|| "home".to_owned());
    if banner_for == "tvshow" {
        banner_for = "tv_show".to_owned();
    }

    let settings = load_mobile_settings_map(&state.pool, &["banner"]).await?;
    let banner_enabled = settings.get("banner").and_then(|s| s.value.as_deref()) == Some("1");
    if !banner_enabled {
        return Ok(ok_response("Banner data", json!([])));
    }

    let module_settings =
        get_settings(&state.pool, &["movie", "tvshow", "video", "livetv"]).await?;
    let is_enabled = |k: &str| module_settings.get(k).and_then(|v| v.as_deref()) == Some("1");

    let banners: Vec<BannerRow> = sqlx::query_as(
        "SELECT id, banner_for, type, type_id, type_name, type_name_bn, title, \
                description, description_bn, poster_url, poster_tv_url, file_url, click_url \
         FROM banners WHERE deleted_at IS NULL AND status = 1 AND banner_for = ? \
         ORDER BY updated_at DESC, created_at DESC, id DESC",
    )
    .bind(&banner_for)
    .fetch_all(&state.pool)
    .await?;

    let data: Vec<Value> = banners
        .into_iter()
        .filter(|b| match b.content_type.as_deref() {
            Some("movie") => is_enabled("movie"),
            Some("tvshow") | Some("tv_show") => is_enabled("tvshow"),
            Some("video") => is_enabled("video"),
            Some("livetv") => is_enabled("livetv"),
            _ => true,
        })
        .map(|b| {
            let poster = if device_type == "tv" {
                storage_url(
                    b.poster_tv_url.as_deref().or(b.poster_url.as_deref()),
                    "image",
                    "banner",
                )
            } else {
                storage_url(b.poster_url.as_deref(), "image", "banner")
            };
            json!({
                "id": b.id,
                "banner_for": b.banner_for,
                "type": b.content_type,
                "type_id": b.type_id,
                "type_name": b.type_name,
                "type_name_bn": b.type_name_bn,
                "title": b.title,
                "description": b.description,
                "description_bn": b.description_bn,
                "poster_image": poster,
                "poster_tv_image": storage_url(b.poster_tv_url.as_deref(), "image", "banner"),
                "file_url": storage_url(b.file_url.as_deref(), "image", "banner"),
                "click_url": b.click_url,
            })
        })
        .collect();

    Ok(ok_response("Banner data", json!(data)))
}

async fn web_continuewatch_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let active_profile: Option<Option<u64>> = sqlx::query_scalar(
        "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? LIMIT 1",
    )
    .bind(user.id)
    .bind(user.token_id)
    .fetch_optional(&state.pool)
    .await?;
    let profile_id = active_profile.flatten().or(q.profile_id).unwrap_or(0);
    let items = load_continue_watch_items(&state.pool, user.id, profile_id, 20).await?;
    Ok(ok_response("Continue watch list", json!(items)))
}

async fn web_continuewatch_list_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    web_continuewatch_list(State(state), headers, Query(q)).await
}

async fn top_10_movie_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, child_only, user_plan_id, user_plan_level, purchased) =
        resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);
    let settings = load_mobile_settings_map(&state.pool, &["top-10"]).await?;
    let top_ids = parse_json_ids(settings.get("top-10").and_then(|s| s.value.as_deref()));
    let rows = query_entertainments(
        &state.pool,
        Some(&top_ids),
        Some("movie"),
        None,
        child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let data: Vec<Value> = rows
        .iter()
        .map(|r| format_ent_summary(r, &device_type, user_plan_id, user_plan_level, &purchased))
        .collect();
    Ok(ok_response("Top 10 movies", json!(data)))
}

async fn get_pinpopup(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    if user.id != id {
        return Err(ApiError::Forbidden);
    }

    let row: Option<(Option<i8>, Option<String>)> = sqlx::query_as(
        "SELECT is_parental_lock_enable, pin FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&state.pool)
    .await?;

    let Some((enabled, pin)) = row else {
        return Err(ApiError::NotFound);
    };

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": {
                "is_parental_lock_enable": enabled.unwrap_or(0),
                "pin": pin,
            }
        })),
    ))
}

async fn content_list_by_type(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(content_type): Path<String>,
    Query(q): Query<DashboardQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let (_, _, child_only, user_plan_id, user_plan_level, purchased) =
        resolve_ctx(&state.pool, &headers, &state, q.profile_id).await?;
    let device_type = detect_device_type(&headers);
    let (page, per_page, offset) = pagination_bounds(q.page, q.per_page, 12);

    let (target_type, ids_opt): (&str, Option<Vec<u64>>) = if content_type == "custom-section" {
        let Some(ref slug) = q.slug else {
            return Ok(json_content_list(Vec::new(), false, page));
        };
        let row: Option<(Option<String>, Option<String>)> = sqlx::query_as(
            "SELECT type, value FROM mobile_settings \
             WHERE slug = ? AND type IS NOT NULL AND type != '' AND deleted_at IS NULL LIMIT 1",
        )
        .bind(slug)
        .fetch_optional(&state.pool)
        .await?;
        let Some((Some(t), val)) = row else {
            return Ok(json_content_list(Vec::new(), false, page));
        };
        let ids = parse_json_ids(val.as_deref());
        if ids.is_empty() {
            return Ok(json_content_list(Vec::new(), false, page));
        }
        let mapped = match t.as_str() {
            "tvshow" => "tvshow",
            _ => "movie",
        };
        (mapped, Some(ids))
    } else {
        let mapped = match content_type.as_str() {
            "tvshow" | "popular-tv-shows" => "tvshow",
            _ => "movie",
        };
        (mapped, None)
    };

    let mut rows = query_entertainments(
        &state.pool,
        ids_opt.as_deref(),
        Some(target_type),
        None,
        child_only,
        q.is_restricted,
        per_page + 1,
        offset,
    )
    .await?;

    let has_more = rows.len() as u64 > per_page;
    if has_more {
        rows.truncate(per_page as usize);
    }
    let data: Vec<Value> = rows
        .iter()
        .map(|r| format_ent_summary(r, &device_type, user_plan_id, user_plan_level, &purchased))
        .collect();

    Ok(json_content_list(data, has_more, page))
}

fn json_content_list(
    data: Vec<Value>,
    has_more: bool,
    current_page: u64,
) -> (StatusCode, Json<Value>) {
    (
        StatusCode::OK,
        Json(json!({
            "status": true,
            "data": data,
            "hasMore": has_more,
            "currentPage": current_page,
        })),
    )
}
