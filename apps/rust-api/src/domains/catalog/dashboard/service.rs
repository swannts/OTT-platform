use std::collections::{HashMap, HashSet};

use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::{
    shared::{get_settings, pagination_bounds, storage_url, AuthUser},
    ApiError,
};

use super::{
    models::{DashboardContext, DashboardQuery, EntSummaryRow},
    repository,
};

async fn resolve_ctx(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    requested_profile_id: Option<u64>,
) -> Result<DashboardContext, ApiError> {
    let Some(ref u) = auth else {
        return Ok(DashboardContext {
            auth: None,
            profile_id: None,
            child_only: false,
            user_plan_id: 0,
            user_plan_level: 0,
            purchased: HashMap::new(),
        });
    };

    let active_profile = repository::fetch_active_profile(pool, u.id, u.token_id).await?;
    let profile_id = active_profile
        .flatten()
        .filter(|pid| requested_profile_id.map_or(true, |req| req == *pid));

    let child_only = if let Some(pid) = profile_id {
        let flag = repository::fetch_is_child_profile(pool, pid, u.id).await?;
        flag.flatten().unwrap_or(0) != 0
    } else {
        false
    };

    let sub = repository::fetch_user_active_subscription(pool, u.id).await?;
    let (user_plan_id, user_plan_level) = sub.map_or((0, 0), |(pid, lvl)| (pid, lvl.unwrap_or(0)));

    let ppv_rows = repository::fetch_user_ppv_rows(pool, u.id).await?;
    let mut purchased: HashMap<String, HashSet<u64>> = HashMap::new();
    for (mid, t) in ppv_rows {
        if let Some(t) = t {
            purchased.entry(t).or_default().insert(mid);
        }
    }

    Ok(DashboardContext {
        auth,
        profile_id,
        child_only,
        user_plan_id,
        user_plan_level,
        purchased,
    })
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

async fn load_continue_watch_items(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    limit: u64,
) -> Result<Vec<Value>, ApiError> {
    let rows = repository::fetch_continue_watch_rows(pool, user_id, profile_id, limit).await?;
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

pub async fn get_trending_data(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let settings = repository::load_mobile_settings_map(pool, &["popular-movies"]).await?;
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
    let rows = repository::query_entertainments(
        pool,
        ids_opt,
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        20,
        0,
    )
    .await?;

    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            format_ent_summary(
                r,
                device_type,
                ctx.user_plan_id,
                ctx.user_plan_level,
                &ctx.purchased,
            )
        })
        .collect();
    Ok(json!(data))
}

pub async fn get_dashboard_detail_v2(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let settings =
        repository::load_mobile_settings_map(pool, &["banner", "continue-watching", "top-10"])
            .await?;
    let cw_enabled = settings
        .get("continue-watching")
        .and_then(|s| s.value.as_deref())
        == Some("1");

    let continue_watch = match (ctx.auth, ctx.profile_id, cw_enabled) {
        (Some(u), Some(pid), true) => load_continue_watch_items(pool, u.id, pid, 20).await?,
        _ => Vec::new(),
    };

    let banner_enabled = settings.get("banner").and_then(|s| s.value.as_deref()) == Some("1");
    let slider = if banner_enabled {
        let banners = repository::fetch_home_banners(pool, 10).await?;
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
    let top_rows = repository::query_entertainments(
        pool,
        Some(&top_ids),
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let top_10: Vec<Value> = top_rows
        .iter()
        .map(|r| {
            format_ent_summary(
                r,
                device_type,
                ctx.user_plan_id,
                ctx.user_plan_level,
                &ctx.purchased,
            )
        })
        .collect();
    let top_name = settings
        .get("top-10")
        .and_then(|s| s.name.clone())
        .unwrap_or_else(|| "Top 10".to_owned());

    Ok(json!({
        "slider": slider,
        "continue_watch": continue_watch,
        "top_10": {
            "name": top_name,
            "data": top_10,
        }
    }))
}

pub async fn get_dashboard_detail_data_v2(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let settings = repository::load_mobile_settings_map(
        pool,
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

    let latest_rows = repository::query_entertainments(
        pool,
        if latest_ids.is_empty() {
            None
        } else {
            Some(&latest_ids)
        },
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let pop_movie_rows = repository::query_entertainments(
        pool,
        if pop_movie_ids.is_empty() {
            None
        } else {
            Some(&pop_movie_ids)
        },
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let pop_tv_rows = repository::query_entertainments(
        pool,
        if pop_tv_ids.is_empty() {
            None
        } else {
            Some(&pop_tv_ids)
        },
        Some("tvshow"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;

    let fmt = |rows: Vec<EntSummaryRow>| -> Vec<Value> {
        rows.iter()
            .map(|r| {
                format_ent_summary(
                    r,
                    device_type,
                    ctx.user_plan_id,
                    ctx.user_plan_level,
                    &ctx.purchased,
                )
            })
            .collect()
    };

    Ok(json!({
        "based_on_likes": [],
        "based_on_views": [],
        "trending_movies": fmt(pop_movie_rows.clone()),
        "latest_movie": fmt(latest_rows),
        "popular_movie": fmt(pop_movie_rows),
        "popular_tvshow": fmt(pop_tv_rows),
        "popular_videos": [],
    }))
}

pub async fn get_dashboard_detail_v3(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let settings = repository::load_mobile_settings_map(
        pool,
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
    let continue_watch = match (ctx.auth, ctx.profile_id, cw_enabled) {
        (Some(u), Some(pid), true) => load_continue_watch_items(pool, u.id, pid, 20).await?,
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

    let top_rows = repository::query_entertainments(
        pool,
        Some(&top_ids),
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let latest_rows = repository::query_entertainments(
        pool,
        if latest_ids.is_empty() {
            None
        } else {
            Some(&latest_ids)
        },
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let pop_rows = repository::query_entertainments(
        pool,
        if pop_ids.is_empty() {
            None
        } else {
            Some(&pop_ids)
        },
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let ppv_rows = repository::query_entertainments(
        pool,
        None,
        None,
        Some("pay-per-view"),
        ctx.child_only,
        q.is_restricted,
        20,
        0,
    )
    .await?;

    let ads = repository::fetch_custom_ads(pool).await.unwrap_or_default();

    let fmt = |rows: &[EntSummaryRow]| -> Vec<Value> {
        rows.iter()
            .map(|r| {
                format_ent_summary(
                    r,
                    device_type,
                    ctx.user_plan_id,
                    ctx.user_plan_level,
                    &ctx.purchased,
                )
            })
            .collect()
    };

    let sname = |slug: &str, default: &str| -> String {
        settings
            .get(slug)
            .and_then(|s| s.name.clone())
            .unwrap_or_else(|| default.to_owned())
    };

    Ok(json!({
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
    }))
}

pub async fn get_dashboard_detail_data_v3(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let settings = repository::load_mobile_settings_map(
        pool,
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

    let trending_rows = repository::query_entertainments(
        pool,
        if pop_movie_ids.is_empty() {
            None
        } else {
            Some(&pop_movie_ids)
        },
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let tv_rows = repository::query_entertainments(
        pool,
        if pop_tv_ids.is_empty() {
            None
        } else {
            Some(&pop_tv_ids)
        },
        Some("tvshow"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let free_rows = repository::query_entertainments(
        pool,
        None,
        Some("movie"),
        Some("free"),
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;

    let genres = repository::fetch_genres(pool, 12).await?;
    let personality = repository::fetch_personalities(pool, 12).await?;
    let channels = repository::fetch_top_channels(pool, 10).await?;
    let videos = repository::fetch_popular_videos(pool, 10).await?;

    let fmt_ent = |rows: &[EntSummaryRow]| -> Vec<Value> {
        rows.iter()
            .map(|r| {
                format_ent_summary(
                    r,
                    device_type,
                    ctx.user_plan_id,
                    ctx.user_plan_level,
                    &ctx.purchased,
                )
            })
            .collect()
    };
    let sname = |slug: &str, default: &str| -> String {
        settings
            .get(slug)
            .and_then(|s| s.name.clone())
            .unwrap_or_else(|| default.to_owned())
    };

    let trending_json = fmt_ent(&trending_rows);
    Ok(json!({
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
    }))
}

pub async fn get_banner_data_v3(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let _ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let mut banner_for = q.banner_for.unwrap_or_else(|| "home".to_owned());
    if banner_for == "tvshow" {
        banner_for = "tv_show".to_owned();
    }

    let settings = repository::load_mobile_settings_map(pool, &["banner"]).await?;
    let banner_enabled = settings.get("banner").and_then(|s| s.value.as_deref()) == Some("1");
    if !banner_enabled {
        return Ok(json!([]));
    }

    let module_settings = get_settings(pool, &["movie", "tvshow", "video", "livetv"]).await?;
    let is_enabled = |k: &str| module_settings.get(k).and_then(|v| v.as_deref()) == Some("1");

    let banners = repository::fetch_banners_by_for(pool, &banner_for).await?;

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

    Ok(json!(data))
}

pub async fn get_web_continuewatch_list(
    pool: &MySqlPool,
    user: AuthUser,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let active_profile = repository::fetch_active_profile(pool, user.id, user.token_id).await?;
    let profile_id = active_profile.flatten().or(q.profile_id).unwrap_or(0);
    let items = load_continue_watch_items(pool, user.id, profile_id, 20).await?;
    Ok(json!(items))
}

pub async fn get_top_10_movie_v2(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DashboardQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let settings = repository::load_mobile_settings_map(pool, &["top-10"]).await?;
    let top_ids = parse_json_ids(settings.get("top-10").and_then(|s| s.value.as_deref()));
    let rows = repository::query_entertainments(
        pool,
        Some(&top_ids),
        Some("movie"),
        None,
        ctx.child_only,
        q.is_restricted,
        10,
        0,
    )
    .await?;
    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            format_ent_summary(
                r,
                device_type,
                ctx.user_plan_id,
                ctx.user_plan_level,
                &ctx.purchased,
            )
        })
        .collect();
    Ok(json!(data))
}

pub async fn get_pinpopup(
    pool: &MySqlPool,
    auth_user_id: u64,
    target_id: u64,
) -> Result<Value, ApiError> {
    if auth_user_id != target_id {
        return Err(ApiError::Forbidden);
    }

    let row = repository::fetch_user_pin(pool, target_id).await?;
    let Some((enabled, pin)) = row else {
        return Err(ApiError::NotFound);
    };

    Ok(json!({
        "data": {
            "is_parental_lock_enable": enabled.unwrap_or(0),
            "pin": pin,
        }
    }))
}

pub async fn get_content_list_by_type(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    content_type: String,
    q: DashboardQuery,
) -> Result<(Vec<Value>, bool, u64), ApiError> {
    let ctx = resolve_ctx(pool, auth, q.profile_id).await?;
    let (page, per_page, offset) = pagination_bounds(q.page, q.per_page, 12);

    let (target_type, ids_opt): (&str, Option<Vec<u64>>) = if content_type == "custom-section" {
        let Some(ref slug) = q.slug else {
            return Ok((Vec::new(), false, page));
        };
        let row = repository::fetch_custom_section_setting(pool, slug).await?;
        let Some((Some(t), val)) = row else {
            return Ok((Vec::new(), false, page));
        };
        let ids = parse_json_ids(val.as_deref());
        if ids.is_empty() {
            return Ok((Vec::new(), false, page));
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

    let mut rows = repository::query_entertainments(
        pool,
        ids_opt.as_deref(),
        Some(target_type),
        None,
        ctx.child_only,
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
        .map(|r| {
            format_ent_summary(
                r,
                device_type,
                ctx.user_plan_id,
                ctx.user_plan_level,
                &ctx.purchased,
            )
        })
        .collect();

    Ok((data, has_more, page))
}
