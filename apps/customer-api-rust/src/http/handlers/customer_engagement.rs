use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::{CustomerViewer, resolve_customer_viewer};

#[laravel::input]
#[derive(Default)]
struct LikeInput {
    entertainment_id: Option<Value>,
    profile_id: Option<i64>,
    is_like: Option<Value>,
    r#type: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct ViewInput {
    entertainment_id: Option<Value>,
    entertainment_type: Option<String>,
    profile_id: Option<i64>,
}

#[laravel::input]
#[derive(Default)]
struct SaveDownloadInput {
    entertainment_id: Option<Value>,
    entertainment_type: Option<String>,
    is_download: Option<Value>,
    r#type: Option<String>,
    quality: Option<String>,
    url: Option<String>,
    device_id: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct DeleteDownloadInput {
    id: Option<Value>,
}

#[derive(db::FromRow)]
struct ProfileId {
    id: i64,
}

/// Set the authenticated customer's like state for a catalog item.
pub async fn save_like(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: LikeInput = request.parse()?;
    let Some(entertainment_id) = input.entertainment_id.as_ref().and_then(parse_id) else {
        return Ok(validation_error(
            "entertainment_id",
            "A valid entertainment_id is required.",
        ));
    };
    let Some(is_like) = input.is_like.as_ref().and_then(parse_flag) else {
        return Ok(validation_error("is_like", "is_like must be 0 or 1."));
    };
    let Some(kind) = input
        .r#type
        .as_deref()
        .filter(|kind| matches!(*kind, "movie" | "tvshow" | "episode" | "video"))
    else {
        return Ok(validation_error("type", "A supported content type is required."));
    };
    let Some(profile_id) = active_profile(&viewer, input.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let target_table = if kind == "video" { "videos" } else { "entertainments" };
    let content_exists = db::table(target_table)
        .filter(col("id").eq(entertainment_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if content_exists == 0 {
        return Ok(error_response(StatusCode::NOT_FOUND, "Content not found."));
    }

    let existing = db::table("likes")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("entertainment_id").eq(entertainment_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    if existing > 0 {
        db::table("likes")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("entertainment_id").eq(entertainment_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! {
                profile_id: profile_id,
                is_like: is_like,
                r#type: kind,
                updated_at: now,
            })
            .await?;
    } else {
        db::table("likes")
            .insert(db::values! {
                entertainment_id: entertainment_id,
                user_id: viewer.user_id,
                profile_id: profile_id,
                is_like: is_like,
                r#type: kind,
                created_at: now.clone(),
                updated_at: now,
            })
            .await?;
    }
    let message = if is_like == 1 {
        "Content liked."
    } else {
        "Content unliked."
    };
    Ok(Json(json!({ "status": true, "data": null, "message": message })).into_response())
}

/// Record a first view for the authenticated customer and active profile.
pub async fn save_view(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: ViewInput = request.parse()?;
    let Some(entertainment_id) = input.entertainment_id.as_ref().and_then(parse_id) else {
        return Ok(validation_error(
            "entertainment_id",
            "A valid entertainment_id is required.",
        ));
    };
    if input
        .entertainment_type
        .as_deref()
        .is_some_and(|kind| !matches!(kind, "movie" | "tvshow" | "episode" | "video"))
    {
        return Ok(validation_error(
            "entertainment_type",
            "A supported entertainment_type is required.",
        ));
    }
    let Some(profile_id) = active_profile(&viewer, input.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let existing = db::table("entertainment_views")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("entertainment_id").eq(entertainment_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if existing > 0 {
        return Ok(Json(json!({ "status": true, "data": null, "message": "View already recorded." })).into_response());
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("entertainment_views")
        .insert(db::values! {
            entertainment_id: entertainment_id,
            user_id: viewer.user_id,
            profile_id: profile_id,
            created_at: now.clone(),
            updated_at: now,
        })
        .await?;
    Ok(Json(json!({ "status": true, "data": null, "message": "View recorded." })).into_response())
}

/// Store client-side download metadata, never a playback grant.
pub async fn save_download(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: SaveDownloadInput = request.parse()?;
    let Some(entertainment_id) = input.entertainment_id.as_ref().and_then(parse_id) else {
        return Ok(validation_error(
            "entertainment_id",
            "A valid entertainment_id is required.",
        ));
    };
    let Some(entertainment_type) = input
        .entertainment_type
        .as_deref()
        .filter(|kind| matches!(*kind, "movie" | "episode" | "video"))
    else {
        return Ok(validation_error(
            "entertainment_type",
            "A supported entertainment_type is required.",
        ));
    };
    if input.quality.as_deref().is_some_and(|value| value.len() > 100)
        || input.r#type.as_deref().is_some_and(|value| value.len() > 50)
        || input.device_id.as_deref().is_some_and(|value| value.len() > 191)
        || input.url.as_deref().is_some_and(|value| value.len() > 4096)
    {
        return Ok(validation_error(
            "download",
            "Download metadata exceeds the allowed length.",
        ));
    }
    let is_download = match input.is_download.as_ref() {
        Some(value) => match parse_flag(value) {
            Some(value) => value,
            None => return Ok(validation_error("is_download", "is_download must be 0 or 1.")),
        },
        None => 1,
    };
    let existing = db::table("entertainment_downloads")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("entertainment_id").eq(entertainment_id))
        .filter(col("entertainment_type").eq(entertainment_type))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if existing > 0 {
        return Ok(
            Json(json!({ "status": true, "data": null, "message": "Download is already registered." })).into_response(),
        );
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("entertainment_downloads")
        .insert(db::values! {
            entertainment_id: entertainment_id,
            user_id: viewer.user_id,
            entertainment_type: entertainment_type,
            is_download: is_download,
            r#type: input.r#type.as_deref(),
            quality: input.quality.as_deref(),
            url: input.url.as_deref(),
            device_id: input.device_id.as_deref(),
            created_at: now.clone(),
            updated_at: now,
        })
        .await?;
    Ok(Json(json!({ "status": true, "data": null, "message": "Download registered." })).into_response())
}

/// Remove download metadata owned by the authenticated customer.
pub async fn delete_download(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: DeleteDownloadInput = if request.content().is_some_and(|body| !body.is_empty()) {
        request.parse()?
    } else {
        DeleteDownloadInput::default()
    };
    let ids = input
        .id
        .as_ref()
        .map(parse_id_list)
        .or_else(|| query_param(&request, "id").map(|value| parse_id_list(&Value::String(value))))
        .unwrap_or_default();
    if ids.is_empty() {
        return Ok(validation_error("id", "At least one download ID is required."));
    }
    let found = db::table("entertainment_downloads")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("id").is_in(&ids))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if found == 0 {
        return Ok(error_response(StatusCode::NOT_FOUND, "No matching download was found."));
    }
    db::table("entertainment_downloads")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("id").is_in(&ids))
        .filter(col("deleted_at").is_null())
        .delete()
        .await?;
    Ok(Json(json!({ "status": true, "data": null, "message": "Download metadata deleted." })).into_response())
}

async fn active_profile(viewer: &CustomerViewer, requested: Option<i64>) -> laravel::Result<Option<i64>> {
    let Some(active_id) = viewer.active_profile_id else {
        return Ok(None);
    };
    if requested.is_some_and(|id| id != active_id) {
        return Ok(None);
    }
    let profile: Option<ProfileId> = db::table("user_multi_profiles")
        .select(["id"])
        .filter(col("id").eq(active_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    Ok(profile.map(|profile| profile.id))
}

fn parse_id(value: &Value) -> Option<i64> {
    let id = match value {
        Value::Number(value) => value.as_i64()?,
        Value::String(value) => value.trim().parse::<i64>().ok()?,
        _ => return None,
    };
    (id > 0).then_some(id)
}

fn parse_id_list(value: &Value) -> Vec<i64> {
    let values: Vec<String> = match value {
        Value::Array(values) => values
            .iter()
            .filter_map(|value| match value {
                Value::String(value) => Some(value.clone()),
                Value::Number(value) => Some(value.to_string()),
                _ => None,
            })
            .collect(),
        Value::String(value) => value.split(',').map(str::to_owned).collect(),
        Value::Number(value) => vec![value.to_string()],
        _ => Vec::new(),
    };
    let mut ids = values
        .iter()
        .filter_map(|value| parse_id(&Value::String(value.clone())))
        .collect::<Vec<_>>();
    ids.sort_unstable();
    ids.dedup();
    ids.truncate(100);
    ids
}

fn parse_flag(value: &Value) -> Option<i64> {
    match value {
        Value::Bool(false) => Some(0),
        Value::Bool(true) => Some(1),
        Value::Number(value) => match value.as_i64() {
            Some(0) => Some(0),
            Some(1) => Some(1),
            _ => None,
        },
        Value::String(value) => match value.trim() {
            "0" | "false" => Some(0),
            "1" | "true" => Some(1),
            _ => None,
        },
        _ => None,
    }
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

fn query_param(request: &Request, name: &str) -> Option<String> {
    request.uri().query()?.split('&').rev().find_map(|pair| {
        let (key, value) = pair.split_once('=')?;
        (key == name).then(|| value.replace('+', " "))
    })
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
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
    use super::{parse_flag, parse_id_list};
    use serde_json::json;

    #[test]
    fn download_ids_are_positive_bounded_and_deduplicated() {
        assert_eq!(parse_id_list(&json!("3,2,3,-1,nope")), vec![2, 3]);
        assert_eq!(parse_id_list(&json!([1, "2", 0])), vec![1, 2]);
    }

    #[test]
    fn like_and_download_flags_accept_boolean_shapes() {
        assert_eq!(parse_flag(&json!(true)), Some(1));
        assert_eq!(parse_flag(&json!("0")), Some(0));
        assert_eq!(parse_flag(&json!(2)), None);
    }
}
