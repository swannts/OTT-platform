use chrono::NaiveDateTime;
use sqlx::{MySql, MySqlPool, Transaction};

use crate::ApiError;

use super::models::{DeviceRow, SubscriptionRow, TvSessionRow, TvUserRow, WebQrSessionRow};

pub async fn insert_tv_login_session(
    pool: &MySqlPool,
    session_id: &str,
    expires_at: NaiveDateTime,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO tv_login_sessions (session_id, expires_at, created_at, updated_at) \
         VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(session_id)
    .bind(expires_at)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn find_active_tv_session_id(
    pool: &MySqlPool,
    session_id: &str,
) -> Result<Option<u64>, ApiError> {
    let id = sqlx::query_scalar(
        "SELECT id FROM tv_login_sessions \
         WHERE session_id = ? AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1",
    )
    .bind(session_id)
    .fetch_optional(pool)
    .await?;
    Ok(id)
}

pub async fn confirm_tv_login_session(
    pool: &MySqlPool,
    id: u64,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE tv_login_sessions \
         SET user_id = ?, confirmed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(user_id)
    .bind(id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn find_confirmed_tv_session_for_update(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
) -> Result<Option<TvSessionRow>, ApiError> {
    let session = sqlx::query_as(
        "SELECT id, session_id, user_id, confirmed_at \
         FROM tv_login_sessions \
         WHERE session_id = ? AND confirmed_at IS NOT NULL AND confirmed_at < expires_at \
         LIMIT 1 FOR UPDATE",
    )
    .bind(session_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(session)
}

pub async fn consume_tv_login_session(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "UPDATE tv_login_sessions \
         SET consumed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND consumed_at IS NULL",
    )
    .bind(id)
    .execute(&mut **tx)
    .await?;
    Ok(res.rows_affected())
}

pub async fn find_user_by_id(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<TvUserRow>, ApiError> {
    let user = sqlx::query_as(
        "SELECT id, first_name, last_name, email, mobile, login_type, gender, date_of_birth, \
                email_verified_at, is_banned, is_subscribe, user_type, is_parental_lock_enable, \
                status, last_notification_seen, created_at, updated_at, deleted_at, file_url, \
                country_code, address \
         FROM users WHERE id = ? LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(user)
}

pub async fn find_active_subscription(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<SubscriptionRow>, ApiError> {
    let subscription = sqlx::query_as(
        "SELECT id, plan_id, user_id, device_id, name, identifier, `type`, duration, level, \
                amount, discount_percentage, tax_amount, total_amount, plan_type, status, \
                is_manual, payment_id, start_date, end_date, created_at, updated_at \
         FROM subscriptions \
         WHERE user_id = ? AND status = 'active' AND (end_date IS NULL OR end_date > UTC_TIMESTAMP()) \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(subscription)
}

pub async fn find_user_devices(pool: &MySqlPool, user_id: u64) -> Result<Vec<DeviceRow>, ApiError> {
    let devices = sqlx::query_as(
        "SELECT id, user_id, device_id, device_name, active_profile, platform, \
                created_at, updated_at, deleted_at \
         FROM devices WHERE user_id = ? AND deleted_at IS NULL",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(devices)
}

pub async fn find_first_profile_id(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<u64>, ApiError> {
    let id = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(id)
}

pub async fn insert_device(
    pool: &MySqlPool,
    user_id: u64,
    token_id: u64,
    device_id: &str,
    device_name: &str,
    platform: &str,
    active_profile: Option<&str>,
    session_id: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO devices \
         (user_id, sanctum_token_id, device_id, device_name, platform, active_profile, session_id, last_activity, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(token_id)
    .bind(device_id)
    .bind(device_name)
    .bind(platform)
    .bind(active_profile)
    .bind(session_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn find_web_qr_session(
    pool: &MySqlPool,
    session_id: &str,
) -> Result<Option<WebQrSessionRow>, ApiError> {
    let session =
        sqlx::query_as("SELECT id, created_at FROM web_qr_sessions WHERE session_id = ? LIMIT 1")
            .bind(session_id)
            .fetch_optional(pool)
            .await?;
    Ok(session)
}

pub async fn authenticate_web_qr_session(
    pool: &MySqlPool,
    id: u64,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE web_qr_sessions \
         SET user_id = ?, status = 'authenticated', confirmed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(user_id)
    .bind(id)
    .execute(pool)
    .await?;
    Ok(())
}
