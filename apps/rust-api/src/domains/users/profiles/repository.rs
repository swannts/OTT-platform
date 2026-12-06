use sqlx::{MySql, MySqlPool, Transaction};

use crate::{shared::USER_MORPH, ApiError};

use super::models::{
    ContinueWatchRow, DeviceRow, MultiProfileRow, SubscriptionRow, UserRow, WatchlistRow,
};

pub async fn fetch_user_row(pool: &MySqlPool, user_id: u64) -> Result<UserRow, ApiError> {
    sqlx::query_as::<_, UserRow>(
        "SELECT id, first_name, last_name, email, mobile, gender, date_of_birth, login_type, \
                email_verified_at, is_banned, is_subscribe, status, last_notification_seen, \
                file_url, user_type, is_parental_lock_enable, country_code, address, pin, pin_hash \
         FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?
    .ok_or(ApiError::NotFound)
}

pub async fn fetch_active_subscription(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<SubscriptionRow>, ApiError> {
    let sub = sqlx::query_as::<_, SubscriptionRow>(
        "SELECT id, plan_id, user_id, start_date, end_date, status, amount, discount_percentage, \
                tax_amount, total_amount, name, identifier, `type`, duration, level, plan_type \
         FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(sub)
}

pub async fn find_owned_profile_id(
    pool: &MySqlPool,
    profile_id: u64,
    user_id: u64,
) -> Result<Option<u64>, ApiError> {
    let owned: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(profile_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(owned)
}

pub async fn find_device_active_profile_id(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
) -> Result<Option<u64>, ApiError> {
    let device_active: Option<String> = sqlx::query_scalar(
        "SELECT active_profile FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .bind(token_id)
    .fetch_optional(pool)
    .await?
    .flatten();
    Ok(device_active.and_then(|s| s.parse::<u64>().ok()))
}

pub async fn find_first_profile_id(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<u64>, ApiError> {
    let first: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(first)
}

pub async fn fetch_all_user_profiles(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<MultiProfileRow>, ApiError> {
    let profiles: Vec<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(profiles)
}

pub async fn fetch_user_profiles_page(
    pool: &MySqlPool,
    user_id: u64,
    per_page: u64,
    offset: u64,
) -> Result<Vec<MultiProfileRow>, ApiError> {
    let profiles: Vec<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL \
         ORDER BY id ASC LIMIT ? OFFSET ?",
    )
    .bind(user_id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(profiles)
}

pub async fn fetch_user_profile_by_id(
    pool: &MySqlPool,
    profile_id: u64,
    user_id: u64,
) -> Result<Option<MultiProfileRow>, ApiError> {
    let profile: Option<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(profile_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(profile)
}

pub async fn fetch_watchlist_for_profile(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
) -> Result<Vec<WatchlistRow>, ApiError> {
    let rows: Vec<WatchlistRow> = sqlx::query_as(
        "SELECT id, entertainment_id, user_id, profile_id, entertainment_type, created_at \
         FROM watchlist WHERE user_id = ? AND profile_id = ? AND deleted_at IS NULL ORDER BY id DESC",
    )
    .bind(user_id)
    .bind(profile_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_continue_watch_for_profile(
    pool: &MySqlPool,
    user_id: u64,
    profile_id: u64,
) -> Result<Vec<ContinueWatchRow>, ApiError> {
    let rows: Vec<ContinueWatchRow> = sqlx::query_as(
        "SELECT id, entertainment_id, user_id, profile_id, entertainment_type, episode_id, \
                watched_time, total_watched_time, created_at \
         FROM continue_watch WHERE user_id = ? AND profile_id = ? AND deleted_at IS NULL ORDER BY created_at DESC",
    )
    .bind(user_id)
    .bind(profile_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_user_devices(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<DeviceRow>, ApiError> {
    let devices: Vec<DeviceRow> = sqlx::query_as(
        "SELECT id, user_id, sanctum_token_id, device_id, device_name, active_profile, \
                platform, created_at, updated_at \
         FROM devices WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(devices)
}

pub async fn find_device_by_id_and_user(
    pool: &MySqlPool,
    device_row_id: u64,
    user_id: u64,
) -> Result<Option<(u64, Option<u64>)>, ApiError> {
    let device: Option<(u64, Option<u64>)> = sqlx::query_as(
        "SELECT id, sanctum_token_id FROM devices WHERE id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(device_row_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(device)
}

pub async fn delete_token_by_user_and_id_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND id = ?")
        .bind(user_id)
        .bind(token_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn delete_device_by_id_and_user_in_tx(
    tx: &mut Transaction<'_, MySql>,
    device_row_id: u64,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM devices WHERE id = ? AND user_id = ?")
        .bind(device_row_id)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn delete_all_devices_by_user_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM devices WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn delete_all_tokens_by_user_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_type = ? AND tokenable_id = ?")
        .bind(USER_MORPH)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn find_device_by_id_and_user_for_update(
    tx: &mut Transaction<'_, MySql>,
    device_row_id: u64,
    user_id: u64,
) -> Result<Option<(u64, Option<u64>)>, ApiError> {
    let device: Option<(u64, Option<u64>)> = sqlx::query_as(
        "SELECT id, sanctum_token_id FROM devices WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(device_row_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(device)
}

pub async fn end_playback_sessions_for_token_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND device_token_id = ? AND ended_at IS NULL",
    )
    .bind(user_id)
    .bind(token_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn delete_token_by_id_in_tx(
    tx: &mut Transaction<'_, MySql>,
    token_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
        .bind(token_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn fetch_device_token_ids_for_update(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<Vec<Option<u64>>, ApiError> {
    let token_ids: Vec<Option<u64>> = sqlx::query_scalar(
        "SELECT sanctum_token_id FROM devices WHERE user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(user_id)
    .fetch_all(&mut **tx)
    .await?;
    Ok(token_ids)
}

pub async fn fetch_profile_for_update(
    tx: &mut Transaction<'_, MySql>,
    profile_id: u64,
    user_id: u64,
) -> Result<Option<MultiProfileRow>, ApiError> {
    let row: Option<MultiProfileRow> = sqlx::query_as(
        "SELECT id, user_id, name, avatar, is_child_profile \
         FROM user_multi_profiles WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(profile_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn count_user_profiles_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<i64, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL",
    )
    .bind(user_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

pub async fn count_user_profiles_for_update(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<i64, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(user_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

pub async fn count_other_parent_profiles_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    exclude_profile_id: u64,
) -> Result<i64, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM user_multi_profiles WHERE user_id = ? AND is_child_profile = 0 AND id != ? AND deleted_at IS NULL",
    )
    .bind(user_id)
    .bind(exclude_profile_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

pub async fn update_user_profile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    profile_id: u64,
    user_id: u64,
    name: &str,
    avatar: &str,
    is_child: i8,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE user_multi_profiles SET name = ?, avatar = ?, is_child_profile = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?",
    )
    .bind(name)
    .bind(avatar)
    .bind(is_child)
    .bind(profile_id)
    .bind(user_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_user_profile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    name: &str,
    avatar: &str,
    is_child: i8,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO user_multi_profiles (user_id, name, avatar, is_child_profile, created_at, updated_at) \
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(name)
    .bind(avatar)
    .bind(is_child)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn delete_user_profile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    profile_id: u64,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM user_multi_profiles WHERE id = ? AND user_id = ?")
        .bind(profile_id)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn migrate_user_pin_hash(
    pool: &MySqlPool,
    user_id: u64,
    hashed: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE users SET pin_hash = ?, pin = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(hashed)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn find_latest_device_id_for_token_for_update(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_id: u64,
) -> Result<Option<u64>, ApiError> {
    let device_id: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE",
    )
    .bind(user_id)
    .bind(token_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(device_id)
}

pub async fn delete_duplicate_devices_for_token_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_id: u64,
    keep_device_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM devices WHERE user_id = ? AND sanctum_token_id = ? AND id != ?")
        .bind(user_id)
        .bind(token_id)
        .bind(keep_device_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn update_device_active_profile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    device_id: u64,
    profile_id: &str,
) -> Result<(), ApiError> {
    sqlx::query("UPDATE devices SET active_profile = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(profile_id)
        .bind(device_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}
