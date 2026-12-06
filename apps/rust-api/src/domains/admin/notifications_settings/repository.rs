use sqlx::{MySql, MySqlPool, Transaction};

use crate::{shared::USER_MORPH, ApiError};

use super::models::{
    CurrencyRow, MobileSettingRow, NotificationRow, PlanLimitationRow, SettingPair, SettingRow,
    TaxRow,
};

pub async fn fetch_all_setting_pairs(pool: &MySqlPool) -> Result<Vec<SettingPair>, ApiError> {
    let rows = sqlx::query_as("SELECT name, val FROM settings WHERE deleted_at IS NULL")
        .fetch_all(pool)
        .await?;
    Ok(rows)
}

pub async fn fetch_primary_currency(pool: &MySqlPool) -> Result<Option<CurrencyRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT currency_name, currency_symbol, currency_code, currency_position, \
                no_of_decimal, thousand_separator, decimal_separator \
         FROM currencies WHERE is_primary = 1 AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn fetch_active_taxes(pool: &MySqlPool) -> Result<Vec<TaxRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, title, type, value, status FROM taxes WHERE status = 1 AND deleted_at IS NULL ORDER BY id",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_mobile_settings(pool: &MySqlPool) -> Result<Vec<MobileSettingRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT slug, value FROM mobile_settings \
         WHERE deleted_at IS NULL AND slug IN ('banner', 'rate-our-app', 'continue-watching')",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_plan_limitations(pool: &MySqlPool) -> Result<Vec<PlanLimitationRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT slug, status FROM planlimitation \
         WHERE deleted_at IS NULL AND slug IN ('video-cast', 'download-status')",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn count_user_device(
    pool: &MySqlPool,
    user_id: u64,
    device_id: &str,
) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM devices WHERE user_id = ? AND device_id = ? AND deleted_at IS NULL",
    )
    .bind(user_id)
    .bind(device_id)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn fetch_active_subscription_plan_type(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<Option<String>>, ApiError> {
    let row = sqlx::query_scalar(
        "SELECT plan_type FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn update_user_fcm_token(pool: &MySqlPool, user_id: u64, device_token: &str) {
    let _ =
        sqlx::query("UPDATE users SET fcm_token = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(device_token)
            .bind(user_id)
            .execute(pool)
            .await;
}

pub async fn show_tables(pool: &MySqlPool) -> Result<Vec<String>, ApiError> {
    let tables = sqlx::query_scalar("SHOW TABLES").fetch_all(pool).await?;
    Ok(tables)
}

pub async fn analyze_table(pool: &MySqlPool, table: &str) -> bool {
    let sql = format!("ANALYZE TABLE `{table}`");
    sqlx::query(&sql).execute(pool).await.is_ok()
}

pub async fn optimize_table(pool: &MySqlPool, table: &str) -> bool {
    let sql = format!("OPTIMIZE TABLE `{table}`");
    sqlx::query(&sql).execute(pool).await.is_ok()
}

pub async fn fetch_all_settings(pool: &MySqlPool) -> Result<Vec<SettingRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, name, val, type, datatype, created_at, updated_at \
         FROM settings WHERE deleted_at IS NULL ORDER BY id",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn upsert_setting_tx(
    tx: &mut Transaction<'_, MySql>,
    name: &str,
    val: &str,
    setting_type: &str,
    datatype: Option<&str>,
    user_id: u64,
) -> Result<(), ApiError> {
    let existing: Option<u64> =
        sqlx::query_scalar("SELECT id FROM settings WHERE name = ? AND deleted_at IS NULL LIMIT 1")
            .bind(name)
            .fetch_optional(&mut **tx)
            .await?;
    if let Some(id) = existing {
        sqlx::query(
            "UPDATE settings SET val = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(val)
        .bind(user_id)
        .bind(id)
        .execute(&mut **tx)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO settings (name, val, type, datatype, created_by, updated_by, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(name)
        .bind(val)
        .bind(setting_type)
        .bind(datatype)
        .bind(user_id)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    }
    Ok(())
}

pub async fn find_setting_by_id(pool: &MySqlPool, id: u64) -> Result<Option<SettingRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, name, val, type, datatype, created_at, updated_at \
         FROM settings WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn update_setting(
    pool: &MySqlPool,
    id: u64,
    name: Option<&str>,
    val: Option<&str>,
    user_id: u64,
) -> Result<SettingRow, ApiError> {
    sqlx::query(
        "UPDATE settings SET name = ?, val = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(name)
    .bind(val)
    .bind(user_id)
    .bind(id)
    .execute(pool)
    .await?;

    let updated = sqlx::query_as(
        "SELECT id, name, val, type, datatype, created_at, updated_at FROM settings WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(pool)
    .await?;
    Ok(updated)
}

pub async fn soft_delete_setting(pool: &MySqlPool, id: u64, user_id: u64) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "UPDATE settings SET deleted_at = UTC_TIMESTAMP(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL",
    )
    .bind(user_id)
    .bind(id)
    .execute(pool)
    .await?;
    Ok(res.rows_affected())
}

pub async fn fetch_user_notifications(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<NotificationRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? \
         ORDER BY created_at DESC LIMIT 100",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn insert_notification(
    pool: &MySqlPool,
    id: &str,
    notif_type: &str,
    user_id: u64,
    data_str: &str,
) -> Result<NotificationRow, ApiError> {
    sqlx::query(
        "INSERT INTO notifications (id, type, notifiable_type, notifiable_id, data, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(id)
    .bind(notif_type)
    .bind(USER_MORPH)
    .bind(user_id)
    .bind(data_str)
    .execute(pool)
    .await?;

    let row = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(pool)
    .await?;
    Ok(row)
}

pub async fn find_user_notification(
    pool: &MySqlPool,
    id: &str,
    user_id: u64,
) -> Result<Option<NotificationRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ? LIMIT 1",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn update_notification_data_and_read(
    pool: &MySqlPool,
    id: &str,
    data_str: &str,
    read: Option<bool>,
) -> Result<NotificationRow, ApiError> {
    if let Some(read) = read {
        if read {
            sqlx::query(
                "UPDATE notifications SET data = ?, read_at = COALESCE(read_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = ?",
            )
            .bind(data_str)
            .bind(id)
            .execute(pool)
            .await?;
        } else {
            sqlx::query(
                "UPDATE notifications SET data = ?, read_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
            )
            .bind(data_str)
            .bind(id)
            .execute(pool)
            .await?;
        }
    } else {
        sqlx::query("UPDATE notifications SET data = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(data_str)
            .bind(id)
            .execute(pool)
            .await?;
    }

    let updated = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(pool)
    .await?;
    Ok(updated)
}

pub async fn delete_user_notification(
    pool: &MySqlPool,
    id: &str,
    user_id: u64,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "DELETE FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(res.rows_affected())
}

pub async fn delete_user_notification_tx(
    tx: &mut Transaction<'_, MySql>,
    id: &str,
    user_id: u64,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "DELETE FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(&mut **tx)
    .await?;
    Ok(res.rows_affected())
}

pub async fn delete_all_user_notifications(pool: &MySqlPool, user_id: u64) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM notifications WHERE notifiable_type = ? AND notifiable_id = ?")
        .bind(USER_MORPH)
        .bind(user_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn fetch_poster_url_by_name(
    pool: &MySqlPool,
    content_type: &str,
    name: &str,
) -> Option<Option<String>> {
    match content_type {
        "movie" | "tv_show" => sqlx::query_scalar(
            "SELECT poster_url FROM entertainments WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        "episode" => sqlx::query_scalar(
            "SELECT poster_url FROM episodes WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        "season" => sqlx::query_scalar(
            "SELECT poster_url FROM seasons WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        "video" => sqlx::query_scalar(
            "SELECT poster_url FROM videos WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        _ => None,
    }
}

pub async fn fetch_loader_gif_setting(pool: &MySqlPool) -> Option<Option<String>> {
    sqlx::query_scalar(
        "SELECT val FROM settings WHERE name = 'loader_gif' AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(pool)
    .await
    .ok()
}

pub async fn touch_last_notification_seen(pool: &MySqlPool, user_id: u64) {
    let _ = sqlx::query("UPDATE users SET last_notification_seen = UTC_TIMESTAMP() WHERE id = ?")
        .bind(user_id)
        .execute(pool)
        .await;
}

pub async fn mark_all_user_notifications_read(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE notifications SET read_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn count_unread_notifications(pool: &MySqlPool, user_id: u64) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications \
         WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn notification_exists_for_user(
    pool: &MySqlPool,
    id: &str,
    user_id: u64,
) -> Result<bool, ApiError> {
    let exists: Option<String> = sqlx::query_scalar(
        "SELECT id FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ? LIMIT 1",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(exists.is_some())
}

pub async fn mark_notification_read(
    pool: &MySqlPool,
    id: &str,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE notifications SET read_at = COALESCE(read_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn fetch_admin_notification_counts(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<(i64, i64, i64), ApiError> {
    let all: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND archived_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    let unread: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND archived_at IS NULL AND read_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    let archived: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND archived_at IS NOT NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    Ok((all, unread, archived))
}

pub async fn list_admin_notifications_paginated(
    pool: &MySqlPool,
    user_id: u64,
    where_clause: &str,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<NotificationRow>), ApiError> {
    let count_sql = format!(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND {where_clause}"
    );
    let total: i64 = sqlx::query_scalar(&count_sql)
        .bind(USER_MORPH)
        .bind(user_id)
        .fetch_one(pool)
        .await?;

    let list_sql = format!(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND {where_clause} \
         ORDER BY created_at DESC LIMIT ? OFFSET ?"
    );
    let rows: Vec<NotificationRow> = sqlx::query_as(&list_sql)
        .bind(USER_MORPH)
        .bind(user_id)
        .bind(per_page)
        .bind(offset)
        .fetch_all(pool)
        .await?;
    Ok((total, rows))
}

pub async fn mark_all_admin_notifications_read(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE notifications SET read_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL AND archived_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn archive_admin_notification(
    pool: &MySqlPool,
    id: &str,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE notifications \
         SET read_at = COALESCE(read_at, UTC_TIMESTAMP()), \
             archived_at = COALESCE(archived_at, UTC_TIMESTAMP()), \
             updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn restore_admin_notification(
    pool: &MySqlPool,
    id: &str,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE notifications SET archived_at = NULL, updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(())
}
