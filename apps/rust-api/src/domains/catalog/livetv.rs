use std::collections::{HashMap, HashSet};

use axum::{
    extract::{Query, State},
    http::{HeaderMap, StatusCode},
    routing::get,
    Json, Router,
};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::{FromRow, MySqlPool};

use crate::{
    shared::{authenticate_optional, ok_response, pagination_bounds, storage_url},
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/livetv-dashboard", get(livetv_dashboard))
        .route("/api/livetv-details", get(livetv_details))
        .route("/api/channel-list", get(channel_list))
        .route("/api/v2/livetv-dashboard", get(livetv_dashboard_v2))
        .route("/api/v3/livetv-dashboard", get(livetv_dashboard_v3))
        .route("/api/v3/livetv-details", get(livetv_details_v3))
        .route("/api/v3/channel-list", get(channel_list_v3))
}

#[derive(Debug, Deserialize)]
pub struct ChannelListQuery {
    pub category_id: Option<u64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct ChannelDetailsQuery {
    pub channel_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DeviceQuery {
    pub device_type: Option<String>,
}

#[derive(Debug, FromRow)]
struct ChannelRow {
    id: u64,
    category_id: Option<u64>,
    name: Option<String>,
    name_bn: Option<String>,
    plan_id: Option<u64>,
    plan_level: Option<i64>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    status: Option<i8>,
    access: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    thumb_url: Option<String>,
    category_name: Option<String>,
    stream_type: Option<String>,
    embedded: Option<String>,
    server_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct CategoryRow {
    id: u64,
    name: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    file_url: Option<String>,
    status: Option<i8>,
}

#[derive(Debug, FromRow)]
struct BannerRow {
    type_id: Option<u64>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
}

#[derive(Debug, FromRow)]
struct PlanRow {
    id: u64,
    name: Option<String>,
    identifier: Option<String>,
    level: Option<i64>,
    price: Option<f64>,
    duration: Option<String>,
    duration_value: Option<i64>,
    status: Option<i8>,
}

fn detect_device_type(headers: &HeaderMap, query_device: Option<&str>) -> String {
    if let Some(dt) = query_device.filter(|s| !s.trim().is_empty()) {
        return dt.trim().to_owned();
    }
    if let Some(dt) = headers.get("device-type").and_then(|v| v.to_str().ok()) {
        let trimmed = dt.trim();
        if !trimmed.is_empty() {
            return trimmed.to_owned();
        }
    }
    "mobile".to_owned()
}

fn strip_tags(input: Option<&str>) -> Option<String> {
    let raw = input?;
    let mut out = String::with_capacity(raw.len());
    let mut in_tag = false;
    for ch in raw.chars() {
        match ch {
            '<' => in_tag = true,
            '>' => in_tag = false,
            _ if !in_tag => out.push(ch),
            _ => {}
        }
    }
    Some(out)
}

async fn user_plan_and_purchases(
    pool: &MySqlPool,
    user_id: Option<u64>,
) -> Result<(u64, i64, HashSet<u64>), ApiError> {
    let Some(uid) = user_id else {
        return Ok((0, 0, HashSet::new()));
    };

    let sub: Option<(u64, Option<i64>)> = sqlx::query_as(
        "SELECT s.plan_id, p.level \
         FROM subscriptions s \
         LEFT JOIN plan p ON p.id = s.plan_id \
         WHERE s.user_id = ? AND s.status = 'active' \
         ORDER BY s.id DESC LIMIT 1",
    )
    .bind(uid)
    .fetch_optional(pool)
    .await?;

    let (plan_id, plan_level) = match sub {
        Some((pid, lvl)) => (pid, lvl.unwrap_or(0)),
        None => (0, 0),
    };

    let ppv_rows: Vec<(u64,)> = sqlx::query_as(
        "SELECT movie_id FROM pay_per_views \
         WHERE user_id = ? AND type = 'livetv' \
           AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP()) \
           AND (first_play_date IS NULL OR DATE_ADD(first_play_date, INTERVAL available_for DAY) > UTC_TIMESTAMP())",
    )
    .bind(uid)
    .fetch_all(pool)
    .await?;

    let purchased = ppv_rows.into_iter().map(|r| r.0).collect();
    Ok((plan_id, plan_level, purchased))
}

fn compute_content_access(
    access: Option<&str>,
    plan_id: Option<u64>,
    channel_id: u64,
    user_plan_id: u64,
    purchased: &HashSet<u64>,
) -> (i8, u64) {
    match access.unwrap_or("").trim().to_lowercase().as_str() {
        "free" => (1, 0),
        "paid" => {
            let req_level = plan_id.unwrap_or(0);
            let has = if user_plan_id >= req_level { 1 } else { 0 };
            (has, req_level)
        }
        "pay-per-view" => {
            let has = if purchased.contains(&channel_id) {
                1
            } else {
                0
            };
            (has, 0)
        }
        _ => (0, 0),
    }
}

fn format_channel_v1(row: &ChannelRow, user_plan_level: i64) -> Value {
    let is_paid = row.access.as_deref() == Some("paid");
    let plan_level = row.plan_level.unwrap_or(0);
    let show_premium_badge = is_paid && user_plan_level < plan_level;
    let poster = storage_url(row.poster_url.as_deref(), "image", "livetv");
    let thumb = row
        .thumb_url
        .as_deref()
        .filter(|s| !s.is_empty())
        .and_then(|p| storage_url(Some(p), "image", "livetv"))
        .or_else(|| poster.clone());

    json!({
        "id": row.id,
        "show_premium_badge": show_premium_badge,
        "name": row.name,
        "title": row.name,
        "name_bn": row.name_bn,
        "name_en": row.name,
        "plan_id": row.plan_id,
        "plan_level": plan_level,
        "slug": row.slug,
        "description": strip_tags(row.description.as_deref()),
        "poster_image": poster,
        "thumbnail_image": thumb,
        "category": row.category_name,
        "status": row.status,
        "access": row.access,
        "poster_tv_image": storage_url(row.poster_tv_url.as_deref(), "image", "livetv"),
    })
}

fn format_channel_v3(
    row: &ChannelRow,
    device_type: &str,
    user_plan_id: u64,
    purchased: &HashSet<u64>,
    poster_override: Option<String>,
) -> Value {
    let (has_access, required_level) = compute_content_access(
        row.access.as_deref(),
        row.plan_id,
        row.id,
        user_plan_id,
        purchased,
    );
    let poster_image = poster_override.or_else(|| {
        if device_type == "tv" {
            storage_url(row.poster_tv_url.as_deref(), "image", "livetv")
        } else {
            storage_url(row.poster_url.as_deref(), "image", "livetv")
        }
    });

    json!({
        "id": row.id,
        "poster_image": poster_image,
        "poster_tv_image": storage_url(row.poster_tv_url.as_deref(), "image", "livetv"),
        "details": {
            "name": row.name,
            "title": row.name,
            "name_bn": row.name_bn,
            "name_en": row.name,
            "description": strip_tags(row.description.as_deref()),
            "description_bn": row.description_bn,
            "description_en": row.description,
            "type": "livetv",
            "access": row.access,
            "is_device_supported": 1,
            "has_content_access": has_access,
            "required_plan_level": required_level,
            "is_restricted": 0,
            "category": row.category_name,
        }
    })
}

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

async fn livetv_dashboard(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let (_, user_plan_level, _) = user_plan_and_purchases(&state.pool, auth.map(|u| u.id)).await?;

    let slider_sql = format!(
        "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC LIMIT 6"
    );
    let slider_rows: Vec<ChannelRow> = sqlx::query_as(&slider_sql).fetch_all(&state.pool).await?;

    let all_sql = format!(
        "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC"
    );
    let all_rows: Vec<ChannelRow> = sqlx::query_as(&all_sql).fetch_all(&state.pool).await?;

    let categories: Vec<CategoryRow> = sqlx::query_as(
        "SELECT id, name, slug, description, file_url, status \
         FROM live_tv_categories WHERE deleted_at IS NULL AND status = 1 ORDER BY updated_at DESC",
    )
    .fetch_all(&state.pool)
    .await?;

    let mut by_cat: HashMap<u64, Vec<Value>> = HashMap::new();
    for ch in &all_rows {
        if let Some(cid) = ch.category_id {
            by_cat
                .entry(cid)
                .or_default()
                .push(format_channel_v1(ch, user_plan_level));
        }
    }

    let slider: Vec<Value> = slider_rows
        .iter()
        .map(|ch| format_channel_v1(ch, user_plan_level))
        .collect();

    let category_data: Vec<Value> = categories
        .into_iter()
        .map(|cat| {
            let channels = by_cat.remove(&cat.id).unwrap_or_default();
            json!({
                "id": cat.id,
                "name": cat.name,
                "slug": cat.slug,
                "description": strip_tags(cat.description.as_deref()),
                "category_image": storage_url(cat.file_url.as_deref(), "image", "livetv"),
                "channel_data": channels,
                "status": cat.status,
            })
        })
        .collect();

    Ok(ok_response(
        "Live TV dashboard",
        json!({
            "slider": slider,
            "category_data": category_data,
        }),
    ))
}

async fn livetv_dashboard_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let (_, user_plan_level, _) = user_plan_and_purchases(&state.pool, auth.map(|u| u.id)).await?;

    let slider_sql = format!(
        "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC LIMIT 6"
    );
    let slider_rows: Vec<ChannelRow> = sqlx::query_as(&slider_sql).fetch_all(&state.pool).await?;

    let categories: Vec<CategoryRow> = sqlx::query_as(
        "SELECT id, name, slug, description, file_url, status \
         FROM live_tv_categories WHERE deleted_at IS NULL AND status = 1 ORDER BY updated_at DESC",
    )
    .fetch_all(&state.pool)
    .await?;

    let slider: Vec<Value> = slider_rows
        .iter()
        .map(|ch| format_channel_v1(ch, user_plan_level))
        .collect();

    let category_data: Vec<Value> = categories
        .into_iter()
        .map(|cat| {
            json!({
                "id": cat.id,
                "name": cat.name,
                "slug": cat.slug,
                "description": strip_tags(cat.description.as_deref()),
                "category_image": storage_url(cat.file_url.as_deref(), "image", "livetv"),
                "status": cat.status,
            })
        })
        .collect();

    Ok(ok_response(
        "Live TV dashboard",
        json!({
            "slider": slider,
            "category_data": category_data,
        }),
    ))
}

async fn livetv_dashboard_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DeviceQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let user_id = auth.map(|u| u.id);
    let device_type = detect_device_type(&headers, q.device_type.as_deref());
    let (user_plan_id, _, purchased) = user_plan_and_purchases(&state.pool, user_id).await?;

    let banner_enabled: Option<String> = sqlx::query_scalar(
        "SELECT value FROM mobile_settings WHERE slug = 'banner' AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(&state.pool)
    .await?;

    let all_sql = format!(
        "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC"
    );
    let all_channels: Vec<ChannelRow> = sqlx::query_as(&all_sql).fetch_all(&state.pool).await?;

    let mut channel_map: HashMap<u64, &ChannelRow> = HashMap::with_capacity(all_channels.len());
    let mut by_cat: HashMap<u64, Vec<Value>> = HashMap::new();
    for ch in &all_channels {
        channel_map.insert(ch.id, ch);
        if let Some(cid) = ch.category_id {
            by_cat.entry(cid).or_default().push(format_channel_v3(
                ch,
                &device_type,
                user_plan_id,
                &purchased,
                None,
            ));
        }
    }

    let slider = if banner_enabled.as_deref() == Some("1") {
        let banners: Vec<BannerRow> = sqlx::query_as(
            "SELECT type_id, poster_url, poster_tv_url FROM banners \
             WHERE deleted_at IS NULL AND status = 1 AND banner_for = 'livetv' \
             ORDER BY id ASC LIMIT 5",
        )
        .fetch_all(&state.pool)
        .await?;

        banners
            .into_iter()
            .filter_map(|b| {
                let tid = b.type_id?;
                let ch = channel_map.get(&tid)?;
                let poster_override = if device_type == "tv" {
                    storage_url(b.poster_tv_url.as_deref(), "image", "banner")
                } else {
                    storage_url(b.poster_url.as_deref(), "image", "banner")
                };
                Some(format_channel_v3(
                    ch,
                    &device_type,
                    user_plan_id,
                    &purchased,
                    poster_override,
                ))
            })
            .collect::<Vec<_>>()
    } else {
        Vec::new()
    };

    let categories: Vec<CategoryRow> = sqlx::query_as(
        "SELECT id, name, slug, description, file_url, status \
         FROM live_tv_categories WHERE deleted_at IS NULL AND status = 1 ORDER BY updated_at DESC",
    )
    .fetch_all(&state.pool)
    .await?;

    let category_data: Vec<Value> = categories
        .into_iter()
        .map(|cat| {
            let channels = by_cat.remove(&cat.id).unwrap_or_default();
            json!({
                "id": cat.id,
                "name": cat.name,
                "channel_data": channels,
                "status": cat.status,
            })
        })
        .collect();

    Ok(ok_response(
        "Live TV dashboard",
        json!({
            "slider": slider,
            "category_data": category_data,
        }),
    ))
}

async fn livetv_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelDetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let channel_id = q
        .channel_id
        .ok_or(ApiError::BadRequest("channel_id is required"))?;
    let auth = authenticate_optional(&state, &headers).await;
    let (user_plan_id, _, purchased) =
        user_plan_and_purchases(&state.pool, auth.map(|u| u.id)).await?;

    let sql = format!("{CHANNEL_SELECT} WHERE c.id = ? AND c.deleted_at IS NULL LIMIT 1");
    let ch: ChannelRow = sqlx::query_as(&sql)
        .bind(channel_id)
        .fetch_optional(&state.pool)
        .await?
        .ok_or(ApiError::NotFound)?;

    let plans: Vec<PlanRow> = if let Some(lvl) = ch.plan_level {
        sqlx::query_as(
            "SELECT id, name, identifier, level, CAST(price AS DOUBLE) AS price, duration, duration_value, status \
             FROM plan WHERE deleted_at IS NULL AND level <= ?",
        )
        .bind(lvl)
        .fetch_all(&state.pool)
        .await?
    } else {
        Vec::new()
    };

    let more_rows: Vec<ChannelRow> = if let Some(cid) = ch.category_id {
        let more_sql = format!(
            "{CHANNEL_SELECT} WHERE c.category_id = ? AND c.id != ? AND c.deleted_at IS NULL AND c.status = 1"
        );
        sqlx::query_as(&more_sql)
            .bind(cid)
            .bind(ch.id)
            .fetch_all(&state.pool)
            .await?
    } else {
        Vec::new()
    };

    let poster = storage_url(ch.poster_url.as_deref(), "image", "livetv");
    let thumb = ch
        .thumb_url
        .as_deref()
        .filter(|s| !s.is_empty())
        .and_then(|p| storage_url(Some(p), "image", "livetv"))
        .or_else(|| poster.clone());

    let plans_json: Vec<Value> = plans
        .into_iter()
        .map(|p| {
            json!({
                "id": p.id,
                "name": p.name,
                "identifier": p.identifier,
                "level": p.level,
                "price": p.price,
                "duration": p.duration,
                "duration_value": p.duration_value,
                "status": p.status,
            })
        })
        .collect();

    let more_items: Vec<Value> = more_rows
        .iter()
        .map(|item| format_channel_v3(item, "mobile", user_plan_id, &purchased, None))
        .collect();

    Ok(ok_response(
        "Live TV details",
        json!({
            "id": ch.id,
            "name": ch.name,
            "slug": ch.slug,
            "access": ch.access,
            "plan_id": ch.plan_id,
            "plan_level": ch.plan_level.unwrap_or(0),
            "description": strip_tags(ch.description.as_deref()),
            "poster_image": poster,
            "category": ch.category_name,
            "plans": plans_json,
            "more_items": more_items,
            "status": ch.status,
            "poster_tv_image": storage_url(ch.poster_tv_url.as_deref(), "image", "livetv"),
            "thumbnail_image": thumb,
        }),
    ))
}

async fn livetv_details_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelDetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let channel_id = q
        .channel_id
        .ok_or(ApiError::BadRequest("channel_id is required"))?;
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers, None);
    let (user_plan_id, _, purchased) =
        user_plan_and_purchases(&state.pool, auth.map(|u| u.id)).await?;

    let sql = format!("{CHANNEL_SELECT} WHERE c.id = ? AND c.deleted_at IS NULL LIMIT 1");
    let ch: ChannelRow = sqlx::query_as(&sql)
        .bind(channel_id)
        .fetch_optional(&state.pool)
        .await?
        .ok_or(ApiError::NotFound)?;

    let (has_access, required_level) = compute_content_access(
        ch.access.as_deref(),
        ch.plan_id,
        ch.id,
        user_plan_id,
        &purchased,
    );

    let video_qualities = if has_access == 1 {
        let url = if ch.stream_type.as_deref() == Some("Embedded") {
            ch.embedded.clone()
        } else {
            ch.server_url.clone()
        };
        if ch.stream_type.is_some() || url.is_some() {
            vec![json!({
                "url_type": ch.stream_type,
                "url": url,
            })]
        } else {
            Vec::new()
        }
    } else {
        Vec::new()
    };

    let more_rows: Vec<ChannelRow> = if let Some(cid) = ch.category_id {
        let more_sql = format!(
            "{CHANNEL_SELECT} WHERE c.category_id = ? AND c.id != ? AND c.deleted_at IS NULL AND c.status = 1"
        );
        sqlx::query_as(&more_sql)
            .bind(cid)
            .bind(ch.id)
            .fetch_all(&state.pool)
            .await?
    } else {
        Vec::new()
    };

    let suggested: Vec<Value> = more_rows
        .iter()
        .map(|item| format_channel_v3(item, &device_type, user_plan_id, &purchased, None))
        .collect();

    Ok(ok_response(
        "Live TV details",
        json!({
            "id": ch.id,
            "details": {
                "name": ch.name,
                "name_bn": ch.name_bn,
                "name_en": ch.name,
                "type": "livetv",
                "access": ch.access,
                "is_device_supported": 1,
                "has_content_access": has_access,
                "required_plan_level": required_level,
                "description": strip_tags(ch.description.as_deref()),
                "description_bn": ch.description_bn,
                "description_en": ch.description,
                "thumbnail_image": storage_url(ch.poster_url.as_deref(), "image", "livetv"),
                "category": ch.category_name,
            },
            "video_qualities": video_qualities,
            "suggested_content": suggested,
        }),
    ))
}

async fn channel_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let (_, user_plan_level, _) = user_plan_and_purchases(&state.pool, auth.map(|u| u.id)).await?;

    let rows: Vec<ChannelRow> = if let Some(cid) = q.category_id {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 AND c.category_id = ? ORDER BY c.updated_at DESC"
        );
        sqlx::query_as(&sql)
            .bind(cid)
            .fetch_all(&state.pool)
            .await?
    } else {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 ORDER BY c.updated_at DESC"
        );
        sqlx::query_as(&sql).fetch_all(&state.pool).await?
    };

    let channels: Vec<Value> = rows
        .iter()
        .map(|ch| format_channel_v1(ch, user_plan_level))
        .collect();

    Ok(ok_response("Channel list", json!({ "channel": channels })))
}

async fn channel_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ChannelListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers, None);
    let (user_plan_id, _, purchased) =
        user_plan_and_purchases(&state.pool, auth.map(|u| u.id)).await?;
    let (_, per_page, offset) = pagination_bounds(q.page, q.per_page, 10);

    let rows: Vec<ChannelRow> = if let Some(cid) = q.category_id {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 AND c.category_id = ? \
             ORDER BY c.id DESC LIMIT ? OFFSET ?"
        );
        sqlx::query_as(&sql)
            .bind(cid)
            .bind(per_page)
            .bind(offset)
            .fetch_all(&state.pool)
            .await?
    } else {
        let sql = format!(
            "{CHANNEL_SELECT} WHERE c.deleted_at IS NULL AND c.status = 1 \
             ORDER BY c.id DESC LIMIT ? OFFSET ?"
        );
        sqlx::query_as(&sql)
            .bind(per_page)
            .bind(offset)
            .fetch_all(&state.pool)
            .await?
    };

    let channels: Vec<Value> = rows
        .iter()
        .map(|ch| format_channel_v3(ch, &device_type, user_plan_id, &purchased, None))
        .collect();

    Ok(ok_response("Channel list", json!({ "channel": channels })))
}
