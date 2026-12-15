use std::collections::HashSet;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::assets::public_asset_url;
use crate::modules::authentication::resolve_customer_viewer;

#[laravel::query]
pub struct PayPerViewCatalogFilters {
    pub page: Option<String>,
    pub per_page: Option<String>,
    pub is_restricted: Option<i64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
}

#[derive(db::FromRow)]
struct CatalogSetting {
    name: String,
    val: Option<String>,
}

#[derive(db::FromRow)]
struct ChildProfile {
    is_child_profile: Option<i64>,
}

#[derive(db::FromRow)]
struct MovieRecord {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    r#type: Option<String>,
    release_date: Option<String>,
    trailer_url: Option<String>,
    trailer_url_type: Option<String>,
    is_restricted: Option<i64>,
    imdb_rating: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    movie_access: Option<String>,
    blurhash: Option<String>,
}

#[derive(db::FromRow)]
struct VideoRecord {
    id: i64,
    name: Option<String>,
    name_bn: Option<String>,
    release_date: Option<String>,
    trailer_url: Option<String>,
    trailer_url_type: Option<String>,
    is_restricted: Option<i64>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    access: Option<String>,
}

#[derive(db::FromRow)]
struct EpisodeRecord {
    id: i64,
    name: Option<String>,
    release_date: Option<String>,
    trailer_url: Option<String>,
    trailer_url_type: Option<String>,
    is_restricted: Option<i64>,
    imdb_rating: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    access: Option<String>,
    season_id: Option<i64>,
    duration: Option<String>,
}

#[derive(db::FromRow)]
struct SeasonRecord {
    id: i64,
    name: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    access: Option<String>,
    entertainment_id: Option<i64>,
}

#[derive(db::FromRow)]
struct PurchasedContent {
    movie_id: String,
}

#[derive(db::FromRow)]
struct CustomerSubscription {
    plan_type: Option<String>,
}

#[derive(db::FromRow)]
struct DateFormatSetting {
    val: Option<String>,
}

struct PpvItem<'a> {
    id: &'a str,
    name: Option<String>,
    name_bn: Option<String>,
    kind: &'a str,
    release_date: Option<String>,
    access: &'a str,
    is_restricted: i64,
    imdb_rating: Option<String>,
    poster: Option<String>,
    poster_tv: Option<String>,
    trailer: Option<String>,
    trailer_type: Option<String>,
    blurhash: Option<String>,
    purchased: bool,
    asset_kind: &'a str,
    is_device_supported: i32,
}

pub async fn index(Query(filters): Query<PayPerViewCatalogFilters>, request: Request) -> laravel::Result<Response> {
    let page = match positive_integer(filters.page.as_deref(), 1) {
        Ok(value) => value,
        Err(()) => return Ok(validation_error("Invalid page parameter")),
    };
    let per_page = match filters.per_page.as_deref() {
        None | Some("") => 0,
        Some(value) => match value.parse::<i64>() {
            Ok(value) if value > 0 => value as u64,
            Ok(_) => 0,
            Err(_) => return Ok(validation_error("Invalid per_page parameter")),
        },
    };
    let content_type = filters.content_type.as_deref().unwrap_or("all");

    let viewer = resolve_customer_viewer(&request).await?;
    let user_id = viewer.as_ref().map(|customer| customer.user_id);
    let child_profile = match viewer.as_ref().and_then(|customer| customer.active_profile_id) {
        Some(profile_id) => {
            let profile: Option<ChildProfile> = db::table("user_multi_profiles")
                .select(["is_child_profile"])
                .filter(col("id").eq(profile_id))
                .filter(col("user_id").eq(user_id.unwrap_or_default()))
                .filter(col("deleted_at").is_null())
                .first()
                .await?;
            profile.and_then(|profile| profile.is_child_profile).unwrap_or(0) == 1
        }
        None => false,
    };
    let restricted = if child_profile { Some(0) } else { filters.is_restricted };
    let enabled = enabled_modules().await?;
    let date_format_setting: Option<DateFormatSetting> = db::table("settings")
        .select(["val"])
        .filter(col("name").eq("default_date_format"))
        .first()
        .await?;
    let configured_date_format = date_format_setting
        .and_then(|setting| setting.val)
        .filter(|format| !format.trim().is_empty())
        .unwrap_or_else(|| "Y-m-d".to_owned());
    let purchased_ids = match user_id {
        Some(user_id) => db::table("pay_per_views")
            .select(["CAST(movie_id AS CHAR) as movie_id"])
            .filter(col("user_id").eq(user_id))
            .get::<PurchasedContent>()
            .await?
            .into_iter()
            .map(|purchase| purchase.movie_id)
            .collect::<HashSet<_>>(),
        None => HashSet::new(),
    };

    let user_agent = request.header("user-agent").unwrap_or_default();
    let output_date_format = ppv_date_format(&configured_date_format, user_agent);
    let is_tv = crate::modules::engagement::handlers::viewer_lists::is_tv_device(user_agent);
    let subscription = match user_id {
        Some(user_id) => {
            db::table("subscriptions")
                .select(["plan_type"])
                .filter(col("user_id").eq(user_id))
                .filter(col("status").eq("active"))
                .filter(col("deleted_at").is_null())
                .order_by(col("id").desc())
                .first::<CustomerSubscription>()
                .await?
        }
        None => None,
    };
    let is_device_supported = crate::modules::engagement::handlers::viewer_lists::device_supported(
        subscription
            .as_ref()
            .and_then(|subscription| subscription.plan_type.as_deref()),
        user_agent,
    );
    let mut items: Vec<(String, Value)> = Vec::new();

    if enabled.contains("movie") && matches!(content_type, "all" | "movie") {
        let mut query = db::table("entertainments")
            .select([
                "id",
                "name",
                "name_bn",
                "type",
                "release_date",
                "trailer_url",
                "trailer_url_type",
                "is_restricted",
                "IMDb_rating as imdb_rating",
                "poster_url",
                "poster_tv_url",
                "movie_access",
                "blurhash",
            ])
            .filter(col("type").eq("movie"))
            .filter(col("movie_access").eq("pay-per-view"))
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null());
        if let Some(restricted) = restricted {
            query = query.filter(col("is_restricted").eq(restricted));
        }
        let records = query.order_by(col("id").desc()).limit(20).get::<MovieRecord>().await?;
        items.extend(records.into_iter().map(|record| {
            let id = record.id.clone();
            let poster = if is_tv {
                record.poster_tv_url.clone().or(record.poster_url.clone())
            } else {
                record.poster_url.clone()
            };
            let item = content_item(PpvItem {
                id: &id,
                name: record.name,
                name_bn: record.name_bn,
                kind: record.r#type.as_deref().unwrap_or("movie"),
                release_date: format_release_date(record.release_date.as_deref(), output_date_format),
                access: record.movie_access.as_deref().unwrap_or("pay-per-view"),
                is_restricted: record.is_restricted.unwrap_or(0),
                imdb_rating: record.imdb_rating,
                poster,
                poster_tv: record.poster_tv_url,
                trailer: record.trailer_url,
                trailer_type: record.trailer_url_type,
                blurhash: record.blurhash,
                purchased: purchased_ids.contains(&id),
                asset_kind: if record.r#type.as_deref() == Some("tvshow") {
                    "tvshow"
                } else {
                    "movie"
                },
                is_device_supported,
            });
            (record.release_date.unwrap_or_default(), item)
        }));
    }

    if enabled.contains("tvshow") && matches!(content_type, "all" | "tvshow") {
        let mut shows_query = db::table("entertainments")
            .select([
                "id",
                "name",
                "name_bn",
                "type",
                "release_date",
                "trailer_url",
                "trailer_url_type",
                "is_restricted",
                "IMDb_rating as imdb_rating",
                "poster_url",
                "poster_tv_url",
                "movie_access",
                "blurhash",
            ])
            .filter(col("type").eq("tvshow"))
            .filter(col("movie_access").eq("pay-per-view"))
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null());
        if let Some(restricted) = restricted {
            shows_query = shows_query.filter(col("is_restricted").eq(restricted));
        }
        let shows = shows_query
            .order_by(col("id").desc())
            .limit(20)
            .get::<MovieRecord>()
            .await?;
        items.extend(shows.into_iter().map(|record| {
            let id = record.id.clone();
            let poster = if is_tv {
                record.poster_tv_url.clone().or(record.poster_url.clone())
            } else {
                record.poster_url.clone()
            };
            let item = content_item(PpvItem {
                id: &id,
                name: record.name,
                name_bn: record.name_bn,
                kind: "tvshow",
                release_date: format_release_date(record.release_date.as_deref(), output_date_format),
                access: record.movie_access.as_deref().unwrap_or("pay-per-view"),
                is_restricted: record.is_restricted.unwrap_or(0),
                imdb_rating: record.imdb_rating,
                poster,
                poster_tv: record.poster_tv_url,
                trailer: record.trailer_url,
                trailer_type: record.trailer_url_type,
                blurhash: record.blurhash,
                purchased: purchased_ids.contains(&id),
                asset_kind: "tvshow",
                is_device_supported,
            });
            (record.release_date.unwrap_or_default(), item)
        }));

        let seasons_query = db::table("seasons")
            .select([
                "id",
                "name",
                "poster_url",
                "poster_tv_url",
                "access",
                "entertainment_id",
            ])
            .filter(col("access").eq("pay-per-view"))
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null());
        // PHP's V3 endpoint currently does not apply is_restricted to seasons.
        let seasons = seasons_query
            .order_by(col("id").desc())
            .limit(20)
            .get::<SeasonRecord>()
            .await?;
        items.extend(seasons.into_iter().map(|record| {
            let id = record.id.to_string();
            let poster = if is_tv {
                record.poster_tv_url.clone().or(record.poster_url.clone())
            } else {
                record.poster_url.clone()
            };
            let poster_image = public_asset_url(poster, "season", "image");
            let poster_tv_image = public_asset_url(record.poster_tv_url, "season", "image");
            let item = json!({
                "id": record.id,
                "poster_image": poster_image,
                "poster_tv_image": poster_tv_image,
                "details": {
                    "name": record.name,
                    "type": "season",
                    "release_date": Value::Null,
                    "movie_access": record.access,
                    "access": record.access,
                    "is_restricted": 0,
                    "is_device_supported": is_device_supported,
                    "has_content_access": i32::from(purchased_ids.contains(&id)),
                    "required_plan_level": 0,
                    "tv_show_data": { "id": record.entertainment_id }
                }
            });
            (String::new(), item)
        }));

        let mut episodes_query = db::table("episodes")
            .select([
                "id",
                "name",
                "release_date",
                "trailer_url",
                "trailer_url_type",
                "is_restricted",
                "IMDb_rating as imdb_rating",
                "poster_url",
                "poster_tv_url",
                "access",
                "season_id",
                "duration",
            ])
            .filter(col("access").eq("pay-per-view"))
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null());
        if let Some(restricted) = restricted {
            episodes_query = episodes_query.filter(col("is_restricted").eq(restricted));
        }
        let episodes = episodes_query
            .order_by(col("id").desc())
            .limit(20)
            .get::<EpisodeRecord>()
            .await?;
        items.extend(episodes.into_iter().map(|record| {
            let id = record.id.to_string();
            let poster = if is_tv {
                record.poster_tv_url.clone().or(record.poster_url.clone())
            } else {
                record.poster_url.clone()
            };
            let poster = public_asset_url(poster, "episode", "image");
            let poster_tv = public_asset_url(record.poster_tv_url, "episode", "image");
            let item = json!({
                "id": record.id,
                "poster_image": poster,
                "poster_tv_image": poster_tv,
                "details": {
                    "name": record.name,
                    "title": record.name,
                    "type": "episode",
                    "release_date": record.release_date.as_deref().map(|value| format_release_date(Some(value), output_date_format).unwrap_or_default()),
                    "access": record.access,
                    "is_restricted": record.is_restricted.unwrap_or(0),
                    "is_device_supported": is_device_supported,
                    "has_content_access": i32::from(purchased_ids.contains(&id)),
                    "required_plan_level": 0,
                    "imdb_rating": record.imdb_rating,
                    "duration": record.duration,
                    "tv_show_data": { "id": record.season_id, "season_id": record.season_id },
                    "season_data": Value::Null
                },
                "trailer_data": {
                    "trailer_url_type": record.trailer_url_type,
                    "trailer_url": if record.trailer_url_type.as_deref() == Some("Local") {
                        public_asset_url(record.trailer_url, "episode", "video")
                    } else {
                        record.trailer_url
                    }
                },
                "download_data": [],
                "rental_data": []
            });
            (record.release_date.unwrap_or_default(), item)
        }));
    }

    if enabled.contains("video") && matches!(content_type, "all" | "video") {
        let mut query = db::table("videos")
            .select([
                "id",
                "name",
                "name_bn",
                "release_date",
                "trailer_url",
                "trailer_url_type",
                "is_restricted",
                "poster_url",
                "poster_tv_url",
                "access",
            ])
            .filter(col("access").eq("pay-per-view"))
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null());
        if let Some(restricted) = restricted {
            query = query.filter(col("is_restricted").eq(restricted));
        }
        let records = query.order_by(col("id").desc()).limit(20).get::<VideoRecord>().await?;
        items.extend(records.into_iter().map(|record| {
            let id = record.id.to_string();
            let poster = if is_tv {
                record.poster_tv_url.clone().or(record.poster_url.clone())
            } else {
                record.poster_url.clone()
            };
            let item = content_item(PpvItem {
                id: &id,
                name: record.name,
                name_bn: record.name_bn,
                kind: "video",
                release_date: format_release_date(record.release_date.as_deref(), output_date_format),
                access: record.access.as_deref().unwrap_or("pay-per-view"),
                is_restricted: record.is_restricted.unwrap_or(0),
                imdb_rating: None,
                poster,
                poster_tv: record.poster_tv_url,
                trailer: record.trailer_url,
                trailer_type: record.trailer_url_type,
                blurhash: None,
                purchased: purchased_ids.contains(&id),
                asset_kind: "video",
                is_device_supported,
            });
            (record.release_date.unwrap_or_default(), item)
        }));
    }

    items.sort_by(|left, right| right.0.cmp(&left.0));
    let offset = usize::try_from(page.saturating_sub(1))
        .unwrap_or(usize::MAX)
        .saturating_mul(per_page as usize);
    let selected = if per_page == 0 {
        items.into_iter().map(|(_, item)| item).collect::<Vec<_>>()
    } else {
        items
            .into_iter()
            .skip(offset)
            .take(per_page as usize)
            .map(|(_, item)| item)
            .collect::<Vec<_>>()
    };
    Ok(Json(json!({ "status": true, "data": selected })).into_response())
}

fn content_item(item: PpvItem<'_>) -> Value {
    let poster_image = public_asset_url(item.poster, item.asset_kind, "image");
    let poster_tv_image = public_asset_url(item.poster_tv, item.asset_kind, "image");
    let release_date = item.release_date.filter(|value| !value.is_empty());
    let title = item.name.clone();
    let name_en = item.name.clone();
    let trailer = if item.trailer_type.as_deref() == Some("Local") {
        public_asset_url(item.trailer, item.asset_kind, "video")
    } else {
        item.trailer
    };
    json!({
        "id": item.id,
        "poster_image": poster_image,
        "poster_tv_image": poster_tv_image,
        "blurhash": item.blurhash,
        "details": {
            "name": item.name,
            "title": title,
            "name_bn": item.name_bn,
            "name_en": name_en,
            "type": item.kind,
            "blurhash": item.blurhash,
            "release_date": release_date,
            "access": item.access,
            "movie_access": item.access,
            "imdb_rating": item.imdb_rating,
            "is_restricted": item.is_restricted,
            "is_device_supported": item.is_device_supported,
            "has_content_access": i32::from(item.purchased),
            "required_plan_level": 0
        },
        "trailer_data": { "trailer_url_type": item.trailer_type, "trailer_url": trailer }
    })
}

async fn enabled_modules() -> laravel::Result<HashSet<String>> {
    let settings: Vec<CatalogSetting> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(vec!["movie", "tvshow", "video"]))
        .get()
        .await?;
    Ok(settings
        .into_iter()
        .filter(|setting| setting.val.as_deref() == Some("1"))
        .map(|setting| setting.name)
        .collect())
}

fn positive_integer(value: Option<&str>, default: u64) -> Result<u64, ()> {
    match value {
        None => Ok(default),
        Some(value) => value.parse::<u64>().ok().filter(|value| *value > 0).ok_or(()),
    }
}

fn ppv_date_format<'a>(configured: &'a str, user_agent: &str) -> &'a str {
    let normalized = user_agent.to_ascii_lowercase();
    if [
        "android",
        "iphone",
        "ipad",
        "androidtv",
        "smarttv",
        "firetv",
        "tizen",
        "apple tv",
        "roku",
        "tv",
    ]
    .iter()
    .any(|needle| normalized.contains(needle))
    {
        "Y-m-d"
    } else {
        configured
    }
}

fn format_release_date(value: Option<&str>, format: &str) -> Option<String> {
    value
        .filter(|value| !value.is_empty())
        .map(|value| crate::modules::commerce::handlers::customer_subscription::format_date(value, format))
}

fn validation_error(message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{PpvItem, content_item, format_release_date, positive_integer, ppv_date_format};
    use serde_json::json;

    #[test]
    fn pagination_requires_positive_integral_pages() {
        assert_eq!(positive_integer(None, 1), Ok(1));
        assert_eq!(positive_integer(Some("3"), 1), Ok(3));
        assert_eq!(positive_integer(Some("0"), 1), Err(()));
        assert_eq!(positive_integer(Some("1.5"), 1), Err(()));
        assert_eq!(positive_integer(Some("invalid"), 1), Err(()));
    }

    #[test]
    fn ppv_items_keep_the_flutter_poster_response_shape() {
        let item = content_item(PpvItem {
            id: "movie-42",
            name: Some("A Seerah Story".into()),
            name_bn: Some("সীরাহ".into()),
            kind: "movie",
            release_date: Some("2026-12-01".into()),
            access: "pay-per-view",
            is_restricted: 0,
            imdb_rating: Some("8.2".into()),
            poster: Some("https://cdn.example/poster.jpg".into()),
            poster_tv: None,
            trailer: Some("https://cdn.example/trailer.m3u8".into()),
            trailer_type: Some("HLS".into()),
            blurhash: None,
            purchased: true,
            asset_kind: "movie",
            is_device_supported: 1,
        });

        assert_eq!(item["id"], "movie-42");
        assert_eq!(item["poster_image"], "https://cdn.example/poster.jpg");
        assert_eq!(item["details"]["name_bn"], "সীরাহ");
        assert_eq!(item["details"]["access"], "pay-per-view");
        assert_eq!(item["details"]["has_content_access"], 1);
        assert_eq!(item["trailer_data"]["trailer_url_type"], json!("HLS"));
    }

    #[test]
    fn release_date_format_follows_php_app_and_web_rules() {
        assert_eq!(ppv_date_format("d/m/Y", "Dart/3.10"), "d/m/Y");
        assert_eq!(ppv_date_format("d/m/Y", "Android mobile"), "Y-m-d");
        assert_eq!(
            format_release_date(Some("2026-12-03"), "d/m/Y"),
            Some("03/12/2026".into())
        );
    }
}
