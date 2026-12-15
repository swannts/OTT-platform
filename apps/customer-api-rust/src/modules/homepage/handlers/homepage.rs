use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::assets::public_asset_url;

const SECTION_KEYS: [&str; 6] = [
    "latest-movies",
    "live-now",
    "top-10",
    "popular-tvshows",
    "popular-movies",
    "pay-per-view",
];

const SECTION_TITLES: [(&str, &str); 6] = [
    ("Trending Now", "এখন ট্রেন্ডিং"),
    ("Live Now", "সরাসরি সম্প্রচার"),
    ("Top 10 Today", "আজকের শীর্ষ ১০"),
    ("Popular TV Shows & Series", "জনপ্রিয় টিভি শো ও সিরিজ"),
    ("Popular Movies", "জনপ্রিয় সিনেমা"),
    ("Pay-Per-View Exclusives", "পে-পার-ভিউ এক্সক্লুসিভ"),
];

#[derive(db::FromRow)]
struct HomepageConfigRow {
    config: Option<String>,
}

#[derive(db::FromRow)]
struct LegacySettingRow {
    value: Option<String>,
    setting_type: Option<String>,
}

#[derive(db::FromRow)]
struct EntertainmentItemRow {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    poster_url: Option<String>,
    thumbnail_url: Option<String>,
    poster_tv_url: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    imdb_rating: Option<String>,
    access: Option<String>,
}

#[derive(db::FromRow)]
struct ChannelItemRow {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    category_name: Option<String>,
    poster_url: Option<String>,
    thumb_url: Option<String>,
}

#[derive(db::FromRow)]
struct PpvItemRow {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    poster_url: Option<String>,
}

#[laravel::query]
pub struct HomepageFilters {
    pub locale: Option<String>,
}

pub async fn show(Query(filters): Query<HomepageFilters>, request: Request) -> laravel::Result<Json<Value>> {
    let stored: Option<HomepageConfigRow> = db::table("web_homepage_configs")
        .select(["config"])
        .filter(col("id").eq(1))
        .first()
        .await?;
    let config = stored
        .and_then(|row| row.config)
        .and_then(|raw| serde_json::from_str::<Value>(&raw).ok())
        .unwrap_or(Value::Null);
    let mut layout = normalize_config(config);
    let locale_header = request
        .header("app-locale")
        .or_else(|| request.header("accept-language"))
        .and_then(|header| header.split(',').next())
        .map(str::trim)
        .and_then(|header| header.split(['-', '_']).next())
        .filter(|locale| matches!(*locale, "en" | "bn"));
    let locale = locale_header
        .or_else(|| {
            filters
                .locale
                .as_deref()
                .filter(|locale| matches!(*locale, "en" | "bn"))
        })
        .unwrap_or("en");
    let targets = |section: &Value| {
        section["target_languages"]
            .as_array()
            .is_none_or(|values| values.is_empty() || values.iter().any(|value| value == locale))
    };
    let sections = layout["sections"].as_array_mut().expect("normalizer creates sections");
    sections.retain(targets);

    let mut latest_movies = Vec::new();
    for section in sections.iter_mut() {
        let key = section["key"].as_str().unwrap_or_default().to_owned();
        let enabled = section["enabled"].as_bool().unwrap_or(true);
        let items = if !enabled {
            Vec::new()
        } else {
            load_section_items(&key, &section["content_ids"]).await?
        };
        if key == "latest-movies" {
            latest_movies = items.clone();
        }
        section["items"] = json!(items);
        section["more_href"] = json!(match key.as_str() {
            "popular-tvshows" => "/tv-shows",
            "live-now" => "/live-tv",
            _ => "/movies",
        });
        section["ranked"] = json!(key == "top-10");
    }
    layout["latest_movies"] = json!(latest_movies);

    Ok(Json(json!({"data": layout})))
}

fn normalize_config(config: Value) -> Value {
    let defaults = default_config();
    let Some(input_sections) = config.get("sections").and_then(Value::as_array) else {
        return defaults;
    };
    if config.get("premium_card").and_then(Value::as_object).is_none() {
        return defaults;
    }
    let input_by_key: HashMap<&str, &Value> = input_sections
        .iter()
        .filter_map(|section| Some((section.get("key")?.as_str()?, section)))
        .collect();
    let mut ordered: Vec<String> = input_sections
        .iter()
        .filter_map(|section| section.get("key")?.as_str())
        .filter(|key| SECTION_KEYS.contains(key))
        .map(str::to_owned)
        .fold(Vec::new(), |mut keys, key| {
            if !keys.contains(&key) {
                keys.push(key);
            }
            keys
        });
    for key in SECTION_KEYS {
        if !ordered.iter().any(|existing| existing == key) {
            ordered.push(key.to_owned());
        }
    }

    let sections = ordered
        .iter()
        .map(|key| {
            let source = input_by_key.get(key.as_str()).copied().unwrap_or(&Value::Null);
            let default_title = SECTION_KEYS
                .iter()
                .position(|candidate| *candidate == key)
                .map(|index| SECTION_TITLES[index])
                .unwrap_or(("", ""));
            let targets: Vec<&str> = source["target_languages"]
                .as_array()
                .into_iter()
                .flatten()
                .filter_map(Value::as_str)
                .filter(|locale| matches!(*locale, "en" | "bn"))
                .fold(Vec::new(), |mut locales, locale| {
                    if !locales.contains(&locale) {
                        locales.push(locale);
                    }
                    locales
                });
            let content_ids = if source["content_ids"].is_array() {
                source["content_ids"].clone()
            } else {
                Value::Null
            };
            json!({
                "key": key,
                "enabled": source["enabled"].as_bool().unwrap_or(true),
                "title": if source.is_null() { default_title.0 } else { source["title"].as_str().unwrap_or("") },
                "title_bn": if source.is_null() { default_title.1 } else { source["title_bn"].as_str().unwrap_or("") },
                "target_languages": targets,
                "content_ids": content_ids,
            })
        })
        .collect::<Vec<_>>();
    let premium_defaults = defaults["premium_card"].clone();
    let mut premium_card = premium_defaults.clone();
    if let Some(input) = config.get("premium_card").and_then(Value::as_object) {
        for key in ["enabled", "title", "description", "image_url", "cta", "url"] {
            if let Some(value) = input.get(key) {
                premium_card[key] = value.clone();
            }
        }
    }

    json!({ "sections": sections, "premium_card": premium_card })
}

fn default_config() -> Value {
    let sections = SECTION_KEYS
        .iter()
        .zip(SECTION_TITLES)
        .map(|(key, (title, title_bn))| {
            json!({
                "key": key,
                "enabled": true,
                "title": title,
                "title_bn": title_bn,
                "target_languages": [],
                "content_ids": null,
            })
        })
        .collect::<Vec<_>>();
    json!({
        "sections": sections,
        "premium_card": {
            "enabled": true,
            "title": "Go Premium",
            "description": "Unlock exclusive content, ad-free experience and more.",
            "image_url": "",
            "cta": "Upgrade Now",
            "url": "/pricing",
        }
    })
}

async fn load_section_items(key: &str, configured: &Value) -> laravel::Result<Vec<Value>> {
    match key {
        "latest-movies" | "top-10" | "popular-movies" => {
            let ids = section_ids(configured, key).await?;
            let rows = entertainment_by_ids(&ids, "movie", 100).await?;
            Ok(order_entertainment(rows, &ids, "movie"))
        }
        "popular-tvshows" => {
            let ids = section_ids(configured, "popular-tvshows").await?;
            if configured.is_array() || !ids.is_empty() {
                let rows = entertainment_by_ids(&ids, "tvshow", 100).await?;
                Ok(order_entertainment(rows, &ids, "tvshow"))
            } else {
                let rows: Vec<EntertainmentItemRow> = db::table("entertainments")
                    .select([
                        "id",
                        "name",
                        "name_bn",
                        "slug",
                        "poster_url",
                        "thumbnail_url",
                        "poster_tv_url",
                        "release_date",
                        "imdb_rating",
                        "movie_access as access",
                    ])
                    .filter(col("type").eq("tvshow"))
                    .filter(col("status").eq(1))
                    .filter(col("deleted_at").is_null())
                    .order_by(col("release_date").desc())
                    .order_by(col("id").desc())
                    .limit(20)
                    .get()
                    .await?;
                Ok(rows.into_iter().map(|row| entertainment_item(row, "tvshow")).collect())
            }
        }
        "live-now" => {
            let ids = if configured.is_array() {
                value_ids(configured)
            } else {
                Vec::new()
            };
            let mut query = db::table("live_tv_channel as channel")
                .left_join(
                    "live_tv_category as category",
                    col("category.id").eq(col("channel.category_id")),
                )
                .select((
                    db::raw!("CAST(channel.id AS CHAR)").alias("id"),
                    "channel.name",
                    "channel.name_bn",
                    "category.name as category_name",
                    "channel.poster_url",
                    "channel.thumb_url",
                ))
                .filter(col("channel.status").eq(1))
                .filter(col("channel.deleted_at").is_null())
                .order_by(col("channel.updated_at").desc())
                .order_by(col("channel.id").desc());
            if configured.is_array() {
                if ids.is_empty() {
                    return Ok(Vec::new());
                }
                query = query.filter(col("channel.id").is_in(&ids));
            } else {
                query = query.limit(6);
            }
            let rows: Vec<ChannelItemRow> = query.get().await?;
            let items: Vec<Value> = rows
                .into_iter()
                .map(|row| {
                    let image = public_asset_url(row.poster_url.or(row.thumb_url), "livetv", "image");
                    let item = json!({
                        "id": row.id,
                        "name": row.name,
                        "name_en": row.name,
                        "name_bn": row.name_bn,
                        "category": row.category_name,
                        "details": { "name": row.name, "name_en": row.name, "name_bn": row.name_bn, "category": row.category_name },
                        "poster_image": image,
                    });
                    item
                })
                .collect();
            if configured.is_array() {
                let mut by_id: HashMap<String, Value> = items
                    .into_iter()
                    .map(|item| (item["id"].as_str().unwrap_or_default().to_owned(), item))
                    .collect();
                Ok(ids.into_iter().filter_map(|id| by_id.remove(&id)).collect())
            } else {
                Ok(items)
            }
        }
        "pay-per-view" => ppv_items(configured).await,
        _ => Ok(Vec::new()),
    }
}

async fn section_ids(configured: &Value, slug: &str) -> laravel::Result<Vec<String>> {
    if configured.is_array() {
        return Ok(value_ids(configured));
    }
    let setting: Option<LegacySettingRow> = db::table("mobile_settings")
        .select(["value", "type as setting_type"])
        .filter(col("slug").eq(slug))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(setting) = setting.filter(|setting| setting.setting_type.as_deref().unwrap_or("").is_empty()) else {
        return Ok(Vec::new());
    };
    let ids = setting
        .value
        .and_then(|raw| serde_json::from_str::<Value>(&raw).ok())
        .map(|value| value_ids(&value))
        .unwrap_or_default();
    Ok(ids.into_iter().take(100).collect())
}

fn value_ids(value: &Value) -> Vec<String> {
    value
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|value| match value {
            Value::String(value) => Some(value.clone()),
            Value::Number(value) => Some(value.to_string()),
            _ => None,
        })
        .take(100)
        .collect()
}

async fn entertainment_by_ids(ids: &[String], kind: &str, limit: u64) -> laravel::Result<Vec<EntertainmentItemRow>> {
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    db::table("entertainments")
        .select([
            "id",
            "name",
            "name_bn",
            "slug",
            "poster_url",
            "thumbnail_url",
            "poster_tv_url",
            "release_date",
            "imdb_rating",
            "movie_access as access",
        ])
        .filter(col("id").is_in(ids))
        .filter(col("type").eq(kind))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .limit(limit)
        .get()
        .await
}

fn order_entertainment(rows: Vec<EntertainmentItemRow>, ids: &[String], kind: &str) -> Vec<Value> {
    let mut by_id: HashMap<String, EntertainmentItemRow> = rows.into_iter().map(|row| (row.id.clone(), row)).collect();
    ids.iter()
        .filter_map(|id| by_id.remove(id))
        .map(|row| entertainment_item(row, kind))
        .collect()
}

fn entertainment_item(row: EntertainmentItemRow, kind: &str) -> Value {
    let poster_image = row
        .poster_url
        .clone()
        .or(row.thumbnail_url.clone())
        .or(row.poster_tv_url.clone());
    json!({
        "id": row.id,
        "name": row.name,
        "name_en": row.name,
        "title": row.name,
        "name_bn": row.name_bn,
        "type": kind,
        "slug": row.slug,
        "poster_image": public_asset_url(poster_image, kind, "image"),
        "poster_url": public_asset_url(row.poster_url, kind, "image"),
        "thumbnail_url": public_asset_url(row.thumbnail_url, kind, "image"),
        "poster_tv_url": public_asset_url(row.poster_tv_url, kind, "image"),
        "release_date": row.release_date.map(|date| date.to_string()),
        "imdb_rating": row.imdb_rating,
        "access": row.access,
    })
}

async fn ppv_items(configured: &Value) -> laravel::Result<Vec<Value>> {
    let ids = value_ids(configured);
    let sources = [
        ("entertainments", "movie_access", Some("movie"), true),
        ("entertainments", "movie_access", Some("tvshow"), true),
        ("videos", "access", None, true),
        ("seasons", "access", None, false),
        ("episodes", "access", None, false),
    ];
    let mut items = Vec::new();
    for (table, access_column, kind, localized) in sources {
        let query = db::table(table);
        let mut query = if localized {
            query.select((
                db::raw!("CAST(id AS CHAR)").alias("id"),
                "name",
                "name_bn",
                "poster_url",
            ))
        } else {
            query.select((
                db::raw!("CAST(id AS CHAR)").alias("id"),
                "name",
                db::raw!("NULL").alias("name_bn"),
                "poster_url",
            ))
        }
        .filter(col(access_column).eq("pay-per-view"))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
        if let Some(kind) = kind {
            query = query.filter(col("type").eq(kind));
        }
        if configured.is_array() {
            if ids.is_empty() {
                continue;
            }
            query = query.filter(col("id").is_in(&ids));
        } else {
            query = query.order_by(col("name").asc()).limit(8);
        }
        let rows: Vec<PpvItemRow> = query.get().await?;
        let item_kind = kind.unwrap_or(match table {
            "videos" => "video",
            "seasons" => "season",
            _ => "episode",
        });
        items.extend(rows.into_iter().map(|row| {
            json!({
                "id": row.id,
                "name": row.name,
                "title": row.name,
                "name_en": row.name,
                "name_bn": row.name_bn,
                "type": item_kind,
                "poster_image": public_asset_url(row.poster_url, match item_kind { "season" => "tvshow/season", "episode" => "tvshow/episode", other => other }, "image"),
                "access": "pay-per-view",
            })
        }));
    }
    if configured.is_array() {
        let mut by_id: HashMap<String, Value> = items
            .into_iter()
            .map(|item| (item["id"].as_str().unwrap_or_default().to_owned(), item))
            .collect();
        Ok(ids.into_iter().filter_map(|id| by_id.remove(&id)).collect())
    } else {
        Ok(items)
    }
}

#[cfg(test)]
mod tests {
    use super::{default_config, normalize_config, value_ids};
    use serde_json::json;

    #[test]
    fn normalizer_preserves_valid_section_order_and_adds_missing_sections() {
        let config = normalize_config(json!({
            "sections": [
                { "key": "popular-movies", "enabled": false, "title": "Curated", "target_languages": ["bn", "fr"], "content_ids": ["b", "a"] },
                { "key": "unknown", "enabled": true }
            ],
            "premium_card": { "enabled": false, "title": "Upgrade" }
        }));

        assert_eq!(config["sections"][0]["key"], "popular-movies");
        assert_eq!(config["sections"][0]["enabled"], false);
        assert_eq!(config["sections"][0]["target_languages"], json!(["bn"]));
        assert_eq!(config["sections"][1]["key"], "latest-movies");
        assert_eq!(config["premium_card"]["title"], "Upgrade");
        assert_eq!(config["premium_card"]["url"], "/pricing");
    }

    #[test]
    fn empty_or_invalid_config_uses_the_public_default_layout() {
        let layout = normalize_config(json!({"sections": "invalid"}));
        assert_eq!(layout["sections"].as_array().unwrap().len(), 6);
        assert_eq!(layout["premium_card"], default_config()["premium_card"]);
    }

    #[test]
    fn ids_accept_strings_and_numbers_but_ignore_other_values_and_are_bounded() {
        assert_eq!(value_ids(&json!(["uuid", 42, null, {}, true])), vec!["uuid", "42"]);
    }
}
