use std::collections::{HashMap, HashSet};

use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::{
    shared::{get_settings, pagination_bounds, storage_url, AuthUser},
    ApiError,
};

use super::{
    models::{
        ContentListV3Query, DetailsQuery, EntRow, EntertainmentListQuery, EpisodeListQuery,
        UserContext,
    },
    repository,
};

async fn resolve_user_context(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    requested_profile_id: Option<u64>,
) -> Result<UserContext, ApiError> {
    let Some(ref u) = auth else {
        return Ok(UserContext {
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

    Ok(UserContext {
        auth,
        profile_id,
        child_only,
        user_plan_id,
        user_plan_level,
        purchased,
    })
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

pub async fn get_movie_list_v3(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: EntertainmentListQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_user_context(pool, auth, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let actor_module_filter = if q.actor_id.as_deref().is_some_and(|s| !s.is_empty()) {
        let settings = get_settings(pool, &["movie", "tvshow"]).await?;
        let movie_on = settings.get("movie").and_then(|v| v.as_deref()) == Some("1");
        let tv_on = settings.get("tvshow").and_then(|v| v.as_deref()) == Some("1");
        Some((movie_on, tv_on))
    } else {
        None
    };

    let rows = repository::fetch_movies_v3(
        pool,
        &q,
        ctx.child_only,
        actor_module_filter,
        per_page,
        offset,
    )
    .await?;
    let ids: Vec<u64> = rows.iter().map(|r| r.id).collect();
    let genres_map = repository::load_genres_map(pool, &ids).await?;
    let watchlist_set = match (ctx.auth, ctx.profile_id) {
        (Some(u), Some(pid)) => {
            repository::load_watchlist_set(pool, u.id, pid, &ids, Some("movie")).await?
        }
        _ => HashSet::new(),
    };

    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            format_ent_v3(
                r,
                device_type,
                ctx.user_plan_level,
                &ctx.purchased,
                &genres_map,
                &watchlist_set,
            )
        })
        .collect();

    Ok(json!(data))
}

pub async fn get_tvshow_list(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: &EntertainmentListQuery,
    v3: bool,
) -> Result<(Vec<Value>, bool, Option<String>, u64), ApiError> {
    let ctx = resolve_user_context(pool, auth, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let mut rows = repository::fetch_tvshows(pool, q, ctx.child_only, per_page, offset).await?;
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
    let genres_map = repository::load_genres_map(pool, &ids).await?;
    let watchlist_set = match (ctx.auth, ctx.profile_id) {
        (Some(u), Some(pid)) => {
            repository::load_watchlist_set(pool, u.id, pid, &ids, Some("tvshow")).await?
        }
        _ => HashSet::new(),
    };

    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            if v3 {
                format_ent_v3(
                    r,
                    device_type,
                    ctx.user_plan_level,
                    &ctx.purchased,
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

pub async fn get_content_list_v3(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: ContentListV3Query,
) -> Result<Value, ApiError> {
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
        let row = repository::fetch_custom_section_setting(pool, normalized).await?;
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
                    return Ok(json!([]));
                }
            }
        }
    }

    let Some(btype) = base_type else {
        return Err(ApiError::BadRequest("Invalid content type."));
    };

    let ctx = resolve_user_context(pool, auth, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    if btype == "video" {
        let rows = repository::fetch_videos_v3(
            pool,
            ctx.child_only,
            q.is_restricted,
            &custom_ids,
            per_page,
            offset,
        )
        .await?;
        let data: Vec<Value> = rows
            .into_iter()
            .map(|r| {
                let (has_access, req_level) = compute_access(
                    r.access.as_deref(),
                    r.plan_id,
                    r.id,
                    "video",
                    ctx.user_plan_id,
                    &ctx.purchased,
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
        return Ok(json!(data));
    }

    let rows = repository::fetch_entertainments_v3(
        pool,
        btype,
        normalized,
        ctx.child_only,
        q.is_restricted,
        &custom_ids,
        per_page,
        offset,
    )
    .await?;
    let ids: Vec<u64> = rows.iter().map(|r| r.id).collect();
    let watchlist_set = match (ctx.auth, ctx.profile_id) {
        (Some(u), Some(pid)) => {
            repository::load_watchlist_set(pool, u.id, pid, &ids, Some(btype)).await?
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
                ctx.user_plan_id,
                &ctx.purchased,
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

    Ok(json!(data))
}

pub async fn get_episode_list(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: &EpisodeListQuery,
    v3: bool,
) -> Result<Value, ApiError> {
    let ctx = resolve_user_context(pool, auth, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = repository::fetch_episodes(pool, q, per_page, offset).await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|ep| {
            let (has_access, req_level) = compute_access(
                ep.access.as_deref(),
                ep.plan_id,
                ep.id,
                "episode",
                ctx.user_plan_id,
                &ctx.purchased,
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

    Ok(json!(data))
}

pub async fn load_entertainment_details(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    id: u64,
    expected_type: Option<&str>,
    profile_id_param: Option<u64>,
) -> Result<Value, ApiError> {
    let ctx = resolve_user_context(pool, auth, profile_id_param).await?;

    let ent = repository::fetch_entertainment_by_id(pool, id)
        .await?
        .ok_or(ApiError::NotFound)?;

    if ctx.child_only && ent.is_restricted.unwrap_or(0) == 1 {
        return Err(ApiError::Forbidden);
    }
    if let Some(exp) = expected_type {
        if ent.content_type.as_deref() != Some(exp) {
            return Err(ApiError::NotFound);
        }
    }

    let ctype = ent.content_type.as_deref().unwrap_or("movie");
    let genres_map = repository::load_genres_map(pool, &[ent.id]).await?;
    let genres = genres_map.get(&ent.id).cloned().unwrap_or_default();

    let is_watch_list = match (ctx.auth.as_ref(), ctx.profile_id) {
        (Some(u), Some(pid)) => {
            repository::load_watchlist_set(pool, u.id, pid, &[ent.id], Some(ctype))
                .await?
                .contains(&ent.id)
        }
        _ => false,
    };

    let (has_access, req_level) = compute_access(
        ent.movie_access.as_deref(),
        ent.plan_id,
        ent.id,
        ctype,
        ctx.user_plan_id,
        &ctx.purchased,
    );

    let qualities = repository::fetch_entertainment_streams(pool, ent.id).await?;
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

    let seasons = if ctype == "tvshow" {
        repository::fetch_seasons_by_entertainment(pool, ent.id).await?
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

pub async fn get_episode_details(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    id: u64,
    profile_id: Option<u64>,
) -> Result<Value, ApiError> {
    let ctx = resolve_user_context(pool, auth, profile_id).await?;

    let ep = repository::fetch_episode_by_id(pool, id)
        .await?
        .ok_or(ApiError::NotFound)?;

    if ctx.child_only && ep.is_restricted.unwrap_or(0) == 1 {
        return Err(ApiError::Forbidden);
    }

    let (has_access, req_level) = compute_access(
        ep.access.as_deref(),
        ep.plan_id,
        ep.id,
        "episode",
        ctx.user_plan_id,
        &ctx.purchased,
    );

    let qualities = repository::fetch_episode_streams(pool, ep.id).await?;
    let video_qualities: Vec<Value> = if has_access == 1 {
        qualities
            .into_iter()
            .map(|q| json!({ "id": q.id, "url_type": q.url_type, "url": q.url, "quality": q.quality }))
            .collect()
    } else {
        Vec::new()
    };

    let genres_map = repository::load_genres_map(pool, &[ep.entertainment_id]).await?;
    Ok(json!({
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
    }))
}

pub async fn get_content_details_v3(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: DetailsQuery,
) -> Result<Value, ApiError> {
    let id = q.id.ok_or(ApiError::BadRequest("id is required"))?;
    let ctype = q
        .content_type
        .as_deref()
        .ok_or(ApiError::BadRequest("type is required"))?;

    match ctype {
        "movie" | "tvshow" => {
            let data =
                load_entertainment_details(pool, auth, device_type, id, Some(ctype), q.profile_id)
                    .await?;
            Ok(json!({ "details": data }))
        }
        "episode" => {
            let data = get_episode_details(pool, auth, id, q.profile_id).await?;
            Ok(json!({ "details": data }))
        }
        "video" => {
            let ctx = resolve_user_context(pool, auth, q.profile_id).await?;
            let vid = repository::fetch_video_by_id(pool, id)
                .await?
                .ok_or(ApiError::NotFound)?;

            if ctx.child_only && vid.is_restricted.unwrap_or(0) == 1 {
                return Err(ApiError::Forbidden);
            }
            let (has_access, req_level) = compute_access(
                vid.access.as_deref(),
                vid.plan_id,
                vid.id,
                "video",
                ctx.user_plan_id,
                &ctx.purchased,
            );
            Ok(json!({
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
            }))
        }
        _ => Err(ApiError::BadRequest("Invalid content type.")),
    }
}

pub async fn get_coming_soon(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    q: EntertainmentListQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_user_context(pool, auth, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);
    let ctype = q.content_type.as_deref().unwrap_or("all");

    let mut items: Vec<Value> = Vec::new();
    if matches!(ctype, "all" | "movie" | "tvshow") {
        let rows = repository::fetch_coming_soon_entertainments(
            pool,
            ctype,
            ctx.child_only,
            q.is_restricted,
            per_page,
            offset,
        )
        .await?;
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
        let rows = repository::fetch_coming_soon_videos(
            pool,
            ctx.child_only,
            q.is_restricted,
            per_page,
            offset,
        )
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

    Ok(json!(items))
}

pub async fn get_genre_content_list(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: EntertainmentListQuery,
) -> Result<Value, ApiError> {
    let ctx = resolve_user_context(pool, auth, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = repository::fetch_genre_content(pool, &q, ctx.child_only, per_page, offset).await?;
    let ids: Vec<u64> = rows.iter().map(|r| r.id).collect();
    let genres_map = repository::load_genres_map(pool, &ids).await?;
    let watchlist_set = match (ctx.auth, ctx.profile_id) {
        (Some(u), Some(pid)) => repository::load_watchlist_set(pool, u.id, pid, &ids, None).await?,
        _ => HashSet::new(),
    };

    let data: Vec<Value> = rows
        .iter()
        .map(|r| {
            format_ent_v3(
                r,
                device_type,
                ctx.user_plan_level,
                &ctx.purchased,
                &genres_map,
                &watchlist_set,
            )
        })
        .collect();

    Ok(json!(data))
}

pub async fn get_tvshow_plan_level(pool: &MySqlPool, tvshow_id: u64) -> Result<Value, ApiError> {
    let level = repository::fetch_tvshow_plan_level(pool, tvshow_id).await?;
    Ok(json!({ "level": level.flatten() }))
}
