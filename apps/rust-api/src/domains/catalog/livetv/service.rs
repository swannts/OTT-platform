use std::collections::{HashMap, HashSet};

use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::{
    shared::{pagination_bounds, storage_url},
    ApiError,
};

use super::{
    models::{ChannelListQuery, ChannelRow},
    repository,
};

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

    let sub = repository::fetch_user_active_subscription(pool, uid).await?;
    let (plan_id, plan_level) = match sub {
        Some((pid, lvl)) => (pid, lvl.unwrap_or(0)),
        None => (0, 0),
    };

    let ppv_rows = repository::fetch_user_livetv_ppv_ids(pool, uid).await?;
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

pub async fn get_livetv_dashboard(
    pool: &MySqlPool,
    user_id: Option<u64>,
) -> Result<Value, ApiError> {
    let (_, user_plan_level, _) = user_plan_and_purchases(pool, user_id).await?;

    let slider_rows = repository::fetch_slider_channels(pool, 6).await?;
    let all_rows = repository::fetch_all_active_channels(pool).await?;
    let categories = repository::fetch_active_categories(pool).await?;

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

    Ok(json!({
        "slider": slider,
        "category_data": category_data,
    }))
}

pub async fn get_livetv_dashboard_v2(
    pool: &MySqlPool,
    user_id: Option<u64>,
) -> Result<Value, ApiError> {
    let (_, user_plan_level, _) = user_plan_and_purchases(pool, user_id).await?;

    let slider_rows = repository::fetch_slider_channels(pool, 6).await?;
    let categories = repository::fetch_active_categories(pool).await?;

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

    Ok(json!({
        "slider": slider,
        "category_data": category_data,
    }))
}

pub async fn get_livetv_dashboard_v3(
    pool: &MySqlPool,
    user_id: Option<u64>,
    device_type: &str,
) -> Result<Value, ApiError> {
    let (user_plan_id, _, purchased) = user_plan_and_purchases(pool, user_id).await?;
    let banner_enabled = repository::fetch_banner_setting(pool).await?;
    let all_channels = repository::fetch_all_active_channels(pool).await?;

    let mut channel_map: HashMap<u64, &ChannelRow> = HashMap::with_capacity(all_channels.len());
    let mut by_cat: HashMap<u64, Vec<Value>> = HashMap::new();
    for ch in &all_channels {
        channel_map.insert(ch.id, ch);
        if let Some(cid) = ch.category_id {
            by_cat.entry(cid).or_default().push(format_channel_v3(
                ch,
                device_type,
                user_plan_id,
                &purchased,
                None,
            ));
        }
    }

    let slider = if banner_enabled.as_deref() == Some("1") {
        let banners = repository::fetch_livetv_banners(pool, 5).await?;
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
                    device_type,
                    user_plan_id,
                    &purchased,
                    poster_override,
                ))
            })
            .collect::<Vec<_>>()
    } else {
        Vec::new()
    };

    let categories = repository::fetch_active_categories(pool).await?;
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

    Ok(json!({
        "slider": slider,
        "category_data": category_data,
    }))
}

pub async fn get_livetv_details(
    pool: &MySqlPool,
    user_id: Option<u64>,
    channel_id: Option<u64>,
) -> Result<Value, ApiError> {
    let channel_id = channel_id.ok_or(ApiError::BadRequest("channel_id is required"))?;
    let (user_plan_id, _, purchased) = user_plan_and_purchases(pool, user_id).await?;

    let ch = repository::fetch_channel_by_id(pool, channel_id)
        .await?
        .ok_or(ApiError::NotFound)?;

    let plans = if let Some(lvl) = ch.plan_level {
        repository::fetch_plans_up_to_level(pool, lvl).await?
    } else {
        Vec::new()
    };

    let more_rows = if let Some(cid) = ch.category_id {
        repository::fetch_more_channels_in_category(pool, cid, ch.id).await?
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

    Ok(json!({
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
    }))
}

pub async fn get_livetv_details_v3(
    pool: &MySqlPool,
    user_id: Option<u64>,
    device_type: &str,
    channel_id: Option<u64>,
) -> Result<Value, ApiError> {
    let channel_id = channel_id.ok_or(ApiError::BadRequest("channel_id is required"))?;
    let (user_plan_id, _, purchased) = user_plan_and_purchases(pool, user_id).await?;

    let ch = repository::fetch_channel_by_id(pool, channel_id)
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

    let more_rows = if let Some(cid) = ch.category_id {
        repository::fetch_more_channels_in_category(pool, cid, ch.id).await?
    } else {
        Vec::new()
    };

    let suggested: Vec<Value> = more_rows
        .iter()
        .map(|item| format_channel_v3(item, device_type, user_plan_id, &purchased, None))
        .collect();

    Ok(json!({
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
    }))
}

pub async fn get_channel_list(
    pool: &MySqlPool,
    user_id: Option<u64>,
    category_id: Option<u64>,
) -> Result<Value, ApiError> {
    let (_, user_plan_level, _) = user_plan_and_purchases(pool, user_id).await?;
    let rows = repository::fetch_channels_filtered(pool, category_id).await?;

    let channels: Vec<Value> = rows
        .iter()
        .map(|ch| format_channel_v1(ch, user_plan_level))
        .collect();

    Ok(json!({ "channel": channels }))
}

pub async fn get_channel_list_v3(
    pool: &MySqlPool,
    user_id: Option<u64>,
    device_type: &str,
    query: ChannelListQuery,
) -> Result<Value, ApiError> {
    let (user_plan_id, _, purchased) = user_plan_and_purchases(pool, user_id).await?;
    let (_, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);

    let rows =
        repository::fetch_channels_paginated(pool, query.category_id, per_page, offset).await?;

    let channels: Vec<Value> = rows
        .iter()
        .map(|ch| format_channel_v3(ch, device_type, user_plan_id, &purchased, None))
        .collect();

    Ok(json!({ "channel": channels }))
}
