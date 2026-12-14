use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json};
use std::collections::HashMap;

use crate::http::assets::public_asset_url;
use crate::http::handlers::customer_auth::{CustomerViewer, resolve_customer_viewer};

#[laravel::input]
#[derive(Default)]
struct SaveSearchInput {
    search_query: Option<String>,
    search_id: Option<Value>,
    #[serde(rename = "type")]
    item_type: Option<String>,
    profile_id: Option<i64>,
}

#[derive(db::FromRow)]
struct OwnedProfile {
    id: i64,
}

#[derive(db::FromRow)]
struct SearchHistoryRecord {
    id: i64,
}

#[derive(db::FromRow)]
struct SearchHistoryRow {
    id: i64,
    user_id: i64,
    profile_id: i64,
    search_query: Option<String>,
    search_id: Option<String>,
    item_type: Option<String>,
}

#[derive(db::FromRow)]
struct PopularSearchRow {
    search_id: String,
    item_type: String,
    search_query: Option<String>,
}

#[derive(db::FromRow)]
struct PopularSearchContent {
    name: Option<String>,
}

#[derive(db::FromRow)]
struct ProfileRestriction {
    is_child_profile: bool,
}

#[derive(db::FromRow)]
struct SearchArtworkRow {
    id: String,
    poster_url: Option<String>,
}

#[derive(db::FromRow)]
struct SearchPersonRow {
    id: String,
    file_url: Option<String>,
}

#[derive(Serialize)]
struct SearchHistoryItem {
    id: i64,
    user_id: i64,
    profile_id: i64,
    search_query: Option<String>,
    #[serde(rename = "type")]
    item_type: Option<String>,
    search_id: Option<String>,
    file_url: Option<String>,
}

#[laravel::query]
pub struct SearchHistoryFilters {
    pub search: Option<String>,
    pub profile_id: Option<i64>,
    #[default = 10]
    pub per_page: u32,
    #[default = 1]
    pub page: u32,
}

pub async fn index(Query(filters): Query<SearchHistoryFilters>, request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let Some(profile_id) = owned_active_profile(&viewer, filters.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let per_page = u64::from(filters.per_page.clamp(1, 50));
    let page = u64::from(filters.page.max(1));
    let mut history_query = db::table("user_search_histories")
        .select([
            "id",
            "user_id",
            "profile_id",
            "search_query",
            "search_id",
            "type as item_type",
        ])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id));
    if let Some(search) = filters
        .search
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
    {
        let pattern = format!("%{search}%");
        history_query = history_query.filter(col("search_query").like(pattern));
    }
    let rows: Vec<SearchHistoryRow> = history_query
        .order_by(col("id").desc())
        .paginate::<SearchHistoryRow>(per_page)
        .page(page)
        .await?
        .into_items();

    let movie_ids = history_ids(&rows, "movie");
    let show_ids = history_ids(&rows, "tvshow");
    let episode_ids = history_ids(&rows, "episode");
    let video_ids = history_ids(&rows, "video");
    let person_ids = history_ids(&rows, "castcrew");
    let mut artwork = HashMap::new();
    for (table, ids, asset_type) in [
        ("entertainments", movie_ids, "movie"),
        ("entertainments", show_ids, "tvshow"),
        ("episodes", episode_ids, "episode"),
        ("videos", video_ids, "video"),
    ] {
        if ids.is_empty() {
            continue;
        }
        let media: Vec<SearchArtworkRow> = db::table(table)
            .select(["id", "poster_url"])
            .filter(col("id").is_in(&ids))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        for item in media {
            artwork.insert((asset_type, item.id), item.poster_url);
        }
    }
    if !person_ids.is_empty() {
        let people: Vec<SearchPersonRow> = db::table("cast_crew")
            .select(["id", "file_url"])
            .filter(col("id").is_in(&person_ids))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        for person in people {
            artwork.insert(("castcrew", person.id), person.file_url);
        }
    }
    let data = rows
        .into_iter()
        .map(|row| {
            let file_url = row.search_id.as_ref().and_then(|id| {
                row.item_type.as_deref().and_then(|kind| {
                    artwork
                        .get(&(kind, id.clone()))
                        .cloned()
                        .flatten()
                        .and_then(|path| public_asset_url(Some(path), kind, "image"))
                })
            });
            SearchHistoryItem {
                id: row.id,
                user_id: row.user_id,
                profile_id: row.profile_id,
                search_query: row.search_query,
                item_type: row.item_type,
                search_id: row.search_id,
                file_url,
            }
        })
        .collect::<Vec<_>>();
    Ok(Json(json!({ "status": true, "message": "Search history loaded", "data": data })).into_response())
}

pub async fn popular(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let requested_profile = query_param(&request, "profile_id").and_then(|value| value.parse().ok());
    let Some(profile_id) = owned_active_profile(&viewer, requested_profile).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let profile: Option<ProfileRestriction> = db::table("user_multi_profiles")
        .select(["is_child_profile"])
        .filter(col("id").eq(profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let is_child = profile.is_some_and(|row| row.is_child_profile);
    let per_page = query_param(&request, "per_page")
        .and_then(|value| value.parse::<u32>().ok())
        .unwrap_or(5)
        .clamp(1, 50);

    let popular: Vec<PopularSearchRow> = db::table("user_search_histories")
        .select((
            "search_id",
            "type as item_type",
            col("search_query").max().alias("search_query"),
            col("id").count().alias("total"),
        ))
        .filter(col("search_id").is_not_null())
        .group_by(["search_id", "type"])
        .order_by(col("total").desc())
        .limit(u64::from(per_page))
        .get()
        .await?;

    let mut items = Vec::new();
    for entry in popular {
        let table = match entry.item_type.as_str() {
            "movie" | "tvshow" => "entertainments",
            "episode" => "episodes",
            "video" => "videos",
            _ => continue,
        };
        let mut content_query = db::table(table)
            .select(["name"])
            .filter(col("id").eq(entry.search_id.as_str()))
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null());
        if is_child {
            content_query = content_query.filter(col("is_restricted").eq(0));
        }
        let content: Option<PopularSearchContent> = content_query.first().await?;
        let Some(content) = content else {
            continue;
        };
        if entry.item_type != "episode" && content.name.as_deref().is_none_or(str::is_empty) {
            continue;
        }
        let search_query = entry
            .search_query
            .filter(|query| !query.is_empty())
            .or(content.name)
            .unwrap_or_default();
        // PHP's endpoint casts the legacy search ID to an integer.
        let search_id = entry.search_id.parse::<i64>().unwrap_or(0);
        items.push(json!({
            "search_id": search_id,
            "type": entry.item_type,
            "search_query": search_query,
        }));
    }
    Ok(Json(json!({ "status": true, "message": "Search history loaded", "data": items })).into_response())
}

fn history_ids(rows: &[SearchHistoryRow], wanted_type: &str) -> Vec<String> {
    rows.iter()
        .filter(|row| row.item_type.as_deref() == Some(wanted_type))
        .filter_map(|row| row.search_id.clone())
        .collect()
}

pub async fn save(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: SaveSearchInput = request.parse()?;
    let Some(profile_id) = owned_active_profile(&viewer, input.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let Some(search_query) = input
        .search_query
        .map(|query| query.trim().to_owned())
        .filter(|query| !query.is_empty() && query.chars().count() <= 200)
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A search_query of at most 200 characters is required.",
        ));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let existing: Option<SearchHistoryRecord> = db::table("user_search_histories")
        .select(["id"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id))
        .filter(col("search_query").eq(search_query.as_str()))
        .first()
        .await?;
    if existing.as_ref().map(|record| record.id).is_none() {
        let search_id = input.search_id.as_ref().and_then(identifier_as_string);
        let item_type = input
            .item_type
            .as_deref()
            .filter(|value| matches!(*value, "movie" | "tvshow" | "episode" | "video"));
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        db::table("user_search_histories")
            .insert(db::values! {
                user_id: viewer.user_id,
                profile_id: profile_id,
                search_query: search_query,
                search_id: search_id,
                "type": item_type,
                created_at: now.clone(),
                updated_at: now,
            })
            .await?;
    }
    Ok(Json(json!({"status": true, "message": "Search saved."})).into_response())
}

pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let requested_profile_id = query_param(&request, "profile_id").and_then(|value| value.parse().ok());
    let Some(profile_id) = owned_active_profile(&viewer, requested_profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }
    let mut query = db::table("user_search_histories")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id));
    if query_param(&request, "type").as_deref() != Some("clear_all") {
        let Some(id) = query_param(&request, "id")
            .and_then(|value| value.parse::<i64>().ok())
            .filter(|id| *id > 0)
        else {
            return Ok(error_response(
                StatusCode::BAD_REQUEST,
                "A search history id or type=clear_all is required.",
            ));
        };
        let record: Option<SearchHistoryRecord> = db::table("user_search_histories")
            .select(["id"])
            .filter(col("id").eq(id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("profile_id").eq(profile_id))
            .first()
            .await?;
        if record.as_ref().map(|row| row.id).is_none() {
            return Ok(error_response(StatusCode::NOT_FOUND, "Search history item not found."));
        }
        query = query.filter(col("id").eq(id));
    }
    query.delete().await?;
    Ok(Json(json!({"status": true, "message": "Search history deleted."})).into_response())
}

async fn owned_active_profile(viewer: &CustomerViewer, requested: Option<i64>) -> laravel::Result<Option<i64>> {
    let Some(active) = viewer.active_profile_id else {
        return Ok(None);
    };
    if requested.is_some_and(|id| id != active) {
        return Ok(None);
    }
    let profile: Option<OwnedProfile> = db::table("user_multi_profiles")
        .select(["id"])
        .filter(col("id").eq(active))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    Ok(profile.map(|row| row.id))
}

fn identifier_as_string(value: &Value) -> Option<String> {
    match value {
        Value::String(value) => Some(value.clone()),
        Value::Number(value) => Some(value.to_string()),
        _ => None,
    }
}

fn query_param(request: &Request, name: &str) -> Option<String> {
    request.uri().query()?.split('&').rev().find_map(|pair| {
        let (key, value) = pair.split_once('=')?;
        (key == name).then(|| value.replace('+', " "))
    })
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({"status": false, "message": message, "code": status.as_u16()})),
    )
        .into_response()
}

fn writes_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

#[cfg(test)]
mod tests {
    use super::{SearchHistoryItem, identifier_as_string};
    use serde_json::json;

    #[test]
    fn search_identifiers_accept_legacy_numbers_and_uuid_strings() {
        assert_eq!(identifier_as_string(&json!(12)).as_deref(), Some("12"));
        assert_eq!(identifier_as_string(&json!("019abc")).as_deref(), Some("019abc"));
        assert_eq!(identifier_as_string(&json!(null)), None);
    }

    #[test]
    fn legacy_search_history_resource_preserves_flutter_field_names() {
        let value = serde_json::to_value(SearchHistoryItem {
            id: 9,
            user_id: 3,
            profile_id: 4,
            search_query: Some("Seerah".to_owned()),
            item_type: Some("movie".to_owned()),
            search_id: Some("019abc".to_owned()),
            file_url: Some("https://cdn.example/poster.jpg".to_owned()),
        })
        .expect("legacy resource serializes");
        assert_eq!(value["type"], "movie");
        assert_eq!(value["search_id"], "019abc");
        assert_eq!(value["file_url"], "https://cdn.example/poster.jpg");
        assert!(value.get("item_type").is_none());
    }
}
