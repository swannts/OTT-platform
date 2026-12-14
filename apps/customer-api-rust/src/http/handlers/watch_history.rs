use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::{CustomerViewer, resolve_customer_viewer};

#[laravel::input]
#[derive(Default)]
struct SaveWatchHistoryInput {
    entertainment_id: Option<Value>,
    entertainment_type: Option<String>,
    profile_id: Option<i64>,
}

#[derive(db::FromRow)]
struct OwnedProfile {
    id: i64,
}

pub async fn store(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let input: SaveWatchHistoryInput = input_body(&request)?;
    let Some(entertainment_id) = input
        .entertainment_id
        .as_ref()
        .and_then(identifier)
        .filter(|id| !id.trim().is_empty() && id.len() <= 64)
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "An entertainment_id is required.",
        ));
    };
    let Some(entertainment_type) = input
        .entertainment_type
        .as_deref()
        .filter(|kind| matches!(*kind, "movie" | "tvshow" | "episode" | "video"))
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A supported entertainment_type is required.",
        ));
    };
    let Some(profile_id) = owned_active_profile(&viewer, input.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        db::table("user_watch_histories")
            .insert(db::values! {
                user_id: viewer.user_id,
                profile_id: profile_id,
                entertainment_id: entertainment_id.as_str(),
                entertainment_type: entertainment_type,
                created_at: now.clone(),
                updated_at: now.clone(),
            })
            .await?;

        db::table("continue_watch")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("profile_id").eq(profile_id))
            .filter(col("entertainment_id").eq(entertainment_id.as_str()))
            .filter(col("entertainment_type").eq(entertainment_type))
            .delete()
            .await?;
        Ok(())
    })
    .await?;

    Ok(Json(json!({ "status": true, "data": null, "message": "Watch history saved." })).into_response())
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

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn input_body<T: laravel::validation::FromInput + Default>(request: &Request) -> laravel::Result<T> {
    if request.content().is_some_and(|body| !body.is_empty()) {
        request.parse()
    } else {
        Ok(T::default())
    }
}

fn identifier(value: &Value) -> Option<String> {
    match value {
        Value::String(value) => Some(value.clone()),
        Value::Number(value) => Some(value.to_string()),
        _ => None,
    }
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}
