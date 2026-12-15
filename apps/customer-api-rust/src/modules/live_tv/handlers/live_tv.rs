use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct ScheduleFilters {
    pub channel_id: Option<String>,
}

#[laravel::query]
pub struct ChannelDetailsFilters {
    pub channel_id: Option<String>,
}

#[laravel::query]
pub struct ChannelListFilters {
    pub category_id: Option<String>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow)]
struct CategoryRecord {
    id: String,
    name: Option<String>,
    file_url: Option<String>,
    status: i64,
}

#[derive(db::FromRow)]
struct ChannelRecord {
    id: String,
    category_id: Option<String>,
    category_name: Option<String>,
    name: Option<String>,
    name_bn: Option<String>,
    plan_id: Option<i64>,
    plan_level: Option<i64>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    status: i64,
    access: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
}

#[derive(db::FromRow)]
struct ScheduleRecord {
    id: i64,
    channel_id: String,
    channel_name: Option<String>,
    title: Option<String>,
    title_bn: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    program_type: Option<String>,
    status: Option<String>,
    starts_at: Option<String>,
    ends_at: Option<String>,
}

#[derive(Clone, Serialize)]
struct ChannelItem {
    id: String,
    category_id: Option<String>,
    category: Option<String>,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    access: Option<String>,
    plan_id: Option<i64>,
    plan_level: Option<i64>,
    status: i64,
    poster_image: Option<String>,
    poster_tv_image: Option<String>,
    is_paid: bool,
    show_premium_badge: bool,
}

#[derive(Serialize)]
struct ChannelListDetails {
    name: Option<String>,
    title: Option<String>,
    name_bn: Option<String>,
    name_en: Option<String>,
    description: String,
    description_bn: Option<String>,
    description_en: String,
    #[serde(rename = "type")]
    content_type: &'static str,
    access: Option<String>,
    is_device_supported: Option<i32>,
    has_content_access: i32,
    required_plan_level: i64,
    is_restricted: i32,
    category: Option<String>,
}

#[derive(Serialize)]
struct ChannelListItem {
    id: String,
    poster_image: Option<String>,
    poster_tv_image: Option<String>,
    details: ChannelListDetails,
}

#[derive(Serialize)]
struct CategoryGroup {
    id: String,
    name: Option<String>,
    category_image: Option<String>,
    status: i64,
    channel_data: Vec<ChannelItem>,
}

#[derive(Serialize)]
struct ScheduleItem {
    id: i64,
    channel_id: String,
    channel_name: Option<String>,
    title: Option<String>,
    title_bn: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    program_type: Option<String>,
    status: Option<String>,
    starts_at: Option<String>,
    ends_at: Option<String>,
}

pub async fn dashboard() -> laravel::Result<Json<serde_json::Value>> {
    let categories: Vec<CategoryRecord> = db::table("live_tv_category")
        .select(["id", "name", "file_url", "status"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .order_by(col("updated_at").desc())
        .order_by(col("id").desc())
        .limit(100)
        .get()
        .await?;

    let channels: Vec<ChannelRecord> = db::table("live_tv_channel")
        .left_join("plan", col("plan.id").eq(col("live_tv_channel.plan_id")))
        .left_join(
            "live_tv_category",
            col("live_tv_category.id").eq(col("live_tv_channel.category_id")),
        )
        .select([
            "live_tv_channel.id",
            "live_tv_channel.category_id",
            "live_tv_category.name as category_name",
            "live_tv_channel.name",
            "live_tv_channel.name_bn",
            "live_tv_channel.plan_id",
            "plan.level as plan_level",
            "live_tv_channel.slug",
            "live_tv_channel.description",
            "live_tv_channel.description_bn",
            "live_tv_channel.status",
            "live_tv_channel.access",
            "live_tv_channel.poster_url",
            "live_tv_channel.poster_tv_url",
        ])
        .filter(col("live_tv_channel.status").eq(1))
        .filter(col("live_tv_channel.deleted_at").is_null())
        .order_by(col("live_tv_channel.updated_at").desc())
        .order_by(col("live_tv_channel.id").desc())
        .limit(200)
        .get()
        .await?;

    let channel_items: Vec<ChannelItem> = channels.into_iter().map(map_channel).collect();
    let mut by_category: HashMap<String, Vec<ChannelItem>> = HashMap::new();
    for channel in &channel_items {
        if let Some(category_id) = channel.category_id.as_ref() {
            by_category
                .entry(category_id.clone())
                .or_default()
                .push(channel.clone());
        }
    }

    let category_groups: Vec<CategoryGroup> = categories
        .into_iter()
        .map(|category| {
            let group_channels = by_category.remove(&category.id).unwrap_or_default();
            CategoryGroup {
                id: category.id,
                name: category.name,
                category_image: public_asset_url(category.file_url, "livetv", "category"),
                status: category.status,
                channel_data: group_channels,
            }
        })
        .collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Live TV dashboard retrieved successfully",
        "data": {
            "category_data": category_groups,
            "all_channels": channel_items,
        },
    })))
}

pub async fn channel_list(Query(filters): Query<ChannelListFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let mut query = db::table("live_tv_channel")
        .left_join("plan", col("plan.id").eq(col("live_tv_channel.plan_id")))
        .left_join(
            "live_tv_category",
            col("live_tv_category.id").eq(col("live_tv_channel.category_id")),
        )
        .select([
            "live_tv_channel.id",
            "live_tv_channel.category_id",
            "live_tv_category.name as category_name",
            "live_tv_channel.name",
            "live_tv_channel.name_bn",
            "live_tv_channel.plan_id",
            "plan.level as plan_level",
            "live_tv_channel.slug",
            "live_tv_channel.description",
            "live_tv_channel.description_bn",
            "live_tv_channel.status",
            "live_tv_channel.access",
            "live_tv_channel.poster_url",
            "live_tv_channel.poster_tv_url",
        ])
        .filter(col("live_tv_channel.status").eq(1))
        .filter(col("live_tv_channel.deleted_at").is_null());

    if let Some(category_id) = filters.category_id {
        query = query.filter(col("live_tv_channel.category_id").eq(category_id));
    }

    let records = query
        .order_by(col("live_tv_channel.id").desc())
        .paginate::<ChannelRecord>(u64::from(filters.per_page.clamp(1, 100)))
        .await?
        .into_items();
    let channels: Vec<ChannelListItem> = records.into_iter().map(map_channel_list_item).collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Live TV channels retrieved successfully",
        "data": { "channel": channels },
    })))
}

pub async fn schedules(Query(filters): Query<ScheduleFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let now_utc = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();

    let mut query = db::table("live_tv_program_schedules")
        .join(
            "live_tv_channel",
            col("live_tv_channel.id").eq(col("live_tv_program_schedules.channel_id")),
        )
        .select([
            "live_tv_program_schedules.id",
            "live_tv_program_schedules.channel_id",
            "live_tv_channel.name as channel_name",
            "live_tv_program_schedules.title",
            "live_tv_program_schedules.title_bn",
            "live_tv_program_schedules.description",
            "live_tv_program_schedules.description_bn",
            "live_tv_program_schedules.program_type",
            "live_tv_program_schedules.status",
            "live_tv_program_schedules.starts_at",
            "live_tv_program_schedules.ends_at",
        ])
        .filter(col("live_tv_channel.deleted_at").is_null())
        .filter(col("live_tv_channel.status").eq(1))
        .filter(col("live_tv_program_schedules.status").is_in(["scheduled", "live"]))
        .filter(col("live_tv_program_schedules.ends_at").ge(&now_utc));

    if let Some(channel_id) = filters
        .channel_id
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
    {
        query = query.filter(col("live_tv_program_schedules.channel_id").eq(channel_id));
    }

    let records: Vec<ScheduleRecord> = query
        .order_by(col("live_tv_program_schedules.starts_at").asc())
        .limit(200)
        .get()
        .await?;

    let items: Vec<ScheduleItem> = records
        .into_iter()
        .map(|record| ScheduleItem {
            id: record.id,
            channel_id: record.channel_id,
            channel_name: record.channel_name,
            title: record.title,
            title_bn: record.title_bn,
            description: record.description,
            description_bn: record.description_bn,
            program_type: record.program_type,
            status: record.status,
            starts_at: record.starts_at,
            ends_at: record.ends_at,
        })
        .collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Live TV channel list",
        "data": items,
    })))
}

pub async fn show(Query(filters): Query<ChannelDetailsFilters>) -> laravel::Result<Response> {
    let Some(channel_id) = filters.channel_id.as_deref().map(str::trim).filter(|id| !id.is_empty()) else {
        return Ok((
            laravel::http::StatusCode::BAD_REQUEST,
            Json(serde_json::json!({"status": false, "message": "The channel_id parameter is required."})),
        )
            .into_response());
    };

    let record: Option<ChannelRecord> = db::table("live_tv_channel")
        .left_join("plan", col("plan.id").eq(col("live_tv_channel.plan_id")))
        .left_join(
            "live_tv_category",
            col("live_tv_category.id").eq(col("live_tv_channel.category_id")),
        )
        .select([
            "live_tv_channel.id",
            "live_tv_channel.category_id",
            "live_tv_category.name as category_name",
            "live_tv_channel.name",
            "live_tv_channel.name_bn",
            "live_tv_channel.plan_id",
            "plan.level as plan_level",
            "live_tv_channel.slug",
            "live_tv_channel.description",
            "live_tv_channel.description_bn",
            "live_tv_channel.status",
            "live_tv_channel.access",
            "live_tv_channel.poster_url",
            "live_tv_channel.poster_tv_url",
        ])
        .filter(col("live_tv_channel.id").eq(channel_id))
        .filter(col("live_tv_channel.status").eq(1))
        .filter(col("live_tv_channel.deleted_at").is_null())
        .first()
        .await?;
    let Some(record) = record else {
        return Ok((
            laravel::http::StatusCode::NOT_FOUND,
            Json(serde_json::json!({"status": false, "message": "Live TV channel not found."})),
        )
            .into_response());
    };
    let id = record.id;
    let name = record.name.clone();
    let details = serde_json::json!({
        "name": record.name,
        "name_bn": record.name_bn,
        "name_en": name,
        "type": "livetv",
        "access": record.access,
        "description": record.description.as_deref().map(ammonia::clean).unwrap_or_default(),
        "description_bn": record.description_bn.as_deref().map(ammonia::clean),
        "description_en": record.description,
        "thumbnail_image": public_asset_url(record.poster_url, "livetv", "image"),
        "category": record.category_name,
    });
    let suggested = db::table("live_tv_channel")
        .left_join("plan", col("plan.id").eq(col("live_tv_channel.plan_id")))
        .left_join(
            "live_tv_category",
            col("live_tv_category.id").eq(col("live_tv_channel.category_id")),
        )
        .select([
            "live_tv_channel.id",
            "live_tv_channel.category_id",
            "live_tv_category.name as category_name",
            "live_tv_channel.name",
            "live_tv_channel.name_bn",
            "live_tv_channel.plan_id",
            "plan.level as plan_level",
            "live_tv_channel.slug",
            "live_tv_channel.description",
            "live_tv_channel.description_bn",
            "live_tv_channel.status",
            "live_tv_channel.access",
            "live_tv_channel.poster_url",
            "live_tv_channel.poster_tv_url",
        ])
        .filter(col("live_tv_channel.category_id").eq(record.category_id.unwrap_or_default()))
        .filter(col("live_tv_channel.id").ne(id.as_str()))
        .filter(col("live_tv_channel.status").eq(1))
        .filter(col("live_tv_channel.deleted_at").is_null())
        .order_by(col("live_tv_channel.updated_at").desc())
        .limit(12)
        .get::<ChannelRecord>()
        .await?
        .into_iter()
        .map(map_channel)
        .collect::<Vec<_>>();

    Ok(Json(serde_json::json!({
        "status": true,
        "id": id,
        "details": details,
        "video_qualities": [],
        "suggested_content": suggested,
    }))
    .into_response())
}

fn map_channel(record: ChannelRecord) -> ChannelItem {
    let is_paid = matches!(
        record.access.as_deref().unwrap_or("free").to_ascii_lowercase().as_str(),
        "paid" | "premium" | "subscription"
    );

    ChannelItem {
        id: record.id,
        category_id: record.category_id,
        category: record.category_name,
        name: record.name,
        name_bn: record.name_bn,
        slug: record.slug,
        description: record.description,
        description_bn: record.description_bn,
        access: record.access,
        plan_id: record.plan_id,
        plan_level: record.plan_level,
        status: record.status,
        poster_image: public_asset_url(record.poster_url, "livetv", "image"),
        poster_tv_image: public_asset_url(record.poster_tv_url, "livetv", "image"),
        is_paid,
        show_premium_badge: is_paid,
    }
}

fn map_channel_list_item(record: ChannelRecord) -> ChannelListItem {
    let access = record.access.as_deref().unwrap_or("free").to_ascii_lowercase();
    let has_content_access = if access == "free" { 1 } else { 0 };
    let required_plan_level = record.plan_level.unwrap_or_default();
    let name = record.name;
    let description = record.description.unwrap_or_default();

    ChannelListItem {
        id: record.id,
        poster_image: public_asset_url(record.poster_url, "livetv", "image"),
        poster_tv_image: public_asset_url(record.poster_tv_url, "livetv", "image"),
        details: ChannelListDetails {
            name: name.clone(),
            title: name.clone(),
            name_en: name,
            name_bn: record.name_bn,
            description: ammonia::clean(&description),
            description_en: ammonia::clean(&description),
            description_bn: record.description_bn.as_deref().map(ammonia::clean),
            content_type: "livetv",
            access: record.access,
            is_device_supported: None,
            has_content_access,
            required_plan_level,
            is_restricted: 0,
            category: record.category_name,
        },
    }
}

#[cfg(test)]
mod tests {
    use super::{ChannelRecord, map_channel, map_channel_list_item};

    #[test]
    fn live_tv_channel_maps_public_metadata_without_stream_urls() {
        let item = map_channel(ChannelRecord {
            id: "019a7c11-2d72-7a20-a65f-11aa22334455".into(),
            category_id: Some("019a7c11-2d72-7a20-a65f-000000000001".into()),
            category_name: Some("Sacred Broadcasts".into()),
            name: Some("Makkah Live".into()),
            name_bn: Some("মক্কা লাইভ".into()),
            plan_id: None,
            plan_level: None,
            slug: Some("makkah-live".into()),
            description: Some("24/7 broadcast".into()),
            description_bn: None,
            status: 1,
            access: Some("free".into()),
            poster_url: Some("https://cdn.example.test/makkah.jpg".into()),
            poster_tv_url: None,
        });

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["name"], "Makkah Live");
        assert_eq!(json["is_paid"], false);
        assert!(json.get("stream_url").is_none());
        assert!(json.get("server_url").is_none());
    }

    #[test]
    fn channel_list_keeps_flutter_nested_details_and_does_not_grant_paid_access() {
        let item = map_channel_list_item(ChannelRecord {
            id: "019a7c11-2d72-7a20-a65f-11aa22334455".into(),
            category_id: Some("019a7c11-2d72-7a20-a65f-000000000001".into()),
            category_name: Some("Sacred Broadcasts".into()),
            name: Some("Makkah Live".into()),
            name_bn: Some("মক্কা লাইভ".into()),
            plan_id: Some(2),
            plan_level: Some(3),
            slug: Some("makkah-live".into()),
            description: Some("24/7 broadcast".into()),
            description_bn: None,
            status: 1,
            access: Some("paid".into()),
            poster_url: None,
            poster_tv_url: None,
        });

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["details"]["type"], "livetv");
        assert_eq!(json["details"]["has_content_access"], 0);
        assert_eq!(json["details"]["required_plan_level"], 3);
        assert!(json.get("stream_url").is_none());
    }
}
