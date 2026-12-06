use std::collections::HashMap;

use sqlx::{MySql, MySqlPool, QueryBuilder};

use super::models::{
    BannerRow, ChannelSummaryRow, ContinueWatchRow, CustomAdRow, EntSummaryRow, GenreRow,
    MobileSettingRow, PersonalityRow, VideoSummaryRow,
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

pub async fn fetch_user_active_subscription(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<(u64, Option<i64>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT s.plan_id, p.level \
         FROM subscriptions s \
         LEFT JOIN plan p ON p.id = s.plan_id \
         WHERE s.user_id = ? AND s.status = 'active' \
         ORDER BY s.id DESC LIMIT 1",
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

#[allow(clippy::too_many_arguments)]
pub async fn query_entertainments(
    pool: &MySqlPool,
    ids: Option<&[u64]>,
    content_type: Option<&str>,
    access: Option<&str>,
    child_only: bool,
    is_restricted: Option<i8>,
    limit: u64,
    offset: u64,
) -> Result<Vec<EntSummaryRow>, sqlx::Error> {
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

    qb.build_query_as::<EntSummaryRow>().fetch_all(pool).await
}

pub async fn load_mobile_settings_map(
    pool: &MySqlPool,
    slugs: &[&str],
) -> Result<HashMap<String, MobileSettingRow>, sqlx::Error> {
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

pub async fn fetch_continue_watch_rows(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    limit: u64,
) -> Result<Vec<ContinueWatchRow>, sqlx::Error> {
    sqlx::query_as(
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
    .await
}

pub async fn fetch_home_banners(
    pool: &MySqlPool,
    limit: u64,
) -> Result<Vec<BannerRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, banner_for, type, type_id, type_name, type_name_bn, title, \
                description, description_bn, poster_url, poster_tv_url, file_url, click_url \
         FROM banners WHERE deleted_at IS NULL AND status = 1 AND banner_for = 'home' \
         ORDER BY id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await
}

pub async fn fetch_banners_by_for(
    pool: &MySqlPool,
    banner_for: &str,
) -> Result<Vec<BannerRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, banner_for, type, type_id, type_name, type_name_bn, title, \
                description, description_bn, poster_url, poster_tv_url, file_url, click_url \
         FROM banners WHERE deleted_at IS NULL AND status = 1 AND banner_for = ? \
         ORDER BY updated_at DESC, created_at DESC, id DESC",
    )
    .bind(banner_for)
    .fetch_all(pool)
    .await
}

pub async fn fetch_custom_ads(pool: &MySqlPool) -> Result<Vec<CustomAdRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT type, media, redirect_url FROM custom_ads_settings \
         WHERE status = 1 AND placement = 'home_page' \
           AND start_date <= CURRENT_DATE() AND end_date >= CURRENT_DATE()",
    )
    .fetch_all(pool)
    .await
}

pub async fn fetch_genres(pool: &MySqlPool, limit: u64) -> Result<Vec<GenreRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, slug, file_url FROM genres WHERE deleted_at IS NULL AND status = 1 ORDER BY id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await
}

pub async fn fetch_personalities(
    pool: &MySqlPool,
    limit: u64,
) -> Result<Vec<PersonalityRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, type, file_url FROM cast_crews WHERE deleted_at IS NULL AND status = 1 ORDER BY id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await
}

pub async fn fetch_top_channels(
    pool: &MySqlPool,
    limit: u64,
) -> Result<Vec<ChannelSummaryRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT c.id, c.name, c.name_bn, c.slug, c.access, c.plan_id, c.poster_url, c.poster_tv_url, cat.name AS category_name \
         FROM live_tv_channels c LEFT JOIN live_tv_categories cat ON cat.id = c.category_id \
         WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await
}

pub async fn fetch_popular_videos(
    pool: &MySqlPool,
    limit: u64,
) -> Result<Vec<VideoSummaryRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, name_bn, slug, access, plan_id, CAST(IMDb_rating AS CHAR) AS imdb_rating, \
                duration, CAST(release_date AS CHAR) AS release_date, poster_url, poster_tv_url \
         FROM videos WHERE deleted_at IS NULL AND status = 1 ORDER BY id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await
}

pub async fn fetch_user_pin(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<(Option<i8>, Option<String>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT is_parental_lock_enable, pin FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

pub async fn fetch_custom_section_setting(
    pool: &MySqlPool,
    slug: &str,
) -> Result<Option<(Option<String>, Option<String>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT type, value FROM mobile_settings \
         WHERE slug = ? AND type IS NOT NULL AND type != '' AND deleted_at IS NULL LIMIT 1",
    )
    .bind(slug)
    .fetch_optional(pool)
    .await
}
