use std::collections::{HashMap, HashSet};

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json};

use crate::http::assets::public_asset_url;
use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[laravel::query]
pub struct ViewerListFilters {
    pub profile_id: Option<i64>,
    pub r#type: Option<String>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow)]
struct WatchlistRow {
    id: i64,
    entertainment_id: Option<String>,
    item_type: Option<String>,
}

#[derive(db::FromRow)]
struct EntertainmentRow {
    id: String,
    name: Option<String>,
    description: Option<String>,
    movie_access: Option<String>,
    imdb_rating: Option<String>,
    plan_id: Option<i64>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
}

#[derive(db::FromRow)]
struct VideoRow {
    id: i64,
    name: Option<String>,
    description: Option<String>,
    access: Option<String>,
    imdb_rating: Option<i64>,
    plan_id: Option<i64>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
}

#[derive(db::FromRow)]
struct SubscriptionAccess {
    plan_id: Option<i64>,
    plan_type: Option<String>,
}

#[derive(db::FromRow)]
struct ViewerProfile {
    is_child_profile: i64,
}

#[derive(db::FromRow)]
struct PurchasedItem {
    movie_id: String,
    item_type: String,
}

#[derive(Serialize)]
struct WatchlistItem {
    id: i64,
    poster_image: Option<String>,
    poster_tv_image: Option<String>,
    details: WatchlistDetails,
}

#[derive(Serialize)]
struct WatchlistDetails {
    id: String,
    #[serde(rename = "type")]
    item_type: String,
    name: Option<String>,
    description: String,
    imdb_rating: Option<String>,
    access: Option<String>,
    season_data: Option<Vec<Value>>,
    required_plan_level: i64,
    is_device_supported: i32,
    has_content_access: i32,
}

pub async fn watch_list(Query(filters): Query<ViewerListFilters>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let Some(profile_id) = viewer.active_profile_id else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    if filters.profile_id.is_some_and(|requested| requested != profile_id) {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The requested profile is not active on this device.",
        ));
    }
    let profile: Option<ViewerProfile> = db::table("user_multi_profiles")
        .select(["is_child_profile"])
        .filter(col("id").eq(profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(profile) = profile else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "The active viewing profile is no longer available.",
        ));
    };
    let is_child_profile = profile.is_child_profile != 0;

    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let mut query = db::table("watchlists")
        .select(["id", "entertainment_id", "type as item_type", "updated_at"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id))
        .filter(col("deleted_at").is_null());
    if let Some(item_type) = filters
        .r#type
        .as_deref()
        .filter(|value| !value.is_empty() && *value != "all")
    {
        query = query.filter(col("type").eq(item_type));
    }
    let entries: Vec<WatchlistRow> = query
        .order_by(col("updated_at").desc())
        .order_by(col("id").desc())
        .paginate::<WatchlistRow>(per_page)
        .await?
        .into_items();

    let entertainment_ids: Vec<String> = entries
        .iter()
        .filter(|entry| matches!(entry.item_type.as_deref(), Some("movie" | "tvshow")))
        .filter_map(|entry| entry.entertainment_id.clone())
        .collect();
    let video_ids: Vec<i64> = entries
        .iter()
        .filter(|entry| entry.item_type.as_deref() == Some("video"))
        .filter_map(|entry| entry.entertainment_id.as_deref().and_then(parse_legacy_video_id))
        .collect();

    let mut entertainment_query = db::table("entertainments")
        .select([
            "id",
            "name",
            "description",
            "movie_access",
            "IMDb_rating as imdb_rating",
            "plan_id",
            "poster_url",
            "poster_tv_url",
        ])
        .filter(col("id").is_in(&entertainment_ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if is_child_profile {
        entertainment_query = entertainment_query.filter(col("is_restricted").eq(0));
    }
    let entertainments: HashMap<String, EntertainmentRow> = if entertainment_ids.is_empty() {
        HashMap::new()
    } else {
        entertainment_query
            .get::<EntertainmentRow>()
            .await?
            .into_iter()
            .map(|item| (item.id.clone(), item))
            .collect()
    };
    let mut video_query = db::table("videos")
        .select([
            "id",
            "name",
            "description",
            "access",
            "IMDb_rating as imdb_rating",
            "plan_id",
            "poster_url",
            "poster_tv_url",
        ])
        .filter(col("id").is_in(&video_ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if is_child_profile {
        video_query = video_query.filter(col("is_restricted").eq(0));
    }
    let videos: HashMap<i64, VideoRow> = if video_ids.is_empty() {
        HashMap::new()
    } else {
        video_query
            .get::<VideoRow>()
            .await?
            .into_iter()
            .map(|item| (item.id, item))
            .collect()
    };

    let subscription: Option<SubscriptionAccess> = db::table("subscriptions")
        .select(["plan_id", "plan_type"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("status").eq("active"))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .first()
        .await?;
    let current_plan_id = subscription.as_ref().and_then(|item| item.plan_id).unwrap_or_default();
    let is_device_supported = device_supported(
        subscription.as_ref().and_then(|item| item.plan_type.as_deref()),
        request.header("user-agent").unwrap_or_default(),
    );

    let pay_per_view_ids: Vec<String> = entries
        .iter()
        .filter_map(|entry| entry.entertainment_id.clone())
        .collect();
    let purchased: HashSet<(String, String)> = if pay_per_view_ids.is_empty() {
        HashSet::new()
    } else {
        let now_utc = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        db::table("pay_per_views")
            .select(["movie_id", "type as item_type"])
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("movie_id").is_in(&pay_per_view_ids))
            .filter(col("view_expiry_date").is_null() | col("view_expiry_date").gt(now_utc))
            .get::<PurchasedItem>()
            .await?
            .into_iter()
            .map(|item| (item.item_type.to_ascii_lowercase(), item.movie_id))
            .collect()
    };

    let user_agent = request.header("user-agent").unwrap_or_default();
    let items = entries
        .into_iter()
        .filter_map(|entry| {
            let id = entry.entertainment_id?;
            let item_type = entry.item_type?;
            let (name, description, access, rating, plan_id, poster, poster_tv) = match item_type.as_str() {
                "movie" | "tvshow" => {
                    let item = entertainments.get(&id)?;
                    (
                        item.name.clone(),
                        item.description.clone().unwrap_or_default(),
                        item.movie_access.clone(),
                        item.imdb_rating.clone(),
                        item.plan_id.unwrap_or_default(),
                        item.poster_url.clone(),
                        item.poster_tv_url.clone(),
                    )
                }
                "video" => {
                    let video_id = parse_legacy_video_id(&id)?;
                    let item = videos.get(&video_id)?;
                    (
                        item.name.clone(),
                        item.description.clone().unwrap_or_default(),
                        item.access.clone(),
                        item.imdb_rating.map(|rating| rating.to_string()),
                        item.plan_id.unwrap_or_default(),
                        item.poster_url.clone(),
                        item.poster_tv_url.clone(),
                    )
                }
                _ => return None,
            };
            let access = access.filter(|value| !value.trim().is_empty());
            let (has_content_access, required_plan_level) =
                match access.as_deref().map(str::to_ascii_lowercase).as_deref() {
                    Some("free") => (1, 0),
                    Some("paid") => (i32::from(current_plan_id >= plan_id && current_plan_id > 0), plan_id),
                    Some("pay-per-view") => (
                        i32::from(purchased.contains(&(item_type.to_ascii_lowercase(), id.clone()))),
                        0,
                    ),
                    _ => (0, 0),
                };
            let poster_type = if item_type == "video" {
                "video"
            } else {
                item_type.as_str()
            };
            Some(WatchlistItem {
                id: entry.id,
                poster_image: public_asset_url(
                    if is_tv_device(user_agent) {
                        poster_tv.clone().or(poster.clone())
                    } else {
                        poster.clone()
                    },
                    poster_type,
                    "image",
                ),
                poster_tv_image: public_asset_url(poster_tv, poster_type, "image"),
                details: WatchlistDetails {
                    id,
                    item_type,
                    name,
                    description: ammonia::clean(&description),
                    imdb_rating: rating,
                    access,
                    season_data: None,
                    required_plan_level,
                    is_device_supported,
                    has_content_access,
                },
            })
        })
        .collect::<Vec<_>>();

    Ok(Json(json!({"status": true, "message": "Watch list", "data": items})).into_response())
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({"status": false, "message": message, "code": status.as_u16()})),
    )
        .into_response()
}

fn parse_legacy_video_id(raw: &str) -> Option<i64> {
    raw.parse::<i64>().ok().filter(|id| *id > 0)
}

pub(super) fn is_tv_device(user_agent: &str) -> bool {
    let normalized = user_agent.to_ascii_lowercase();
    !normalized.contains("mobile")
        && ["smart-tv", "tv", "hbbtv"]
            .iter()
            .any(|needle| normalized.contains(needle))
}

pub(super) fn device_supported(plan_type: Option<&str>, user_agent: &str) -> i32 {
    let Some(plan_type) = plan_type else { return 1 };
    let Ok(plan_type) = serde_json::from_str::<Value>(plan_type) else {
        return 1;
    };
    let Some(limitation) = plan_type.as_array().and_then(|items| {
        items
            .iter()
            .find(|item| item.get("slug").and_then(Value::as_str) == Some("supported-device-type"))
    }) else {
        return 1;
    };
    if limitation.get("limitation_value").and_then(value_as_enabled) != Some(true) {
        return 1;
    }
    let limits_value = limitation.get("limit");
    let limits_owned;
    let limits = match limits_value {
        Some(Value::Object(object)) => object,
        Some(Value::String(raw)) => {
            let Ok(Value::Object(object)) = serde_json::from_str::<Value>(raw) else {
                return 0;
            };
            limits_owned = object;
            &limits_owned
        }
        _ => return 0,
    };
    let user_agent = user_agent.to_ascii_lowercase();
    let device = if is_tv_device(&user_agent) {
        "tv"
    } else if user_agent.contains("mobile") {
        "mobile"
    } else {
        "desktop"
    };
    let permitted = limits.get(device).and_then(value_as_enabled).unwrap_or(false)
        || (device == "desktop" && limits.get("laptop").and_then(value_as_enabled) == Some(true));
    i32::from(permitted)
}

fn value_as_enabled(value: &Value) -> Option<bool> {
    match value {
        Value::Bool(enabled) => Some(*enabled),
        Value::Number(number) => number.as_i64().map(|number| number == 1),
        Value::String(value) => Some(matches!(value.as_str(), "1" | "true")),
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::{WatchlistDetails, device_supported, is_tv_device, parse_legacy_video_id};

    #[test]
    fn supported_device_limit_defaults_open_and_respects_plan_allowlist() {
        assert_eq!(device_supported(None, "OTT mobile/1"), 1);
        assert_eq!(
            device_supported(
                Some(r#"[{"slug":"supported-device-type","limitation_value":1,"limit":{"mobile":1,"desktop":0}}]"#),
                "OTT mobile/1"
            ),
            1
        );
        assert_eq!(
            device_supported(
                Some(r#"[{"slug":"supported-device-type","limitation_value":1,"limit":{"mobile":1,"desktop":0}}]"#),
                "Mozilla desktop"
            ),
            0
        );
    }

    #[test]
    fn tv_detection_uses_the_same_user_agent_tokens_as_php() {
        assert!(is_tv_device("Smart-TV device"));
        assert!(!is_tv_device("mobile device"));
    }

    #[test]
    fn catalog_watchlist_ids_keep_uuid_values_and_legacy_video_ids_parse_as_integers() {
        let id = "0194a91b-2fe4-7d1c-a152-1ed811872153".to_owned();
        let details = WatchlistDetails {
            id,
            item_type: "movie".to_owned(),
            name: Some("Movie".to_owned()),
            description: String::new(),
            imdb_rating: None,
            access: Some("free".to_owned()),
            season_data: None,
            required_plan_level: 0,
            is_device_supported: 1,
            has_content_access: 1,
        };
        let details = serde_json::to_value(details).expect("watchlist details serialize");
        assert_eq!(details["id"], "0194a91b-2fe4-7d1c-a152-1ed811872153");
        assert_eq!(parse_legacy_video_id("42"), Some(42));
        assert_eq!(parse_legacy_video_id("not-a-number"), None);
        assert_eq!(parse_legacy_video_id("0"), None);
    }
}
