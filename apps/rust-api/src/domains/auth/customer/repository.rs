use chrono::NaiveDate;
use rand::{distributions::Alphanumeric, Rng};
use sha2::{Digest, Sha256};
use sqlx::{MySql, MySqlPool, Transaction};

use crate::{shared::USER_MORPH, ApiError};

use super::models::{DeviceRecord, SubscriptionRecord, UserProfileLinks, UserRecord};

const USER_SELECT_COLS: &str =
    "id, username, first_name, last_name, email, mobile, login_type, file_url, \
     gender, date_of_birth, email_verified_at, password, is_banned, is_subscribe, \
     status, last_notification_seen, address, user_type, country_code, pin, pin_hash, \
     otp, is_parental_lock_enable, created_at, updated_at, deleted_at";

pub async fn fetch_active_subscription(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<SubscriptionRecord>, ApiError> {
    let sub: Option<SubscriptionRecord> = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, amount, discount_percentage, \
                tax_amount, total_amount, name, identifier, `type`, duration, level, plan_type, \
                payment_id, device_id, created_at, updated_at \
         FROM subscriptions \
         WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(sub)
}

pub async fn issue_token_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_name: &str,
    abilities_json: &str,
    expires_minutes: Option<i64>,
) -> Result<(u64, String), ApiError> {
    let plain: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(40)
        .map(char::from)
        .collect();
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let result = if let Some(mins) = expires_minutes {
        sqlx::query(
            "INSERT INTO personal_access_tokens \
             (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(USER_MORPH)
        .bind(user_id)
        .bind(token_name)
        .bind(digest)
        .bind(abilities_json)
        .bind(mins)
        .execute(&mut **tx)
        .await?
    } else {
        sqlx::query(
            "INSERT INTO personal_access_tokens \
             (tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(USER_MORPH)
        .bind(user_id)
        .bind(token_name)
        .bind(digest)
        .bind(abilities_json)
        .execute(&mut **tx)
        .await?
    };
    let id = result.last_insert_id();
    Ok((id, format!("{id}|{plain}")))
}

pub async fn issue_short_lived_device_mgmt_token(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<String, ApiError> {
    let plain: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(40)
        .map(char::from)
        .collect();
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let result = sqlx::query(
        "INSERT INTO personal_access_tokens \
         (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at) \
         VALUES (?, ?, 'device-management', ?, '[\"device-sessions:manage\"]', \
                 DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .bind(digest)
    .execute(pool)
    .await?;
    let id = result.last_insert_id();
    Ok(format!("{id}|{plain}"))
}

pub async fn prune_stale_web_devices(pool: &MySqlPool, user_id: u64) -> Result<(), ApiError> {
    sqlx::query(
        "DELETE FROM devices \
         WHERE user_id = ? \
           AND platform IN ('Windows', 'Linux', 'Mac', 'web') \
           AND updated_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)",
    )
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn fetch_user_devices(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<DeviceRecord>, ApiError> {
    let devices: Vec<DeviceRecord> = sqlx::query_as(
        "SELECT id, user_id, device_id, device_name, active_profile, platform, \
                created_at, updated_at, deleted_at \
         FROM devices \
         WHERE user_id = ? AND deleted_at IS NULL \
         ORDER BY id ASC",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(devices)
}

pub async fn fetch_user_by_id(pool: &MySqlPool, id: u64) -> Result<Option<UserRecord>, ApiError> {
    let sql =
        format!("SELECT {USER_SELECT_COLS} FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    let row: Option<UserRecord> = sqlx::query_as(&sql).bind(id).fetch_optional(pool).await?;
    Ok(row)
}

pub async fn fetch_user_by_email(
    pool: &MySqlPool,
    email: &str,
) -> Result<Option<UserRecord>, ApiError> {
    let sql = format!(
        "SELECT {USER_SELECT_COLS} FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1"
    );
    let row: Option<UserRecord> = sqlx::query_as(&sql)
        .bind(email)
        .fetch_optional(pool)
        .await?;
    Ok(row)
}

pub async fn fetch_user_by_mobile(
    pool: &MySqlPool,
    mobile: &str,
) -> Result<Option<UserRecord>, ApiError> {
    let sql = format!(
        "SELECT {USER_SELECT_COLS} FROM users WHERE mobile = ? AND deleted_at IS NULL LIMIT 1"
    );
    let row: Option<UserRecord> = sqlx::query_as(&sql)
        .bind(mobile)
        .fetch_optional(pool)
        .await?;
    Ok(row)
}

pub async fn count_users_by_email_in_tx(
    tx: &mut Transaction<'_, MySql>,
    email: &str,
) -> Result<i64, ApiError> {
    let count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM users WHERE email = ? AND deleted_at IS NULL")
            .bind(email)
            .fetch_one(&mut **tx)
            .await?;
    Ok(count)
}

pub async fn count_users_by_mobile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    mobile: &str,
) -> Result<i64, ApiError> {
    let count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM users WHERE mobile = ? AND deleted_at IS NULL")
            .bind(mobile)
            .fetch_one(&mut **tx)
            .await?;
    Ok(count)
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_registered_user_in_tx(
    tx: &mut Transaction<'_, MySql>,
    first_name: &str,
    last_name: &str,
    username: Option<&str>,
    email: &str,
    mobile: &str,
    address: Option<&str>,
    dob: Option<NaiveDate>,
    password_hash: &str,
    login_type: Option<&str>,
    gender: Option<&str>,
    country_code: Option<&str>,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO users \
         (first_name, last_name, username, email, mobile, address, date_of_birth, password, \
          user_type, login_type, gender, country_code, status, is_banned, is_subscribe, \
          is_parental_lock_enable, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'user', ?, ?, ?, 1, 0, 0, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(first_name)
    .bind(last_name)
    .bind(username)
    .bind(email)
    .bind(mobile)
    .bind(address)
    .bind(dob)
    .bind(password_hash)
    .bind(login_type)
    .bind(gender)
    .bind(country_code)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn assign_role_by_name_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    role_name: &str,
) -> Result<(), ApiError> {
    if let Some(role_id) = sqlx::query_scalar::<_, u64>(
        "SELECT id FROM roles WHERE name = ? AND guard_name = 'web' LIMIT 1",
    )
    .bind(role_name)
    .fetch_optional(&mut **tx)
    .await?
    {
        sqlx::query(
            "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)",
        )
        .bind(role_id)
        .bind(USER_MORPH)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    }
    Ok(())
}

pub async fn insert_default_profile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    name: &str,
    avatar: &str,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO user_multi_profiles \
         (user_id, name, avatar, is_child_profile, created_at, updated_at) \
         VALUES (?, ?, ?, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(name)
    .bind(avatar)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn insert_device_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_id: u64,
    device_id: &str,
    device_name: &str,
    platform: &str,
    active_profile: Option<&str>,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO devices \
         (user_id, sanctum_token_id, device_id, device_name, platform, active_profile, last_activity, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(token_id)
    .bind(device_id)
    .bind(device_name)
    .bind(platform)
    .bind(active_profile)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn fetch_first_profile_id_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<Option<u64>, ApiError> {
    let id = sqlx::query_scalar(
        "SELECT id FROM user_multi_profiles WHERE user_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(id)
}

pub async fn count_trashed_social_user(
    pool: &MySqlPool,
    by_email: bool,
    key_val: &str,
) -> Result<i64, ApiError> {
    let count: i64 = if by_email {
        sqlx::query_scalar(
            "SELECT COUNT(*) FROM users WHERE email = ? AND login_type IS NOT NULL AND deleted_at IS NOT NULL",
        )
        .bind(key_val)
        .fetch_one(pool)
        .await?
    } else {
        sqlx::query_scalar(
            "SELECT COUNT(*) FROM users WHERE mobile = ? AND login_type IS NOT NULL AND deleted_at IS NOT NULL",
        )
        .bind(key_val)
        .fetch_one(pool)
        .await?
    };
    Ok(count)
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_social_user_in_tx(
    tx: &mut Transaction<'_, MySql>,
    first_name: &str,
    last_name: &str,
    email: &str,
    mobile: Option<&str>,
    password_hash: &str,
    user_type: &str,
    login_type: &str,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO users \
         (first_name, last_name, email, mobile, password, user_type, login_type, \
          status, is_banned, is_subscribe, is_parental_lock_enable, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0, 0, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(first_name)
    .bind(last_name)
    .bind(email)
    .bind(mobile)
    .bind(password_hash)
    .bind(user_type)
    .bind(login_type)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn find_user_login_type_by_email(
    pool: &MySqlPool,
    email: &str,
) -> Result<Option<(u64, Option<String>)>, ApiError> {
    let user = sqlx::query_as(
        "SELECT id, login_type FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(email)
    .fetch_optional(pool)
    .await?;
    Ok(user)
}

pub async fn upsert_password_reset_token(
    pool: &MySqlPool,
    email: &str,
    token_hash: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO password_reset_tokens (email, token, created_at) \
         VALUES (?, ?, UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE token = VALUES(token), created_at = UTC_TIMESTAMP()",
    )
    .bind(email)
    .bind(token_hash)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn count_users_by_mobile(pool: &MySqlPool, mobile: &str) -> Result<i64, ApiError> {
    let count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM users WHERE mobile = ? AND deleted_at IS NULL")
            .bind(mobile)
            .fetch_one(pool)
            .await?;
    Ok(count)
}

pub async fn delete_tv_sessions_by_user_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM tv_login_sessions WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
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

pub async fn delete_device_for_token_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    token_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM devices WHERE user_id = ? AND sanctum_token_id = ?")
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

pub async fn fetch_user_profile_links(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<UserProfileLinks>, ApiError> {
    let profile = sqlx::query_as(
        "SELECT about_self, expert, facebook_link, instagram_link, twitter_link, dribbble_link \
         FROM user_profiles WHERE user_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(profile)
}

pub async fn count_other_users_by_email_in_tx(
    tx: &mut Transaction<'_, MySql>,
    email: &str,
    exclude_user_id: u64,
) -> Result<i64, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE email = ? AND id != ? AND deleted_at IS NULL",
    )
    .bind(email)
    .bind(exclude_user_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

pub async fn count_other_users_by_mobile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    mobile: &str,
    exclude_user_id: u64,
) -> Result<i64, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE mobile = ? AND id != ? AND deleted_at IS NULL",
    )
    .bind(mobile)
    .bind(exclude_user_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

#[allow(clippy::too_many_arguments)]
pub async fn update_user_profile_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    email: &str,
    mobile: &str,
    dob: NaiveDate,
    first_name: Option<&str>,
    last_name: Option<&str>,
    gender: Option<&str>,
    address: Option<&str>,
    country_code: Option<&str>,
    username: Option<&str>,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE users SET \
            email = ?, mobile = ?, date_of_birth = ?, \
            first_name = COALESCE(?, first_name), \
            last_name = COALESCE(?, last_name), \
            gender = COALESCE(?, gender), \
            address = COALESCE(?, address), \
            country_code = COALESCE(?, country_code), \
            username = COALESCE(?, username), \
            updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(email)
    .bind(mobile)
    .bind(dob)
    .bind(first_name)
    .bind(last_name)
    .bind(gender)
    .bind(address)
    .bind(country_code)
    .bind(username)
    .bind(user_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn fetch_user_role_names(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<String>, ApiError> {
    let roles: Vec<String> = sqlx::query_scalar(
        "SELECT r.name FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ?",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;
    Ok(roles)
}

pub async fn update_user_password_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    new_hash: &str,
) -> Result<(), ApiError> {
    sqlx::query("UPDATE users SET password = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(new_hash)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn delete_account_in_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM devices WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM user_multi_profiles WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("UPDATE subscriptions SET status = 'deactivated', updated_at = UTC_TIMESTAMP() WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM continue_watch WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM watchlist WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM entertainment_download WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM user_reminder WHERE user_id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?")
        .bind(user_id)
        .bind(USER_MORPH)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM users WHERE id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn update_user_pin_and_lock(
    pool: &MySqlPool,
    user_id: u64,
    pin_hashed: &str,
    new_lock_state: i8,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE users SET pin_hash = ?, pin = NULL, is_parental_lock_enable = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(pin_hashed)
    .bind(new_lock_state)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn update_user_otp(pool: &MySqlPool, user_id: u64, otp: &str) -> Result<(), ApiError> {
    sqlx::query("UPDATE users SET otp = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(otp)
        .bind(user_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn find_user_id_matching_otp(
    pool: &MySqlPool,
    user_id: u64,
    otp: &str,
) -> Result<Option<u64>, ApiError> {
    let matched: Option<u64> = sqlx::query_scalar(
        "SELECT id FROM users WHERE id = ? AND otp = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(user_id)
    .bind(otp)
    .fetch_optional(pool)
    .await?;
    Ok(matched)
}

pub async fn clear_user_otp(pool: &MySqlPool, user_id: u64) -> Result<(), ApiError> {
    sqlx::query("UPDATE users SET otp = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(user_id)
        .execute(pool)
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

pub async fn update_parental_lock(
    pool: &MySqlPool,
    user_id: u64,
    enabled: i8,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE users SET is_parental_lock_enable = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(enabled)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}
