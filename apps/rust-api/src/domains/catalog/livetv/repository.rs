use sqlx::MySqlPool;

use super::models::{BannerRow, CategoryRow, ChannelRow, PlanRow};

const CHANNEL_SELECT: &str = "\
    SELECT c.id, c.category_id, c.name, c.name_bn, c.plan_id, p.level AS plan_level, \
           c.slug, c.description, c.description_bn, c.status, c.access, \
           c.poster_url, c.poster_tv_url, c.thumb_url, \
           cat.name AS category_name, \
           m.stream_type, m.embedded, m.server_url \
    FROM live_tv_channels c \
    LEFT JOIN live_tv_categories cat ON cat.id = c.category_id \
    LEFT JOIN plan p ON p.id = c.plan_id \
    LEFT JOIN tv_channel_stream_content_mappings m ON m.tv_channel_id = c.id";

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

pub async fn fetch_user_livetv_ppv_ids(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<(u64,)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT movie_id FROM pay_per_views \
         WHERE user_id = ? AND type = 'livetv' \
           AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP()) \
           AND (first_play_date IS NULL OR DATE_ADD(first_play_date, INTERVAL available_for DAY) > UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await
}

pub async fn fetch_slider_channels(
    pool: &MySqlPool,
    limit: u64,
) -> Result<Vec<ChannelRow>, sqlx::Error> {
    let sql = format!(
        "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC LIMIT ?"
    );
    sqlx::query_as(&sql).bind(limit).fetch_all(pool).await
}

pub async fn fetch_all_active_channels(pool: &MySqlPool) -> Result<Vec<ChannelRow>, sqlx::Error> {
    let sql = format!(
        "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC"
    );
    sqlx::query_as(&sql).fetch_all(pool).await
}

pub async fn fetch_active_categories(pool: &MySqlPool) -> Result<Vec<CategoryRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, slug, description, file_url, status \
         FROM live_tv_categories WHERE deleted_at IS NULL AND status = 1 ORDER BY updated_at DESC",
    )
    .fetch_all(pool)
    .await
}

pub async fn fetch_banner_setting(pool: &MySqlPool) -> Result<Option<String>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT value FROM mobile_settings WHERE slug = 'banner' AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(pool)
    .await
}

pub async fn fetch_livetv_banners(
    pool: &MySqlPool,
    limit: u64,
) -> Result<Vec<BannerRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT type_id, poster_url, poster_tv_url FROM banners \
         WHERE deleted_at IS NULL AND status = 1 AND banner_for = 'livetv' \
         ORDER BY id ASC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await
}

pub async fn fetch_channel_by_id(
    pool: &MySqlPool,
    channel_id: u64,
) -> Result<Option<ChannelRow>, sqlx::Error> {
    let sql = format!("{CHANNEL_SELECT} WHERE c.id = ? AND c.deleted_at IS NULL LIMIT 1");
    sqlx::query_as(&sql)
        .bind(channel_id)
        .fetch_optional(pool)
        .await
}

pub async fn fetch_plans_up_to_level(
    pool: &MySqlPool,
    level: i64,
) -> Result<Vec<PlanRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, identifier, level, CAST(price AS DOUBLE) AS price, duration, duration_value, status \
         FROM plan WHERE deleted_at IS NULL AND level <= ?",
    )
    .bind(level)
    .fetch_all(pool)
    .await
}

pub async fn fetch_more_channels_in_category(
    pool: &MySqlPool,
    category_id: u64,
    exclude_channel_id: u64,
) -> Result<Vec<ChannelRow>, sqlx::Error> {
    let more_sql = format!(
        "{CHANNEL_SELECT} WHERE c.category_id = ? AND c.id != ? AND c.deleted_at IS NULL AND c.status = 1"
    );
    sqlx::query_as(&more_sql)
        .bind(category_id)
        .bind(exclude_channel_id)
        .fetch_all(pool)
        .await
}

pub async fn fetch_channels_filtered(
    pool: &MySqlPool,
    category_id: Option<u64>,
) -> Result<Vec<ChannelRow>, sqlx::Error> {
    if let Some(cid) = category_id {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 AND c.category_id = ? ORDER BY c.updated_at DESC"
        );
        sqlx::query_as(&sql).bind(cid).fetch_all(pool).await
    } else {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC"
        );
        sqlx::query_as(&sql).fetch_all(pool).await
    }
}

pub async fn fetch_channels_paginated(
    pool: &MySqlPool,
    category_id: Option<u64>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<ChannelRow>, sqlx::Error> {
    if let Some(cid) = category_id {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 AND c.category_id = ? \
             ORDER BY c.id DESC LIMIT ? OFFSET ?"
        );
        sqlx::query_as(&sql)
            .bind(cid)
            .bind(per_page)
            .bind(offset)
            .fetch_all(pool)
            .await
    } else {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 \
             ORDER BY c.id DESC LIMIT ? OFFSET ?"
        );
        sqlx::query_as(&sql)
            .bind(per_page)
            .bind(offset)
            .fetch_all(pool)
            .await
    }
}
