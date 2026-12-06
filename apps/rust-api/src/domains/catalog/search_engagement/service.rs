use std::collections::{HashMap, HashSet};

use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::{
    shared::{pagination_bounds, storage_url, AuthUser},
    ApiError,
};

use super::{
    models::{
        DeleteIdPayload, DeleteIdsPayload, DeleteSearchQuery, RatingListQuery,
        RemoveWatchlistQuery, SaveContinueWatchPayload, SaveLikesPayload, SaveRatingPayload,
        SaveReminderPayload, SaveSearchPayload, SaveViewPayload, SaveWatchlistPayload,
        SearchListQuery, UpdateRatingPayload, WatchlistQuery,
    },
    repository,
};

async fn resolve_active_profile(
    pool: &MySqlPool,
    user: &AuthUser,
    requested_profile_id: Option<u64>,
) -> Result<u64, ApiError> {
    let active = repository::fetch_active_profile(pool, user.id, user.token_id).await?;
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
    let flag = repository::fetch_is_child_profile(pool, profile_id, user_id).await?;
    Ok(flag.flatten().unwrap_or(0) != 0)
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
    let plan_id = repository::fetch_user_active_plan_id(pool, user_id).await?;
    let rows = repository::fetch_user_ppv_rows(pool, user_id).await?;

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

pub async fn get_watch_list(
    pool: &MySqlPool,
    user: AuthUser,
    q: WatchlistQuery,
) -> Result<Value, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = repository::query_watchlist_rows(
        pool,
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

    Ok(json!(data))
}

pub async fn get_watch_list_v3(
    pool: &MySqlPool,
    user: AuthUser,
    device_type: &str,
    q: WatchlistQuery,
) -> Result<Value, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);
    let (user_plan_id, purchased) = user_plan_and_purchases(pool, user.id).await?;

    let rows = repository::query_watchlist_rows(
        pool,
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

    Ok(json!(data))
}

pub async fn save_watchlist(
    pool: &MySqlPool,
    user: AuthUser,
    payload: SaveWatchlistPayload,
) -> Result<(), ApiError> {
    let profile_id = resolve_active_profile(pool, &user, payload.profile_id).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;

    let mut tx = pool.begin().await?;
    let ctype = if payload.content_type.as_deref() == Some("video") {
        if !repository::video_exists(&mut tx, ent_id).await? {
            return Err(ApiError::NotFound);
        }
        "video".to_owned()
    } else {
        let Some(db_type) = repository::fetch_entertainment_type(&mut tx, ent_id).await? else {
            return Err(ApiError::NotFound);
        };
        payload
            .entertainment_type
            .filter(|s| !s.trim().is_empty())
            .or(db_type)
            .unwrap_or_else(|| "movie".to_owned())
    };

    let existing =
        repository::lock_watchlist_entry(&mut tx, ent_id, user.id, profile_id, &ctype).await?;
    if let Some(id) = existing {
        repository::restore_watchlist_entry(&mut tx, id).await?;
    } else {
        repository::insert_watchlist_entry(&mut tx, ent_id, user.id, profile_id, &ctype).await?;
    }

    tx.commit().await?;
    Ok(())
}

pub async fn delete_watchlist(
    pool: &MySqlPool,
    user: AuthUser,
    payload: DeleteIdsPayload,
) -> Result<(), ApiError> {
    let profile_id = resolve_active_profile(pool, &user, payload.profile_id).await?;
    let ids = parse_id_list(payload.id.as_ref());
    if ids.is_empty() {
        return Err(ApiError::BadRequest("id is required"));
    }

    let mut tx = pool.begin().await?;
    let affected = repository::delete_watchlist_by_ids(&mut tx, user.id, profile_id, &ids).await?;
    if affected == 0 {
        let affected2 = repository::delete_watchlist_by_ent_ids(
            &mut tx,
            user.id,
            profile_id,
            payload.content_type.as_deref(),
            &ids,
        )
        .await?;
        if affected2 == 0 {
            return Err(ApiError::NotFound);
        }
    }

    tx.commit().await?;
    Ok(())
}

pub async fn remove_watchlist(
    pool: &MySqlPool,
    user: AuthUser,
    entertainment_id: u64,
    q: RemoveWatchlistQuery,
) -> Result<(), ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;

    let mut tx = pool.begin().await?;
    let affected = repository::delete_watchlist_single(
        &mut tx,
        entertainment_id,
        user.id,
        profile_id,
        q.content_type.as_deref(),
    )
    .await?;

    if affected == 0 {
        return Err(ApiError::NotFound);
    }
    tx.commit().await?;
    Ok(())
}

pub async fn get_continuewatch_list(
    pool: &MySqlPool,
    user: AuthUser,
    q: WatchlistQuery,
) -> Result<Value, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = repository::query_continuewatch(pool, user.id, profile_id, per_page, offset).await?;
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

    Ok(json!(data))
}

pub async fn get_continuewatch_list_v3(
    pool: &MySqlPool,
    user: AuthUser,
    q: WatchlistQuery,
) -> Result<Value, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = repository::query_continuewatch(pool, user.id, profile_id, per_page, offset).await?;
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

    Ok(json!(data))
}

pub async fn save_continuewatch(
    pool: &MySqlPool,
    user: AuthUser,
    payload: SaveContinueWatchPayload,
) -> Result<(), ApiError> {
    let watched = payload.watched_time.as_deref().unwrap_or("");
    if watched.is_empty() || watched == "00:00:00" {
        return Ok(());
    }

    let profile_id = resolve_active_profile(pool, &user, payload.profile_id).await?;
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

    let mut tx = pool.begin().await?;
    let existing = repository::lock_continuewatch_entry(
        &mut tx,
        ent_id,
        user.id,
        etype,
        profile_id,
        payload.episode_id,
    )
    .await?;

    if let Some(id) = existing {
        repository::update_continuewatch_entry(&mut tx, id, watched, total_watched).await?;
    } else {
        repository::insert_continuewatch_entry(
            &mut tx,
            ent_id,
            user.id,
            etype,
            profile_id,
            payload.episode_id,
            watched,
            total_watched,
        )
        .await?;
    }

    tx.commit().await?;
    Ok(())
}

pub async fn delete_continuewatch(
    pool: &MySqlPool,
    user: AuthUser,
    payload: DeleteIdsPayload,
) -> Result<(), ApiError> {
    let profile_id = resolve_active_profile(pool, &user, payload.profile_id).await?;
    let ids = parse_id_list(payload.id.as_ref());
    if ids.is_empty() {
        return Ok(());
    }

    let mut tx = pool.begin().await?;
    let affected =
        repository::delete_continuewatch_by_ids(&mut tx, user.id, profile_id, &ids).await?;

    if affected == 0 {
        repository::delete_continuewatch_by_ent_ids(
            &mut tx,
            user.id,
            profile_id,
            payload.episode_id,
            payload.entertainment_type.as_deref(),
            &ids,
        )
        .await?;
    }

    tx.commit().await?;
    Ok(())
}

pub async fn get_rating(pool: &MySqlPool, q: RatingListQuery) -> Result<Value, ApiError> {
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);
    let rows = repository::fetch_reviews(pool, &q, per_page, offset).await?;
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

    Ok(json!(data))
}

pub async fn save_rating(
    pool: &MySqlPool,
    user: AuthUser,
    payload: SaveRatingPayload,
) -> Result<&'static str, ApiError> {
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

    let mut tx = pool.begin().await?;
    let existing = repository::lock_user_review_for_entertainment(&mut tx, user.id, ent_id).await?;

    let msg = if let Some(id) = existing {
        repository::update_review_and_restore(&mut tx, id, rating, payload.review.as_deref())
            .await?;
        "Rating updated successfully."
    } else {
        repository::insert_review(&mut tx, user.id, ent_id, rating, payload.review.as_deref())
            .await?;
        "Rating added successfully."
    };

    tx.commit().await?;
    Ok(msg)
}

pub async fn update_rating(
    pool: &MySqlPool,
    user: AuthUser,
    payload: UpdateRatingPayload,
) -> Result<Value, ApiError> {
    let review_id = payload.id.ok_or(ApiError::BadRequest("id is required"))?;

    let mut tx = pool.begin().await?;
    let owner = repository::lock_review_owner(&mut tx, review_id).await?;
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
        repository::update_review_rating(&mut tx, review_id, rating).await?;
    }
    if let Some(ref review_text) = payload.review {
        repository::update_review_text(&mut tx, review_id, review_text).await?;
    }

    tx.commit().await?;
    Ok(json!({ "id": review_id, "rating": payload.rating, "review": payload.review }))
}

pub async fn delete_rating(
    pool: &MySqlPool,
    user: AuthUser,
    payload: DeleteIdPayload,
) -> Result<i64, ApiError> {
    let ids = parse_id_list(payload.id.as_ref());
    let review_id = ids
        .into_iter()
        .next()
        .ok_or(ApiError::BadRequest("id is required"))?;

    let mut tx = pool.begin().await?;
    let row = repository::lock_review_owner_and_ent(&mut tx, review_id).await?;
    let Some((owner_id, ent_id)) = row else {
        return Err(ApiError::NotFound);
    };
    if owner_id != user.id {
        return Err(ApiError::Forbidden);
    }

    repository::soft_delete_review(&mut tx, review_id).await?;
    let rating_count = repository::count_entertainment_reviews(&mut tx, ent_id).await?;
    tx.commit().await?;
    Ok(rating_count)
}

pub async fn save_likes(
    pool: &MySqlPool,
    user: AuthUser,
    payload: SaveLikesPayload,
) -> Result<&'static str, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, payload.profile_id).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;
    let is_like = payload.is_like.unwrap_or(1);
    let ctype = payload.content_type.as_deref().unwrap_or("movie");

    let mut tx = pool.begin().await?;
    let existing = repository::lock_like_entry(&mut tx, ent_id, user.id).await?;

    if let Some(id) = existing {
        repository::update_like_entry(&mut tx, id, is_like, profile_id, ctype).await?;
    } else {
        repository::insert_like_entry(&mut tx, ent_id, user.id, profile_id, ctype, is_like).await?;
    }

    tx.commit().await?;
    let msg = if is_like == 1 {
        "Liked successfully."
    } else {
        "Unliked successfully."
    };
    Ok(msg)
}

pub async fn save_reminder(
    pool: &MySqlPool,
    user: AuthUser,
    payload: SaveReminderPayload,
) -> Result<&'static str, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, payload.profile_id).await?;
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;

    let mut tx = pool.begin().await?;
    let ent_release = repository::fetch_entertainment_release_date(&mut tx, ent_id).await?;

    let release_date = payload.release_date.or_else(|| ent_release.flatten());
    let is_remind = payload.is_remind.unwrap_or(1);

    let existing = repository::lock_reminder_entry(&mut tx, ent_id, user.id, profile_id).await?;

    let msg = if let Some(id) = existing {
        repository::update_reminder_entry(&mut tx, id, release_date.as_deref(), is_remind).await?;
        "Reminder updated successfully."
    } else {
        repository::insert_reminder_entry(
            &mut tx,
            ent_id,
            user.id,
            profile_id,
            release_date.as_deref(),
            is_remind,
        )
        .await?;
        "Reminder added successfully."
    };

    tx.commit().await?;
    Ok(msg)
}

pub async fn delete_reminder(
    pool: &MySqlPool,
    user: AuthUser,
    payload: DeleteIdPayload,
) -> Result<(), ApiError> {
    let ids = parse_id_list(payload.id.as_ref());
    if ids.is_empty() {
        return Err(ApiError::BadRequest("id is required"));
    }

    let mut tx = pool.begin().await?;
    repository::delete_reminders_by_ent_ids(&mut tx, user.id, &ids).await?;
    tx.commit().await?;
    Ok(())
}

pub async fn save_entertainment_views(
    pool: &MySqlPool,
    user: AuthUser,
    payload: SaveViewPayload,
) -> Result<&'static str, ApiError> {
    let ent_id = payload
        .entertainment_id
        .ok_or(ApiError::BadRequest("entertainment_id is required"))?;

    let mut tx = pool.begin().await?;
    let existing = repository::lock_entertainment_view(&mut tx, ent_id, user.id).await?;

    if existing.is_some() {
        tx.commit().await?;
        return Ok("Already viewed.");
    }

    repository::insert_entertainment_view(&mut tx, ent_id, user.id).await?;
    tx.commit().await?;
    Ok("View added successfully.")
}

pub async fn get_search_list(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    q: SearchListQuery,
) -> Result<Value, ApiError> {
    let mut child_only = false;
    if let Some(ref u) = auth {
        if let Ok(pid) = resolve_active_profile(pool, u, q.profile_id).await {
            child_only = is_child_profile(pool, u.id, pid).await?;
        }
    }
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = repository::fetch_search_list_movies(pool, &q, child_only, per_page, offset).await?;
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

    Ok(json!(data))
}

pub async fn get_search_history_list_v3(
    pool: &MySqlPool,
    user: AuthUser,
    q: SearchListQuery,
) -> Result<Value, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows = repository::fetch_search_history_list(
        pool,
        user.id,
        profile_id,
        q.search.as_deref(),
        per_page,
        offset,
    )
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

    Ok(json!(data))
}

pub async fn get_popular_search_list_v3(
    pool: &MySqlPool,
    user: AuthUser,
    q: SearchListQuery,
) -> Result<Value, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;
    let child_only = is_child_profile(pool, user.id, profile_id).await?;
    let per_page = q.per_page.unwrap_or(5).clamp(1, 50);

    let rows = repository::fetch_popular_searches(pool, child_only, per_page).await?;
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

    Ok(json!(data))
}

pub async fn run_search_v3(
    pool: &MySqlPool,
    auth: Option<AuthUser>,
    device_type: &str,
    q: &SearchListQuery,
    log_history: bool,
) -> Result<Value, ApiError> {
    let mut child_only = false;
    let mut active_profile_id: Option<u64> = None;
    if let Some(ref u) = auth {
        if let Ok(pid) = resolve_active_profile(pool, u, q.profile_id).await {
            active_profile_id = Some(pid);
            child_only = is_child_profile(pool, u.id, pid).await?;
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
            if !repository::search_history_exists(pool, u.id, pid, search_term).await? {
                let ent = repository::find_first_entertainment_match(pool, search_term).await?;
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
                        let vid = repository::find_first_video_match(pool, search_term).await?;
                        (vid, vid.map(|_| "video"))
                    }
                };
                let _ = repository::insert_search_history(pool, u.id, search_term, pid, sid, stype)
                    .await;
            }
        }
    }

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
        let rows = repository::fetch_search_entertainments(
            pool,
            ent_type,
            child_only,
            q.is_restricted,
            search_term,
            q.language.as_deref(),
            q.access.as_deref(),
            per_page,
            offset,
        )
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
        let rows = repository::fetch_search_videos(pool, child_only, search_term, per_page, offset)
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
        let rows = repository::fetch_search_channels(pool, search_term, per_page, offset).await?;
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

pub async fn save_search(
    pool: &MySqlPool,
    user: AuthUser,
    payload: SaveSearchPayload,
) -> Result<(), ApiError> {
    let profile_id = resolve_active_profile(pool, &user, payload.profile_id).await?;
    let search_query = payload
        .search_query
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty() && s.len() <= 200)
        .ok_or(ApiError::BadRequest(
            "search_query is required (max 200 chars)",
        ))?;

    let mut tx = pool.begin().await?;
    let existing =
        repository::lock_search_history_entry(&mut tx, user.id, profile_id, search_query).await?;

    if existing.is_none() {
        let ent = repository::find_first_entertainment_match_tx(&mut tx, search_query).await?;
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
                let vid = repository::find_first_video_match_tx(&mut tx, search_query).await?;
                match vid {
                    Some(id) => (Some(id), Some("video".to_owned())),
                    None => (payload.search_id, payload.content_type),
                }
            }
        };

        repository::insert_search_history_tx(
            &mut tx,
            user.id,
            search_query,
            profile_id,
            search_id,
            ctype.as_deref(),
        )
        .await?;
    }

    tx.commit().await?;
    Ok(())
}

pub async fn delete_search(
    pool: &MySqlPool,
    user: AuthUser,
    q: DeleteSearchQuery,
) -> Result<&'static str, ApiError> {
    let profile_id = resolve_active_profile(pool, &user, q.profile_id).await?;

    let mut tx = pool.begin().await?;
    if q.action_type.as_deref() == Some("clear_all") {
        repository::clear_search_history(&mut tx, user.id, profile_id).await?;
        tx.commit().await?;
        return Ok("Search history cleared.");
    }

    let id = q.id.ok_or(ApiError::BadRequest("id is required"))?;
    let affected =
        repository::delete_search_history_entry(&mut tx, id, user.id, profile_id).await?;

    if affected == 0 {
        return Err(ApiError::NotFound);
    }
    tx.commit().await?;
    Ok("Deleted successfully.")
}
