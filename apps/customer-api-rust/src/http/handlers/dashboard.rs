use laravel::db::{self, col};
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::assets::public_asset_url;

use super::homepage::{self, HomepageFilters};

#[derive(db::FromRow)]
struct SettingRow {
    value: Option<String>,
    setting_type: Option<String>,
}

#[derive(db::FromRow)]
struct LanguageRow {
    id: String,
    name: Option<String>,
    language_image: Option<String>,
}

#[derive(db::FromRow)]
struct PersonRow {
    id: String,
    name: Option<String>,
    person_type: Option<String>,
    file_url: Option<String>,
}

#[derive(db::FromRow)]
struct GenreRow {
    id: String,
    name: Option<String>,
    file_url: Option<String>,
}

#[derive(db::FromRow)]
struct MediaRow {
    id: String,
    name: Option<String>,
    slug: Option<String>,
    poster_url: Option<String>,
    thumbnail_url: Option<String>,
    poster_tv_url: Option<String>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    access: Option<String>,
}

#[derive(db::FromRow)]
struct AdRow {
    ad_type: Option<String>,
    media: Option<String>,
    redirect_url: Option<String>,
}

#[laravel::query]
pub struct DashboardFilters {
    pub locale: Option<String>,
    #[default = 1]
    pub page: u32,
    #[default = 20]
    pub per_page: u32,
}

pub async fn detail(Query(filters): Query<DashboardFilters>, request: Request) -> laravel::Result<Json<Value>> {
    let locale = locale(&filters.locale, &request);
    let Json(homepage) = homepage::show(
        Query(HomepageFilters {
            locale: Some(locale.clone()),
        }),
        request,
    )
    .await?;
    let layout = homepage.get("data").unwrap_or(&Value::Null);
    let latest = section(layout, "latest-movies", &locale);
    let top_ten = section(layout, "top-10", &locale);
    let popular_movies = section(layout, "popular-movies", &locale);
    let ppv = section(layout, "pay-per-view", &locale);
    let languages = named_section(
        if locale == "bn" {
            "জনপ্রিয় ভাষা"
        } else {
            "Popular Language"
        },
        load_languages().await?,
    );
    let ads = load_ads().await?;

    Ok(Json(json!({
        "status": true,
        "message": "Dashboard details retrieved successfully",
        "data": {
            "continue_watch": [],
            "top_10": top_ten,
            "latest_movie": latest,
            "popular_language": languages,
            "custom_ads": ads,
            "popular_movie": popular_movies,
            "pay_per_view": ppv["data"].clone(),
        }
    })))
}

pub async fn detail_data(Query(filters): Query<DashboardFilters>, request: Request) -> laravel::Result<Json<Value>> {
    let locale = locale(&filters.locale, &request);
    let Json(homepage) = homepage::show(
        Query(HomepageFilters {
            locale: Some(locale.clone()),
        }),
        request,
    )
    .await?;
    let layout = homepage.get("data").unwrap_or(&Value::Null);
    let ppv = section(layout, "pay-per-view", &locale);
    let ppv_data = paginate(
        ppv["data"].as_array().cloned().unwrap_or_default(),
        filters.page,
        filters.per_page,
    );
    let languages = named_section(
        if locale == "bn" {
            "জনপ্রিয় ভাষা"
        } else {
            "Popular Language"
        },
        load_languages().await?,
    );
    let personality = named_section(
        if locale == "bn" {
            "জনপ্রিয় ব্যক্তিত্ব"
        } else {
            "Popular Personalities"
        },
        load_personality().await?,
    );
    let free_movies = named_section(
        if locale == "bn" {
            "বিনামূল্যের সিনেমা"
        } else {
            "Free Movies"
        },
        load_free_movies().await?,
    );
    let genres = named_section(if locale == "bn" { "ধরন" } else { "Genres" }, load_genres().await?);
    let popular_videos = named_section(
        if locale == "bn" {
            "জনপ্রিয় ভিডিও"
        } else {
            "Popular Videos"
        },
        load_popular_videos().await?,
    );

    Ok(Json(json!({
        "status": true,
        "message": "Dashboard details retrieved successfully",
        "data": {
            "based_on_last_watch": [],
            "based_on_likes": [],
            "based_on_views": [],
            "trending_movies": [],
            "favorite_genres": [],
            "favorite_personality": [],
            "top_channel": section(layout, "live-now", &locale),
            "popular_tvshow": section(layout, "popular-tvshows", &locale),
            "personality": personality,
            "free_movie": free_movies,
            "genres": genres,
            "popular_videos": popular_videos,
            "trending_in_country": [],
            "other_section": [],
            "pay_per_view": ppv_data,
            "popular_language": languages,
        }
    })))
}

async fn setting_ids(slug: &str) -> laravel::Result<Vec<String>> {
    let setting: Option<SettingRow> = db::table("mobile_settings")
        .select(["value", "type as setting_type"])
        .filter(col("slug").eq(slug))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(value) = setting
        .filter(|setting| setting.setting_type.as_deref().unwrap_or_default().is_empty())
        .and_then(|setting| setting.value)
        .and_then(|value| serde_json::from_str::<Value>(&value).ok())
    else {
        return Ok(Vec::new());
    };
    Ok(value
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|value| match value {
            Value::String(value) => Some(value.clone()),
            Value::Number(value) => Some(value.to_string()),
            _ => None,
        })
        .take(100)
        .collect())
}

async fn load_languages() -> laravel::Result<Vec<Value>> {
    let ids = setting_ids("enjoy-in-your-native-tongue").await?;
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let rows: Vec<LanguageRow> = db::table("constants")
        .select(["id", "name", "language_image"])
        .filter(col("id").is_in(&ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    Ok(order_rows(&ids, rows, |row| row.id.clone())
        .into_iter()
        .map(|row| json!({"id": row.id, "name": row.name, "language_image": row.language_image}))
        .collect())
}

async fn load_personality() -> laravel::Result<Vec<Value>> {
    let ids = setting_ids("your-favorite-personality").await?;
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let rows: Vec<PersonRow> = db::table("cast_crew")
        .select(["id", "name", "type as person_type", "file_url"])
        .filter(col("id").is_in(&ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    Ok(order_rows(&ids, rows, |row| row.id.clone())
        .into_iter()
        .map(|row| json!({"id": row.id, "name": row.name, "type": row.person_type, "profile_image": public_asset_url(row.file_url, "castcrew", "image")}))
        .collect())
}

async fn load_free_movies() -> laravel::Result<Vec<Value>> {
    let ids = setting_ids("500-free-movies").await?;
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let rows: Vec<MediaRow> = db::table("entertainments")
        .select([
            "id",
            "name",
            "slug",
            "poster_url",
            "thumbnail_url",
            "poster_tv_url",
            "duration",
            "release_date",
            "movie_access as access",
        ])
        .filter(col("id").is_in(&ids))
        .filter(col("type").eq("movie"))
        .filter(col("movie_access").eq("free"))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("release_date").le(laravel::now()))
        .get()
        .await?;
    Ok(order_rows(&ids, rows, |row| row.id.clone())
        .into_iter()
        .map(|row| media_item(row, "movie"))
        .collect())
}

async fn load_genres() -> laravel::Result<Vec<Value>> {
    let ids = setting_ids("genre").await?;
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let rows: Vec<GenreRow> = db::table("genres")
        .select(["id", "name", "file_url"])
        .filter(col("id").is_in(&ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    Ok(order_rows(&ids, rows, |row| row.id.clone())
        .into_iter()
        .map(|row| json!({"id": row.id, "name": row.name, "poster_image": public_asset_url(row.file_url, "genre", "image")}))
        .collect())
}

async fn load_popular_videos() -> laravel::Result<Vec<Value>> {
    let ids = setting_ids("popular-videos").await?;
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let rows: Vec<MediaRow> = db::table("videos")
        .select([
            "id",
            "name",
            "slug",
            "poster_url",
            "thumbnail_url",
            "poster_tv_url",
            "duration",
            "release_date",
            "access",
        ])
        .filter(col("id").is_in(&ids))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("release_date").le(laravel::now()) | col("release_date").is_null())
        .get()
        .await?;
    Ok(order_rows(&ids, rows, |row| row.id.clone())
        .into_iter()
        .map(|row| media_item(row, "video"))
        .collect())
}

async fn load_ads() -> laravel::Result<Vec<Value>> {
    let today = laravel::now().format("%Y-%m-%d").to_string();
    let rows: Vec<AdRow> = db::table("custom_ads_setting")
        .select(["type as ad_type", "media", "redirect_url"])
        .filter(col("status").eq(1))
        .filter(col("placement").eq("home_page"))
        .filter(col("start_date").le(&today))
        .filter(col("end_date").ge(&today))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    Ok(rows
        .into_iter()
        .map(|row| json!({"type": row.ad_type, "url": row.media, "redirect_url": row.redirect_url}))
        .collect())
}

fn media_item(row: MediaRow, kind: &str) -> Value {
    let poster_image = row
        .poster_url
        .clone()
        .or(row.thumbnail_url.clone())
        .or(row.poster_tv_url.clone());
    json!({
        "id": row.id, "name": row.name, "title": row.name, "slug": row.slug, "type": kind,
        "poster_image": public_asset_url(poster_image, kind, "image"),
        "poster_url": public_asset_url(row.poster_url, kind, "image"),
        "thumbnail_url": public_asset_url(row.thumbnail_url, kind, "image"),
        "poster_tv_url": public_asset_url(row.poster_tv_url, kind, "image"),
        "duration": row.duration, "release_date": row.release_date.map(|date| date.to_string()), "access": row.access,
        "is_watch_list": false, "is_purchased": false,
    })
}

fn named_section(name: &str, data: Vec<Value>) -> Value {
    json!({"name": name, "data": data})
}

fn order_rows<T>(ids: &[String], rows: Vec<T>, id: impl Fn(&T) -> String) -> Vec<T> {
    let mut indexed: std::collections::HashMap<String, T> = rows.into_iter().map(|row| (id(&row), row)).collect();
    ids.iter().filter_map(|id| indexed.remove(id)).collect()
}

fn locale(query_locale: &Option<String>, request: &Request) -> String {
    let header_locale = request
        .header("app-locale")
        .or_else(|| request.header("accept-language"))
        .and_then(|value| value.split(',').next())
        .map(str::trim)
        .and_then(|value| value.split(['-', '_']).next())
        .filter(|value| matches!(*value, "en" | "bn"))
        .map(str::to_owned);
    header_locale.unwrap_or_else(|| {
        query_locale
            .as_deref()
            .filter(|value| matches!(*value, "en" | "bn"))
            .unwrap_or("en")
            .to_owned()
    })
}

fn section(layout: &Value, key: &str, locale: &str) -> Value {
    let configured = layout["sections"]
        .as_array()
        .and_then(|sections| sections.iter().find(|section| section["key"] == key));
    let title = configured
        .and_then(|section| {
            let field = if locale == "bn" { "title_bn" } else { "title" };
            section[field].as_str().filter(|value| !value.is_empty())
        })
        .unwrap_or("");
    let items = configured
        .and_then(|section| section["items"].as_array())
        .cloned()
        .unwrap_or_default();
    json!({"name": title, "data": items})
}

fn paginate(items: Vec<Value>, page: u32, per_page: u32) -> Vec<Value> {
    let per_page = per_page.clamp(1, 100) as usize;
    let start = (page.saturating_sub(1) as usize).saturating_mul(per_page);
    items.into_iter().skip(start).take(per_page).collect()
}

#[cfg(test)]
mod tests {
    use super::{paginate, section};
    use serde_json::json;

    #[test]
    fn section_uses_requested_localized_title_and_items() {
        let layout =
            json!({"sections": [{"key": "top-10", "title": "Top Ten", "title_bn": "শীর্ষ দশ", "items": [{"id": "1"}]}]});
        assert_eq!(
            section(&layout, "top-10", "bn"),
            json!({"name":"শীর্ষ দশ", "data":[{"id":"1"}]})
        );
    }

    #[test]
    fn pagination_is_bounded_and_handles_pages_past_the_end() {
        let items = vec![json!(1), json!(2), json!(3)];
        assert_eq!(paginate(items.clone(), 2, 1), vec![json!(2)]);
        assert!(paginate(items, 9, 1).is_empty());
    }
}
