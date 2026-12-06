use std::collections::{HashMap, HashSet};

use serde_json::{json, Value};
use sqlx::{MySql, MySqlPool, QueryBuilder};

use super::models::{
    EntRow, EntertainmentListQuery, EpisodeListQuery, EpisodeRow, GenreMapRow, SeasonRow,
    StreamQualityRow, VideoRow,
};

const ENT_SELECT: &str = "\
    SELECT e.id, e.name, e.name_bn, e.slug, e.description, e.description_bn, e.type AS content_type, \
           e.trailer_url_type, e.trailer_url, e.video_upload_type, e.video_url_input, \
           e.movie_access, CAST(e.IMDb_rating AS CHAR) AS imdb_rating, e.content_rating, \
           e.plan_id, p.level AS plan_level, e.language, e.duration, \
           CAST(e.release_date AS CHAR) AS release_date, e.poster_url, e.poster_tv_url, \
           e.thumbnail_url, e.bunny_video_url, e.blurhash, e.is_restricted, e.status \
    FROM entertainments e \
    LEFT JOIN plan p ON p.id = e.plan_id";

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

pub async fn load_genres_map(
    pool: &MySqlPool,
    ids: &[u64],
) -> Result<HashMap<u64, Vec<Value>>, sqlx::Error> {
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

pub async fn load_watchlist_set(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
    ids: &[u64],
    content_type: Option<&str>,
) -> Result<HashSet<u64>, sqlx::Error> {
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

#[allow(clippy::too_many_arguments)]
pub async fn fetch_movies_v3(
    pool: &MySqlPool,
    q: &EntertainmentListQuery,
    child_only: bool,
    actor_module_filter: Option<(bool, bool)>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<EntRow>, sqlx::Error> {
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
            qb.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_talent_mapping WHERE talent_id = ")
                .push_bind(aid)
                .push(")");
            if let Some((movie_on, tv_on)) = actor_module_filter {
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

    qb.build_query_as::<EntRow>().fetch_all(pool).await
}

pub async fn fetch_tvshows(
    pool: &MySqlPool,
    q: &EntertainmentListQuery,
    child_only: bool,
    per_page: u64,
    offset: u64,
) -> Result<Vec<EntRow>, sqlx::Error> {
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

    qb.build_query_as::<EntRow>().fetch_all(pool).await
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

pub async fn fetch_videos_v3(
    pool: &MySqlPool,
    child_only: bool,
    is_restricted: Option<i8>,
    custom_ids: &[u64],
    per_page: u64,
    offset: u64,
) -> Result<Vec<VideoRow>, sqlx::Error> {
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
    } else if let Some(r) = is_restricted {
        qb.push(" AND v.is_restricted = ").push_bind(r);
    }
    if !custom_ids.is_empty() {
        qb.push(" AND v.id IN (");
        let mut sep = qb.separated(", ");
        for id in custom_ids {
            sep.push_bind(*id);
        }
        sep.push_unseparated(")");
    }
    qb.push(" ORDER BY v.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    qb.build_query_as::<VideoRow>().fetch_all(pool).await
}

#[allow(clippy::too_many_arguments)]
pub async fn fetch_entertainments_v3(
    pool: &MySqlPool,
    btype: &str,
    normalized: &str,
    child_only: bool,
    is_restricted: Option<i8>,
    custom_ids: &[u64],
    per_page: u64,
    offset: u64,
) -> Result<Vec<EntRow>, sqlx::Error> {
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
    } else if let Some(r) = is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    if !custom_ids.is_empty() {
        qb.push(" AND e.id IN (");
        let mut sep = qb.separated(", ");
        for id in custom_ids {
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

    qb.build_query_as::<EntRow>().fetch_all(pool).await
}

pub async fn fetch_episodes(
    pool: &MySqlPool,
    q: &EpisodeListQuery,
    per_page: u64,
    offset: u64,
) -> Result<Vec<EpisodeRow>, sqlx::Error> {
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

    qb.build_query_as::<EpisodeRow>().fetch_all(pool).await
}

pub async fn fetch_entertainment_by_id(
    pool: &MySqlPool,
    id: u64,
) -> Result<Option<EntRow>, sqlx::Error> {
    let sql = format!("{ENT_SELECT} WHERE e.id = ? AND e.deleted_at IS NULL LIMIT 1");
    sqlx::query_as(&sql).bind(id).fetch_optional(pool).await
}

pub async fn fetch_entertainment_streams(
    pool: &MySqlPool,
    entertainment_id: u64,
) -> Result<Vec<StreamQualityRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, type AS url_type, url, quality FROM entertainment_stream_content_mappings \
         WHERE entertainment_id = ? AND deleted_at IS NULL",
    )
    .bind(entertainment_id)
    .fetch_all(pool)
    .await
}

pub async fn fetch_seasons_by_entertainment(
    pool: &MySqlPool,
    entertainment_id: u64,
) -> Result<Vec<SeasonRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT s.id, s.name, s.name_bn, \
                (SELECT COUNT(*) FROM episodes ep WHERE ep.season_id = s.id AND ep.deleted_at IS NULL AND ep.status = 1) AS total_episode \
         FROM seasons s WHERE s.entertainment_id = ? AND s.deleted_at IS NULL AND s.status = 1 ORDER BY s.id ASC",
    )
    .bind(entertainment_id)
    .fetch_all(pool)
    .await
}

pub async fn fetch_episode_by_id(
    pool: &MySqlPool,
    id: u64,
) -> Result<Option<EpisodeRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT ep.id, ep.entertainment_id, ep.season_id, CAST(ep.episode_number AS CHAR) AS episode_number, \
                ep.name, ep.name_bn, ep.slug, ep.description, ep.description_bn, ep.access, \
                ep.plan_id, p.level AS plan_level, ep.duration, CAST(ep.release_date AS CHAR) AS release_date, \
                ep.poster_url, ep.poster_tv_url, ep.trailer_url_type, ep.trailer_url, \
                ep.video_upload_type, ep.video_url_input, CAST(ep.IMDb_rating AS CHAR) AS imdb_rating, ep.is_restricted \
         FROM episodes ep LEFT JOIN plan p ON p.id = ep.plan_id \
         WHERE ep.id = ? AND ep.deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await
}

pub async fn fetch_episode_streams(
    pool: &MySqlPool,
    episode_id: u64,
) -> Result<Vec<StreamQualityRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, type AS url_type, url, quality FROM episode_stream_content_mappings \
         WHERE episode_id = ? AND deleted_at IS NULL",
    )
    .bind(episode_id)
    .fetch_all(pool)
    .await
}

pub async fn fetch_video_by_id(pool: &MySqlPool, id: u64) -> Result<Option<VideoRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT v.id, v.name, v.name_bn, v.slug, v.description, v.description_bn, \
                v.access, v.plan_id, p.level AS plan_level, v.duration, \
                CAST(v.release_date AS CHAR) AS release_date, v.poster_url, v.poster_tv_url, \
                v.trailer_url_type, v.trailer_url, v.video_upload_type, v.video_url_input, \
                CAST(v.IMDb_rating AS CHAR) AS imdb_rating, v.is_restricted \
         FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
         WHERE v.id = ? AND v.deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await
}

pub async fn fetch_coming_soon_entertainments(
    pool: &MySqlPool,
    ctype: &str,
    child_only: bool,
    is_restricted: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<EntRow>, sqlx::Error> {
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
    } else if let Some(r) = is_restricted {
        qb.push(" AND e.is_restricted = ").push_bind(r);
    }
    qb.push(" ORDER BY e.release_date ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    qb.build_query_as::<EntRow>().fetch_all(pool).await
}

pub async fn fetch_coming_soon_videos(
    pool: &MySqlPool,
    child_only: bool,
    is_restricted: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<VideoRow>, sqlx::Error> {
    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT id, name, name_bn, slug, description, description_bn, access, plan_id, \
                CAST(NULL AS SIGNED) AS plan_level, duration, CAST(release_date AS CHAR) AS release_date, \
                poster_url, poster_tv_url, trailer_url_type, trailer_url, video_upload_type, \
                video_url_input, CAST(IMDb_rating AS CHAR) AS imdb_rating, is_restricted \
         FROM videos WHERE deleted_at IS NULL AND status = 1 AND release_date > CURRENT_DATE()",
    );
    if child_only {
        qb.push(" AND is_restricted = 0");
    } else if let Some(r) = is_restricted {
        qb.push(" AND is_restricted = ").push_bind(r);
    }
    qb.push(" ORDER BY release_date ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    qb.build_query_as::<VideoRow>().fetch_all(pool).await
}

pub async fn fetch_genre_content(
    pool: &MySqlPool,
    q: &EntertainmentListQuery,
    child_only: bool,
    per_page: u64,
    offset: u64,
) -> Result<Vec<EntRow>, sqlx::Error> {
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

    qb.build_query_as::<EntRow>().fetch_all(pool).await
}

pub async fn fetch_tvshow_plan_level(
    pool: &MySqlPool,
    tvshow_id: u64,
) -> Result<Option<Option<i64>>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT p.level FROM entertainments e \
         LEFT JOIN plan p ON p.id = e.plan_id \
         WHERE e.id = ? AND e.deleted_at IS NULL LIMIT 1",
    )
    .bind(tvshow_id)
    .fetch_optional(pool)
    .await
}
