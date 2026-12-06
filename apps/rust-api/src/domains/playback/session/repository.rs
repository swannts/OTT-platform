use chrono::NaiveDateTime;
use sqlx::{MySql, MySqlPool, Transaction};

use super::models::{
    AssetTrackRow, ContentRow, DeviceActivityRow, LicenseWindowRow, MediaAssetRow,
    PlaybackSessionRow, ProfileRow, ServeMediaUserRow, StreamMappingRow, SubscriptionLimitRow,
    UserEligibilityRow,
};

pub async fn find_ready_media_asset(
    pool: &MySqlPool,
    asset_id: u64,
) -> Result<Option<MediaAssetRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, disk, source_path, rendition_path, status, metadata, \
                processing_provider, provider_video_id, provider_metadata \
         FROM media_assets WHERE id = ? AND status = 'ready' AND deleted_at IS NULL LIMIT 1",
    )
    .bind(asset_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_media_asset_by_id(
    pool: &MySqlPool,
    asset_id: u64,
) -> Result<Option<MediaAssetRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, disk, source_path, rendition_path, status, metadata, \
                processing_provider, provider_video_id, provider_metadata \
         FROM media_assets WHERE id = ? LIMIT 1",
    )
    .bind(asset_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_active_playback_session(
    pool: &MySqlPool,
    session_id: &str,
    user_id: u64,
    device_token_id: u64,
) -> Result<Option<PlaybackSessionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, session_id, user_id, device_token_id, profile_id, content_id, content_type, ended_at \
         FROM playback_sessions \
         WHERE session_id = ? AND user_id = ? AND device_token_id = ? \
           AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1",
    )
    .bind(session_id)
    .bind(user_id)
    .bind(device_token_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_active_playback_session_by_id(
    pool: &MySqlPool,
    session_id: &str,
) -> Result<Option<PlaybackSessionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, session_id, user_id, device_token_id, profile_id, content_id, content_type, ended_at \
         FROM playback_sessions \
         WHERE session_id = ? AND ended_at IS NULL AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1",
    )
    .bind(session_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_content_media_asset_id(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Option<Option<u64>>, sqlx::Error> {
    match content_type {
        "movie" | "tvshow" => {
            sqlx::query_scalar("SELECT media_asset_id FROM entertainments WHERE id = ? LIMIT 1")
                .bind(content_id)
                .fetch_optional(pool)
                .await
        }
        "episode" => {
            sqlx::query_scalar("SELECT media_asset_id FROM episodes WHERE id = ? LIMIT 1")
                .bind(content_id)
                .fetch_optional(pool)
                .await
        }
        "video" => {
            sqlx::query_scalar("SELECT media_asset_id FROM videos WHERE id = ? LIMIT 1")
                .bind(content_id)
                .fetch_optional(pool)
                .await
        }
        _ => Ok(None),
    }
}

pub async fn lock_playback_session_for_end(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    user_id: u64,
    device_token_id: u64,
) -> Result<Option<PlaybackSessionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, session_id, user_id, device_token_id, profile_id, content_id, content_type, ended_at \
         FROM playback_sessions \
         WHERE session_id = ? AND user_id = ? AND device_token_id = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(session_id)
    .bind(user_id)
    .bind(device_token_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn mark_playback_session_ended(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn count_personal_access_token(
    pool: &MySqlPool,
    token_id: u64,
    user_id: u64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM personal_access_tokens WHERE id = ? AND tokenable_id = ?",
    )
    .bind(token_id)
    .bind(user_id)
    .fetch_one(pool)
    .await
}

pub async fn count_active_device_with_profile(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
    profile_id: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM devices \
         WHERE user_id = ? AND sanctum_token_id = ? AND active_profile = ? AND deleted_at IS NULL",
    )
    .bind(user_id)
    .bind(token_id)
    .bind(profile_id)
    .fetch_one(pool)
    .await
}

pub async fn find_eligible_user_for_media(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<ServeMediaUserRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, first_name, last_name, email, mobile, user_type, is_subscribe, \
                is_parental_lock_enable, pin, file_url \
         FROM users WHERE id = ? AND status = 1 AND is_banned = 0 AND deleted_at IS NULL LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_existing_download(
    pool: &MySqlPool,
    entertainment_id: u64,
    user_id: u64,
    entertainment_type: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM entertainment_downloads \
         WHERE entertainment_id = ? AND user_id = ? AND entertainment_type = ? AND deleted_at IS NULL \
         LIMIT 1",
    )
    .bind(entertainment_id)
    .bind(user_id)
    .bind(entertainment_type)
    .fetch_optional(pool)
    .await
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_download(
    pool: &MySqlPool,
    entertainment_id: u64,
    user_id: u64,
    entertainment_type: &str,
    is_download: i8,
    download_type: Option<&str>,
    quality: Option<&str>,
    device_id: Option<&str>,
    url: Option<&str>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO entertainment_downloads \
         (entertainment_id, user_id, entertainment_type, is_download, `type`, quality, device_id, url, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(entertainment_id)
    .bind(user_id)
    .bind(entertainment_type)
    .bind(is_download)
    .bind(download_type)
    .bind(quality)
    .bind(device_id)
    .bind(url)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn delete_downloads(
    pool: &MySqlPool,
    user_id: u64,
    ids: &[u64],
) -> Result<(), sqlx::Error> {
    let placeholders = vec!["?"; ids.len()].join(", ");
    let sql =
        format!("DELETE FROM entertainment_downloads WHERE user_id = ? AND id IN ({placeholders})");
    let mut q = sqlx::query(&sql).bind(user_id);
    for id in ids {
        q = q.bind(id);
    }
    q.execute(pool).await?;
    Ok(())
}

pub async fn find_device_active_profile(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
) -> Result<Option<Option<String>>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT active_profile FROM devices \
         WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL \
         LIMIT 1",
    )
    .bind(user_id)
    .bind(token_id)
    .fetch_optional(pool)
    .await
}

pub async fn insert_watch_history(
    tx: &mut Transaction<'_, MySql>,
    entertainment_id: &str,
    user_id: u64,
    profile_id: u64,
    entertainment_type: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO user_watch_histories \
         (entertainment_id, user_id, profile_id, entertainment_type, created_at, updated_at) \
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(entertainment_id)
    .bind(user_id)
    .bind(profile_id)
    .bind(entertainment_type)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn delete_continue_watch(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    profile_id: u64,
    entertainment_id: &str,
    entertainment_type: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "DELETE FROM continue_watches \
         WHERE user_id = ? AND profile_id = ? AND entertainment_id = ? AND entertainment_type = ?",
    )
    .bind(user_id)
    .bind(profile_id)
    .bind(entertainment_id)
    .bind(entertainment_type)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn subscription_exists_for_user(
    pool: &MySqlPool,
    id: u64,
    user_id: u64,
) -> Result<bool, sqlx::Error> {
    let exists: Option<u64> =
        sqlx::query_scalar("SELECT id FROM subscriptions WHERE id = ? AND user_id = ? LIMIT 1")
            .bind(id)
            .bind(user_id)
            .fetch_optional(pool)
            .await?;
    Ok(exists.is_some())
}

pub async fn ppv_exists_for_user(
    pool: &MySqlPool,
    id: u64,
    user_id: u64,
) -> Result<bool, sqlx::Error> {
    let exists: Option<u64> =
        sqlx::query_scalar("SELECT id FROM pay_per_views WHERE id = ? AND user_id = ? LIMIT 1")
            .bind(id)
            .bind(user_id)
            .fetch_optional(pool)
            .await?;
    Ok(exists.is_some())
}

pub async fn count_eligible_user(pool: &MySqlPool, user_id: u64) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE id = ? AND status = 1 AND is_banned = 0 AND deleted_at IS NULL",
    )
    .bind(user_id)
    .fetch_one(pool)
    .await
}

pub async fn find_user_profile(
    pool: &MySqlPool,
    profile_id: u64,
    user_id: u64,
) -> Result<Option<ProfileRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, is_child_profile FROM user_multi_profiles \
         WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(profile_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_device_activity(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
    profile_id: &str,
) -> Result<Option<DeviceActivityRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, last_activity FROM devices \
         WHERE user_id = ? AND sanctum_token_id = ? AND active_profile = ? AND deleted_at IS NULL \
         LIMIT 1",
    )
    .bind(user_id)
    .bind(token_id)
    .bind(profile_id)
    .fetch_optional(pool)
    .await
}

pub async fn touch_device_activity(pool: &MySqlPool, device_id: u64) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE devices SET last_activity = UTC_TIMESTAMP() \
         WHERE id = ? AND (last_activity IS NULL OR last_activity <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))",
    )
    .bind(device_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn find_content_for_playback(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Option<ContentRow>, sqlx::Error> {
    match content_type {
        "movie" | "tvshow" => {
            sqlx::query_as(
                "SELECT e.id, e.`type`, CAST(NULL AS UNSIGNED) AS entertainment_id, \
                        e.movie_access AS access_policy, p.level AS plan_level, \
                        e.is_restricted, e.media_asset_id, e.video_upload_type, e.video_url_input \
                 FROM entertainments e \
                 LEFT JOIN plans p ON p.id = e.plan_id \
                 WHERE e.id = ? AND e.`type` = ? AND e.status = 1 AND e.deleted_at IS NULL \
                 LIMIT 1",
            )
            .bind(content_id)
            .bind(content_type)
            .fetch_optional(pool)
            .await
        }
        "episode" => {
            sqlx::query_as(
                "SELECT ep.id, CAST('episode' AS CHAR) AS `type`, ep.entertainment_id, \
                        ep.access AS access_policy, p.level AS plan_level, \
                        ep.is_restricted, ep.media_asset_id, ep.video_upload_type, ep.video_url_input \
                 FROM episodes ep \
                 LEFT JOIN plans p ON p.id = ep.plan_id \
                 WHERE ep.id = ? AND ep.status = 1 AND ep.deleted_at IS NULL \
                 LIMIT 1",
            )
            .bind(content_id)
            .fetch_optional(pool)
            .await
        }
        "video" => {
            sqlx::query_as(
                "SELECT v.id, CAST('video' AS CHAR) AS `type`, CAST(NULL AS UNSIGNED) AS entertainment_id, \
                        v.access AS access_policy, p.level AS plan_level, \
                        v.is_restricted, v.media_asset_id, v.video_upload_type, v.video_url_input \
                 FROM videos v \
                 LEFT JOIN plans p ON p.id = v.plan_id \
                 WHERE v.id = ? AND v.status = 1 AND v.deleted_at IS NULL \
                 LIMIT 1",
            )
            .bind(content_id)
            .fetch_optional(pool)
            .await
        }
        _ => Ok(None),
    }
}

pub async fn count_verified_ppv_purchase(
    pool: &MySqlPool,
    user_id: u64,
    content_id: u64,
    content_type: &str,
    row_type: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM pay_per_views pv \
         WHERE pv.user_id = ? AND pv.movie_id = ? AND pv.`type` IN (?, ?) \
           AND (pv.view_expiry_date IS NULL OR pv.view_expiry_date > UTC_TIMESTAMP()) \
           AND EXISTS ( \
               SELECT 1 FROM payperviewstransactions pvt \
               WHERE pvt.pay_per_view_id = pv.id \
                 AND ( \
                     (pvt.payment_type = 'free' AND pvt.amount = 0) \
                     OR EXISTS ( \
                         SELECT 1 FROM verified_payments vp \
                         WHERE vp.gateway = pvt.payment_type \
                           AND vp.provider_reference = pvt.transaction_id \
                           AND vp.user_id = pvt.user_id \
                           AND vp.purchase_type = 'pay_per_view' \
                           AND vp.fulfillment_type = 'pay_per_view' \
                           AND vp.fulfillment_id = pvt.pay_per_view_id \
                           AND vp.fulfilled_at IS NOT NULL \
                     ) \
                 ) \
           )",
    )
    .bind(user_id)
    .bind(content_id)
    .bind(content_type)
    .bind(row_type)
    .fetch_one(pool)
    .await
}

pub async fn find_active_subscription_limit(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<SubscriptionLimitRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT s.plan_type, p.level AS plan_level, s.level AS sub_level \
         FROM subscriptions s \
         LEFT JOIN plans p ON p.id = s.plan_id \
         WHERE s.user_id = ? AND s.status = 'active' \
           AND (s.end_date IS NULL OR s.end_date > UTC_TIMESTAMP()) \
         ORDER BY s.id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_license_window(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Option<LicenseWindowRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT starts_at, ends_at FROM content_license_windows \
         WHERE content_type = ? AND content_id = ? LIMIT 1",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_license_territories(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Vec<String>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT country_code FROM content_license_territories WHERE content_type = ? AND content_id = ?",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_all(pool)
    .await
}

pub async fn count_active_country_by_code(
    pool: &MySqlPool,
    code: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM countries WHERE status = 1 AND deleted_at IS NULL AND UPPER(code) = ?",
    )
    .bind(code)
    .fetch_one(pool)
    .await
}

pub async fn find_active_subscription_plan_type(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<Option<String>>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT plan_type FROM subscriptions \
         WHERE user_id = ? AND status = 'active' AND (end_date IS NULL OR end_date > UTC_TIMESTAMP()) \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

pub async fn lock_user_eligibility(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<Option<UserEligibilityRow>, sqlx::Error> {
    sqlx::query_as("SELECT status, is_banned FROM users WHERE id = ? LIMIT 1 FOR UPDATE")
        .bind(user_id)
        .fetch_optional(&mut **tx)
        .await
}

pub async fn expire_stale_playback_sessions(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    now: NaiveDateTime,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE playback_sessions SET ended_at = ?, updated_at = ? \
         WHERE user_id = ? AND ended_at IS NULL AND expires_at <= ?",
    )
    .bind(now)
    .bind(now)
    .bind(user_id)
    .bind(now)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn find_active_session_for_content(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    now: NaiveDateTime,
    token_id: u64,
    profile_id: u64,
    content_id: &str,
    content_type: &str,
) -> Result<Option<(u64, String)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, session_id FROM playback_sessions \
         WHERE user_id = ? AND ended_at IS NULL AND expires_at > ? \
           AND device_token_id = ? AND profile_id = ? AND content_id = ? AND content_type = ? \
         LIMIT 1 FOR UPDATE",
    )
    .bind(user_id)
    .bind(now)
    .bind(token_id)
    .bind(profile_id)
    .bind(content_id)
    .bind(content_type)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn refresh_playback_session_by_id(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
    now: NaiveDateTime,
    expires_at: NaiveDateTime,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE playback_sessions SET last_heartbeat_at = ?, expires_at = ?, updated_at = ? WHERE id = ?",
    )
    .bind(now)
    .bind(expires_at)
    .bind(now)
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn count_active_playback_sessions(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    now: NaiveDateTime,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM playback_sessions \
         WHERE user_id = ? AND ended_at IS NULL AND expires_at > ?",
    )
    .bind(user_id)
    .bind(now)
    .fetch_one(&mut **tx)
    .await
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_playback_session(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    user_id: u64,
    token_id: u64,
    profile_id: u64,
    content_id: &str,
    content_type: &str,
    now: NaiveDateTime,
    expires_at: NaiveDateTime,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO playback_sessions \
         (session_id, user_id, device_token_id, profile_id, content_id, content_type, last_heartbeat_at, expires_at, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
    )
    .bind(session_id)
    .bind(user_id)
    .bind(token_id)
    .bind(profile_id)
    .bind(content_id)
    .bind(content_type)
    .bind(now)
    .bind(expires_at)
    .bind(now)
    .bind(now)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn renew_playback_session_row(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    user_id: u64,
    token_id: u64,
    now: NaiveDateTime,
    expires_at: NaiveDateTime,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "UPDATE playback_sessions \
         SET last_heartbeat_at = ?, expires_at = ?, updated_at = ? \
         WHERE session_id = ? AND user_id = ? AND device_token_id = ? \
           AND ended_at IS NULL AND expires_at > ?",
    )
    .bind(now)
    .bind(expires_at)
    .bind(now)
    .bind(session_id)
    .bind(user_id)
    .bind(token_id)
    .bind(now)
    .execute(&mut **tx)
    .await?;
    Ok(res.rows_affected())
}

pub async fn find_device_id(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar("SELECT id FROM devices WHERE user_id = ? AND sanctum_token_id = ? LIMIT 1")
        .bind(user_id)
        .bind(token_id)
        .fetch_optional(pool)
        .await
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_diagnostic_event(
    pool: &MySqlPool,
    user_id: u64,
    device_id: Option<u64>,
    session_id: Option<&str>,
    event_code: &str,
    content_type: Option<&str>,
    content_id: Option<&str>,
    duration_ms: Option<u32>,
    quality: Option<&str>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO playback_diagnostic_events \
         (user_id, device_id, session_id, event_code, content_type, content_id, duration_ms, quality, occurred_at, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(device_id)
    .bind(session_id)
    .bind(event_code)
    .bind(content_type)
    .bind(content_id)
    .bind(duration_ms)
    .bind(quality)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn find_media_asset_tracks(
    pool: &MySqlPool,
    asset_id: u64,
) -> Result<Vec<AssetTrackRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT disk, path FROM media_asset_tracks WHERE media_asset_id = ? AND deleted_at IS NULL",
    )
    .bind(asset_id)
    .fetch_all(pool)
    .await
}

pub async fn find_stream_mappings(
    pool: &MySqlPool,
    content_type: &str,
    content_id: u64,
) -> Result<Vec<StreamMappingRow>, sqlx::Error> {
    match content_type {
        "movie" | "tvshow" => {
            sqlx::query_as(
                "SELECT id, `type` AS url_type, url, quality FROM entertainment_stream_content_mappings WHERE entertainment_id = ?",
            )
            .bind(content_id)
            .fetch_all(pool)
            .await
        }
        "episode" => {
            sqlx::query_as(
                "SELECT id, `type` AS url_type, url, quality FROM episode_stream_content_mappings WHERE episode_id = ?",
            )
            .bind(content_id)
            .fetch_all(pool)
            .await
        }
        _ => {
            sqlx::query_as(
                "SELECT id, `type` AS url_type, url, quality FROM video_stream_content_mappings WHERE video_id = ?",
            )
            .bind(content_id)
            .fetch_all(pool)
            .await
        }
    }
}
