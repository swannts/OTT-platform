use std::collections::HashSet;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::{CustomerViewer, resolve_customer_viewer};

#[laravel::input]
#[derive(Default)]
struct SaveWatchlistInput {
    entertainment_id: Option<Value>,
    #[serde(rename = "type")]
    item_type: Option<String>,
    entertainment_type: Option<String>,
    profile_id: Option<i64>,
}

#[laravel::input]
#[derive(Default)]
struct DeleteWatchlistInput {
    id: Option<Value>,
    entertainment_id: Option<Value>,
    #[serde(rename = "type")]
    item_type: Option<String>,
    is_ajax: Option<Value>,
    profile_id: Option<i64>,
}

#[derive(db::FromRow)]
struct OwnedProfile {
    id: i64,
}

#[derive(db::FromRow)]
struct EntertainmentRecord {
    _id: String,
    content_type: Option<String>,
}

#[derive(db::FromRow)]
struct VideoRecord {
    _id: i64,
}

#[derive(db::FromRow)]
struct WatchlistRecord {
    id: i64,
}

/// Add a catalog item to the authenticated device's active profile watchlist.
pub async fn save(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: SaveWatchlistInput = input_body(&request)?;
    let Some(profile_id) = owned_active_profile(&viewer, input.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let Some(entertainment_id) = input
        .entertainment_id
        .as_ref()
        .and_then(identifier_as_string)
        .map(|id| id.trim().to_owned())
        .filter(|id| !id.is_empty() && id.len() <= 36)
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "An entertainment_id is required.",
        ));
    };

    let item_type = if input.item_type.as_deref() == Some("video") {
        let Some(video_id) = entertainment_id.parse::<i64>().ok().filter(|id| *id > 0) else {
            return Ok(error_response(StatusCode::NOT_FOUND, "Entertainment not found."));
        };
        let video: Option<VideoRecord> = db::table("videos")
            .select(["id as _id"])
            .filter(col("id").eq(video_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        if video.is_none() {
            return Ok(error_response(StatusCode::NOT_FOUND, "Entertainment not found."));
        }
        "video".to_owned()
    } else {
        let entertainment: Option<EntertainmentRecord> = db::table("entertainments")
            .select(["id as _id", "type as content_type"])
            .filter(col("id").eq(entertainment_id.as_str()))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        let Some(entertainment) = entertainment else {
            return Ok(error_response(StatusCode::NOT_FOUND, "Entertainment not found."));
        };
        input
            .entertainment_type
            .filter(|value| !value.trim().is_empty())
            .or(entertainment.content_type)
            .unwrap_or_else(|| "movie".to_owned())
    };

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("watchlists")
        .update_or_insert(
            db::values! {
                entertainment_id: entertainment_id.as_str(),
                user_id: viewer.user_id,
                profile_id: profile_id,
                "type": item_type,
            },
            db::values! { created_at: now.clone(), updated_at: now },
        )
        .await?;

    Ok(Json(json!({ "status": true, "message": "Added to watchlist." })).into_response())
}

/// Remove watchlist records by their row ID or, for legacy AJAX requests, by content ID.
pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: DeleteWatchlistInput = input_body(&request)?;
    let requested_profile_id = input
        .profile_id
        .or_else(|| query_param(&request, "profile_id").and_then(|value| value.parse().ok()));
    let Some(profile_id) = owned_active_profile(&viewer, requested_profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let raw_ids = input
        .id
        .as_ref()
        .cloned()
        .or_else(|| input.entertainment_id.as_ref().cloned())
        .or_else(|| query_param(&request, "id").map(Value::String));
    let Some(ids) = raw_ids.as_ref().and_then(parse_ids) else {
        return Ok(error_response(StatusCode::BAD_REQUEST, "A watchlist id is required."));
    };

    let records: Vec<WatchlistRecord> = db::table("watchlists")
        .select(["id"])
        .filter(col("id").is_in(&ids))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    let mut record_ids: HashSet<i64> = records.into_iter().map(|record| record.id).collect();

    let is_ajax = input.is_ajax.as_ref().is_some_and(value_is_one) || {
        query_param(&request, "is_ajax").is_some_and(|value| value == "1" || value.eq_ignore_ascii_case("true"))
    };
    if record_ids.is_empty() || is_ajax {
        let mut query = db::table("watchlists")
            .select(["id"])
            .filter(col("entertainment_id").is_in(&ids))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("profile_id").eq(profile_id))
            .filter(col("deleted_at").is_null());
        let query_type = query_param(&request, "type");
        let item_type = input
            .item_type
            .as_deref()
            .filter(|value| !value.is_empty())
            .or_else(|| query_type.as_deref().filter(|value| !value.is_empty()));
        if let Some(item_type) = item_type {
            query = query.filter(col("type").eq(item_type));
        }
        let matching: Vec<WatchlistRecord> = query.get().await?;
        record_ids.extend(matching.into_iter().map(|record| record.id));
    }

    if record_ids.is_empty() {
        return Ok(error_response(StatusCode::NOT_FOUND, "Watchlist item not found."));
    }
    let record_ids: Vec<i64> = record_ids.into_iter().collect();
    db::table("watchlists")
        .filter(col("id").is_in(&record_ids))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id))
        .delete()
        .await?;

    Ok(Json(json!({ "status": true, "message": "Removed from watchlist." })).into_response())
}

async fn owned_active_profile(viewer: &CustomerViewer, requested: Option<i64>) -> laravel::Result<Option<i64>> {
    let Some(active_profile_id) = viewer.active_profile_id else {
        return Ok(None);
    };
    if requested.is_some_and(|profile_id| profile_id != active_profile_id) {
        return Ok(None);
    }
    let profile: Option<OwnedProfile> = db::table("user_multi_profiles")
        .select(["id"])
        .filter(col("id").eq(active_profile_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    Ok(profile.map(|profile| profile.id))
}

fn parse_ids(value: &Value) -> Option<Vec<String>> {
    let mut ids = Vec::new();
    let mut seen = HashSet::new();
    let values: Vec<&Value> = match value {
        Value::Array(values) => values.iter().collect(),
        value => vec![value],
    };
    for value in values {
        let raw = identifier_as_string(value)?;
        for id in raw.split(',').map(str::trim) {
            if id.is_empty() || id.len() > 36 {
                return None;
            }
            if seen.insert(id.to_owned()) {
                ids.push(id.to_owned());
            }
            if ids.len() > 100 {
                return None;
            }
        }
    }
    (!ids.is_empty()).then_some(ids)
}

fn input_body<T: laravel::validation::FromInput + Default>(request: &Request) -> laravel::Result<T> {
    if request.content().is_some_and(|body| !body.is_empty()) {
        request.parse()
    } else {
        Ok(T::default())
    }
}

fn identifier_as_string(value: &Value) -> Option<String> {
    match value {
        Value::String(value) => Some(value.clone()),
        Value::Number(value) => Some(value.to_string()),
        _ => None,
    }
}

fn value_is_one(value: &Value) -> bool {
    match value {
        Value::Bool(value) => *value,
        Value::Number(number) => number.as_i64() == Some(1),
        Value::String(value) => value == "1" || value.eq_ignore_ascii_case("true"),
        _ => false,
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
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{identifier_as_string, parse_ids, value_is_one};
    use serde_json::json;

    #[test]
    fn ids_accept_strings_numbers_and_arrays_with_limits_and_deduplication() {
        assert_eq!(parse_ids(&json!("a,b,a")), Some(vec!["a".into(), "b".into()]));
        assert_eq!(parse_ids(&json!([17, "uuid"])), Some(vec!["17".into(), "uuid".into()]));
        assert_eq!(parse_ids(&json!("")), None);
        assert_eq!(parse_ids(&json!(["ok", null])), None);
    }

    #[test]
    fn request_flags_match_laravel_boolean_values() {
        assert!(value_is_one(&json!(true)));
        assert!(value_is_one(&json!(1)));
        assert!(value_is_one(&json!("true")));
        assert!(!value_is_one(&json!(0)));
        assert_eq!(
            identifier_as_string(&json!("0194a91b-2fe4-7d1c-a152-1ed811872153")),
            Some("0194a91b-2fe4-7d1c-a152-1ed811872153".into())
        );
    }
}
