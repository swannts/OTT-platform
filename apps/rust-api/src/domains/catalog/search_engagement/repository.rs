use sqlx::{MySql, MySqlPool, QueryBuilder, Transaction};

use super::models::{
    ChannelSearchRow, ContinueWatchRow, EntertainmentSearchRow, PopularSearchRow, RatingListQuery,
    ReviewRow, SearchHistoryRow, SearchListQuery, VideoSearchRow, WatchlistRow,
};

pub async fn fetch_active_profile(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
) -> Result<Option<Option<u64>>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? LIMIT 1",
    )
    .bind(user_id)
    .bind(token_id)
    .fetch_optional(pool)
    .await
}

pub async fn fetch_is_child_profile(
    pool: &MySqlPool,
    profile_id: u64,
    user_id: u64,
) -> Result<Option<Option<i8>>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT is_child_profile FROM user_multi_profiles WHERE id = ? AND user_id = ? LIMIT 1",
    )
    .bind(profile_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

pub async fn fetch_user_active_plan_id(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT plan_id FROM subscriptions WHERE user_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

pub async fn fetch_user_ppv_rows(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<(u64, Option<String>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT movie_id, type FROM pay_per_views \
         WHERE user_id = ? AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await
}

pub async fn query_watchlist_rows(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    content_type: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<WatchlistRow>, sqlx::Error> {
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

    qb.build_query_as::<WatchlistRow>().fetch_all(pool).await
}

pub async fn video_exists(
    tx: &mut Transaction<'_, MySql>,
    video_id: u64,
) -> Result<bool, sqlx::Error> {
    let exists: Option<u64> =
        sqlx::query_scalar("SELECT id FROM videos WHERE id = ? AND deleted_at IS NULL LIMIT 1")
            .bind(video_id)
            .fetch_optional(&mut **tx)
            .await?;
    Ok(exists.is_some())
}

pub async fn fetch_entertainment_type(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
) -> Result<Option<Option<String>>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT type FROM entertainments WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(ent_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn lock_watchlist_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
    profile_id: u64,
    ctype: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM watchlists \
         WHERE entertainment_id = ? AND user_id = ? AND profile_id = ? AND type = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user_id)
    .bind(profile_id)
    .bind(ctype)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn restore_watchlist_entry(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE watchlists SET deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_watchlist_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
    profile_id: u64,
    ctype: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO watchlists (entertainment_id, user_id, profile_id, type, created_at, updated_at) \
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ent_id)
    .bind(user_id)
    .bind(profile_id)
    .bind(ctype)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn delete_watchlist_by_ids(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    profile_id: u64,
    ids: &[u64],
) -> Result<u64, sqlx::Error> {
    let mut del_by_id = QueryBuilder::<MySql>::new("DELETE FROM watchlists WHERE user_id = ");
    del_by_id.push_bind(user_id);
    del_by_id.push(" AND profile_id = ").push_bind(profile_id);
    del_by_id.push(" AND id IN (");
    let mut sep = del_by_id.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let res = del_by_id.build().execute(&mut **tx).await?;
    Ok(res.rows_affected())
}

pub async fn delete_watchlist_by_ent_ids(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    profile_id: u64,
    content_type: Option<&str>,
    ids: &[u64],
) -> Result<u64, sqlx::Error> {
    let mut del_by_ent = QueryBuilder::<MySql>::new("DELETE FROM watchlists WHERE user_id = ");
    del_by_ent.push_bind(user_id);
    del_by_ent.push(" AND profile_id = ").push_bind(profile_id);
    if let Some(ctype) = content_type {
        if !ctype.is_empty() {
            del_by_ent.push(" AND type = ").push_bind(ctype);
        }
    }
    del_by_ent.push(" AND entertainment_id IN (");
    let mut sep = del_by_ent.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let res = del_by_ent.build().execute(&mut **tx).await?;
    Ok(res.rows_affected())
}

pub async fn delete_watchlist_single(
    tx: &mut Transaction<'_, MySql>,
    entertainment_id: u64,
    user_id: u64,
    profile_id: u64,
    content_type: Option<&str>,
) -> Result<u64, sqlx::Error> {
    let res = if let Some(ctype) = content_type {
        sqlx::query(
            "DELETE FROM watchlists WHERE entertainment_id = ? AND user_id = ? AND profile_id = ? AND type = ?",
        )
        .bind(entertainment_id)
        .bind(user_id)
        .bind(profile_id)
        .bind(ctype)
        .execute(&mut **tx)
        .await?
    } else {
        sqlx::query(
            "DELETE FROM watchlists WHERE entertainment_id = ? AND user_id = ? AND profile_id = ?",
        )
        .bind(entertainment_id)
        .bind(user_id)
        .bind(profile_id)
        .execute(&mut **tx)
        .await?
    };
    Ok(res.rows_affected())
}

pub async fn query_continuewatch(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    per_page: u64,
    offset: u64,
) -> Result<Vec<ContinueWatchRow>, sqlx::Error> {
    sqlx::query_as(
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
    .await
}

pub async fn lock_continuewatch_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
    etype: &str,
    profile_id: u64,
    episode_id: Option<u64>,
) -> Result<Option<u64>, sqlx::Error> {
    if let Some(ep_id) = episode_id {
        sqlx::query_scalar(
            "SELECT id FROM continue_watches \
             WHERE entertainment_id = ? AND user_id = ? AND entertainment_type = ? \
               AND profile_id = ? AND episode_id = ? \
             LIMIT 1 FOR UPDATE",
        )
        .bind(ent_id)
        .bind(user_id)
        .bind(etype)
        .bind(profile_id)
        .bind(ep_id)
        .fetch_optional(&mut **tx)
        .await
    } else {
        sqlx::query_scalar(
            "SELECT id FROM continue_watches \
             WHERE entertainment_id = ? AND user_id = ? AND entertainment_type = ? \
               AND profile_id = ? AND episode_id IS NULL \
             LIMIT 1 FOR UPDATE",
        )
        .bind(ent_id)
        .bind(user_id)
        .bind(etype)
        .bind(profile_id)
        .fetch_optional(&mut **tx)
        .await
    }
}

pub async fn update_continuewatch_entry(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
    watched_time: &str,
    total_watched_time: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE continue_watches \
         SET watched_time = ?, total_watched_time = ?, deleted_at = NULL, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(watched_time)
    .bind(total_watched_time)
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_continuewatch_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
    etype: &str,
    profile_id: u64,
    episode_id: Option<u64>,
    watched_time: &str,
    total_watched_time: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO continue_watches \
         (entertainment_id, user_id, entertainment_type, profile_id, episode_id, watched_time, total_watched_time, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ent_id)
    .bind(user_id)
    .bind(etype)
    .bind(profile_id)
    .bind(episode_id)
    .bind(watched_time)
    .bind(total_watched_time)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn delete_continuewatch_by_ids(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    profile_id: u64,
    ids: &[u64],
) -> Result<u64, sqlx::Error> {
    let mut del_by_id = QueryBuilder::<MySql>::new("DELETE FROM continue_watches WHERE user_id = ");
    del_by_id.push_bind(user_id);
    del_by_id.push(" AND profile_id = ").push_bind(profile_id);
    del_by_id.push(" AND id IN (");
    let mut sep = del_by_id.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let res = del_by_id.build().execute(&mut **tx).await?;
    Ok(res.rows_affected())
}

pub async fn delete_continuewatch_by_ent_ids(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    profile_id: u64,
    episode_id: Option<u64>,
    entertainment_type: Option<&str>,
    ids: &[u64],
) -> Result<(), sqlx::Error> {
    let mut del_by_ent =
        QueryBuilder::<MySql>::new("DELETE FROM continue_watches WHERE user_id = ");
    del_by_ent.push_bind(user_id);
    del_by_ent.push(" AND profile_id = ").push_bind(profile_id);
    if let Some(ep_id) = episode_id {
        del_by_ent.push(" AND episode_id = ").push_bind(ep_id);
    }
    if let Some(raw_type) = entertainment_type {
        if !raw_type.is_empty() {
            let etype = if raw_type == "episode" {
                "tvshow"
            } else {
                raw_type
            };
            del_by_ent
                .push(" AND entertainment_type = ")
                .push_bind(etype);
        }
    }
    del_by_ent.push(" AND entertainment_id IN (");
    let mut sep = del_by_ent.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    let _ = del_by_ent.build().execute(&mut **tx).await?;
    Ok(())
}

pub async fn fetch_reviews(
    pool: &MySqlPool,
    q: &RatingListQuery,
    per_page: u64,
    offset: u64,
) -> Result<Vec<ReviewRow>, sqlx::Error> {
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

    qb.build_query_as::<ReviewRow>().fetch_all(pool).await
}

pub async fn lock_user_review_for_entertainment(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    ent_id: u64,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM reviews WHERE user_id = ? AND entertainment_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(user_id)
    .bind(ent_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_review_and_restore(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
    rating: f64,
    review: Option<&str>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE reviews SET rating = ?, review = ?, deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(rating)
    .bind(review)
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_review(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    ent_id: u64,
    rating: f64,
    review: Option<&str>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO reviews (user_id, entertainment_id, rating, review, created_at, updated_at) \
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(ent_id)
    .bind(rating)
    .bind(review)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_review_owner(
    tx: &mut Transaction<'_, MySql>,
    review_id: u64,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT user_id FROM reviews WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(review_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_review_rating(
    tx: &mut Transaction<'_, MySql>,
    review_id: u64,
    rating: f64,
) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE reviews SET rating = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(rating)
        .bind(review_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn update_review_text(
    tx: &mut Transaction<'_, MySql>,
    review_id: u64,
    review_text: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE reviews SET review = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(review_text)
        .bind(review_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn lock_review_owner_and_ent(
    tx: &mut Transaction<'_, MySql>,
    review_id: u64,
) -> Result<Option<(u64, u64)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT user_id, entertainment_id FROM reviews WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(review_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn soft_delete_review(
    tx: &mut Transaction<'_, MySql>,
    review_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE reviews SET deleted_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(review_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn count_entertainment_reviews(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM reviews WHERE entertainment_id = ? AND deleted_at IS NULL",
    )
    .bind(ent_id)
    .fetch_one(&mut **tx)
    .await
}

pub async fn lock_like_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM likes WHERE entertainment_id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_like_entry(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
    is_like: i8,
    profile_id: u64,
    ctype: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE likes SET is_like = ?, profile_id = ?, type = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(is_like)
    .bind(profile_id)
    .bind(ctype)
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_like_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
    profile_id: u64,
    ctype: &str,
    is_like: i8,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO likes (entertainment_id, user_id, profile_id, type, is_like, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ent_id)
    .bind(user_id)
    .bind(profile_id)
    .bind(ctype)
    .bind(is_like)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn fetch_entertainment_release_date(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
) -> Result<Option<Option<String>>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT CAST(release_date AS CHAR) FROM entertainments WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(ent_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn lock_reminder_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
    profile_id: u64,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM user_reminders WHERE entertainment_id = ? AND user_id = ? AND profile_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user_id)
    .bind(profile_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_reminder_entry(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
    release_date: Option<&str>,
    is_remind: i8,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE user_reminders SET release_date = ?, is_remind = ?, deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(release_date)
    .bind(is_remind)
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_reminder_entry(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
    profile_id: u64,
    release_date: Option<&str>,
    is_remind: i8,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO user_reminders (entertainment_id, user_id, profile_id, release_date, is_remind, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ent_id)
    .bind(user_id)
    .bind(profile_id)
    .bind(release_date)
    .bind(is_remind)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn delete_reminders_by_ent_ids(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    ids: &[u64],
) -> Result<(), sqlx::Error> {
    let mut qb = QueryBuilder::<MySql>::new("DELETE FROM user_reminders WHERE user_id = ");
    qb.push_bind(user_id);
    qb.push(" AND entertainment_id IN (");
    let mut sep = qb.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    qb.build().execute(&mut **tx).await?;
    Ok(())
}

pub async fn lock_entertainment_view(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM entertainment_views WHERE entertainment_id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ent_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn insert_entertainment_view(
    tx: &mut Transaction<'_, MySql>,
    ent_id: u64,
    user_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO entertainment_views (entertainment_id, user_id, created_at, updated_at) \
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ent_id)
    .bind(user_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn fetch_search_list_movies(
    pool: &MySqlPool,
    q: &SearchListQuery,
    child_only: bool,
    per_page: u64,
    offset: u64,
) -> Result<Vec<EntertainmentSearchRow>, sqlx::Error> {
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

    qb.build_query_as::<EntertainmentSearchRow>()
        .fetch_all(pool)
        .await
}

pub async fn fetch_search_history_list(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    search: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<SearchHistoryRow>, sqlx::Error> {
    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT id, user_id, profile_id, search_query, search_id, type AS content_type \
         FROM user_search_histories WHERE user_id = ",
    );
    qb.push_bind(user_id);
    qb.push(" AND profile_id = ").push_bind(profile_id);
    if let Some(s) = search {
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

    qb.build_query_as::<SearchHistoryRow>()
        .fetch_all(pool)
        .await
}

pub async fn fetch_popular_searches(
    pool: &MySqlPool,
    child_only: bool,
    per_page: u64,
) -> Result<Vec<PopularSearchRow>, sqlx::Error> {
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

    qb.build_query_as::<PopularSearchRow>()
        .fetch_all(pool)
        .await
}

pub async fn search_history_exists(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    search_term: &str,
) -> Result<bool, sqlx::Error> {
    let exists: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_search_histories WHERE user_id = ? AND profile_id = ? AND search_query = ? LIMIT 1",
    )
    .bind(user_id)
    .bind(profile_id)
    .bind(search_term)
    .fetch_optional(pool)
    .await?;
    Ok(exists.is_some())
}

pub async fn find_first_entertainment_match(
    pool: &MySqlPool,
    search_term: &str,
) -> Result<Option<(u64, Option<String>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, type FROM entertainments WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(format!("%{search_term}%"))
    .fetch_optional(pool)
    .await
}

pub async fn find_first_video_match(
    pool: &MySqlPool,
    search_term: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar("SELECT id FROM videos WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1")
        .bind(format!("%{search_term}%"))
        .fetch_optional(pool)
        .await
}

pub async fn insert_search_history(
    pool: &MySqlPool,
    user_id: u64,
    search_term: &str,
    profile_id: u64,
    search_id: Option<u64>,
    search_type: Option<&str>,
) -> Result<(), sqlx::Error> {
    let _ = sqlx::query(
        "INSERT INTO user_search_histories (user_id, search_query, profile_id, search_id, type, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(search_term)
    .bind(profile_id)
    .bind(search_id)
    .bind(search_type)
    .execute(pool)
    .await;
    Ok(())
}

#[allow(clippy::too_many_arguments)]
pub async fn fetch_search_entertainments(
    pool: &MySqlPool,
    ent_type: &str,
    child_only: bool,
    is_restricted: Option<i8>,
    search_term: &str,
    language: Option<&str>,
    access: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<EntertainmentSearchRow>, sqlx::Error> {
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
    } else if let Some(r) = is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    if !search_term.is_empty() {
        qb.push(" AND (e.name LIKE ")
            .push_bind(format!("%{search_term}%"))
            .push(" OR EXISTS (SELECT 1 FROM entertainment_gener_mapping egm JOIN genres g ON g.id = egm.genre_id WHERE egm.entertainment_id = e.id AND g.name LIKE ")
            .push_bind(format!("%{search_term}%"))
            .push("))");
    }
    if let Some(lang) = language {
        if !lang.is_empty() {
            qb.push(" AND e.language = ").push_bind(lang);
        }
    }
    if let Some(acc) = access {
        if !acc.is_empty() {
            qb.push(" AND e.movie_access = ").push_bind(acc);
        }
    }
    qb.push(" ORDER BY e.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    qb.build_query_as::<EntertainmentSearchRow>()
        .fetch_all(pool)
        .await
}

pub async fn fetch_search_videos(
    pool: &MySqlPool,
    child_only: bool,
    search_term: &str,
    per_page: u64,
    offset: u64,
) -> Result<Vec<VideoSearchRow>, sqlx::Error> {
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

    qb.build_query_as::<VideoSearchRow>().fetch_all(pool).await
}

pub async fn fetch_search_channels(
    pool: &MySqlPool,
    search_term: &str,
    per_page: u64,
    offset: u64,
) -> Result<Vec<ChannelSearchRow>, sqlx::Error> {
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

    qb.build_query_as::<ChannelSearchRow>()
        .fetch_all(pool)
        .await
}

pub async fn lock_search_history_entry(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    profile_id: u64,
    search_query: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM user_search_histories \
         WHERE user_id = ? AND profile_id = ? AND search_query = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(user_id)
    .bind(profile_id)
    .bind(search_query)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn find_first_entertainment_match_tx(
    tx: &mut Transaction<'_, MySql>,
    search_query: &str,
) -> Result<Option<(u64, Option<String>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, type FROM entertainments WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(format!("%{search_query}%"))
    .fetch_optional(&mut **tx)
    .await
}

pub async fn find_first_video_match_tx(
    tx: &mut Transaction<'_, MySql>,
    search_query: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar("SELECT id FROM videos WHERE name LIKE ? AND deleted_at IS NULL LIMIT 1")
        .bind(format!("%{search_query}%"))
        .fetch_optional(&mut **tx)
        .await
}

pub async fn insert_search_history_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    search_query: &str,
    profile_id: u64,
    search_id: Option<u64>,
    ctype: Option<&str>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO user_search_histories \
         (user_id, search_query, profile_id, search_id, type, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(search_query)
    .bind(profile_id)
    .bind(search_id)
    .bind(ctype)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn clear_search_history(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    profile_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query("DELETE FROM user_search_histories WHERE user_id = ? AND profile_id = ?")
        .bind(user_id)
        .bind(profile_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn delete_search_history_entry(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
    user_id: u64,
    profile_id: u64,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "DELETE FROM user_search_histories WHERE id = ? AND user_id = ? AND profile_id = ?",
    )
    .bind(id)
    .bind(user_id)
    .bind(profile_id)
    .execute(&mut **tx)
    .await?;
    Ok(res.rows_affected())
}
