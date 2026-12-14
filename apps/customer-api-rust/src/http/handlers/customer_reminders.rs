use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::{CustomerViewer, resolve_customer_viewer};

#[laravel::input]
#[derive(Default)]
struct SaveReminderInput {
    entertainment_id: Option<Value>,
    profile_id: Option<i64>,
    is_remind: Option<Value>,
    release_date: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct DeleteReminderInput {
    id: Option<Value>,
}

#[derive(db::FromRow)]
struct ProfileId {
    id: i64,
}

#[derive(db::FromRow)]
struct ReleaseDate {
    release_date: Option<String>,
}

/// Save or update an upcoming-title reminder for the active viewing profile.
pub async fn save(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: SaveReminderInput = request.parse()?;
    let Some(entertainment_id) = input.entertainment_id.as_ref().and_then(parse_id) else {
        return Ok(validation_error(
            "entertainment_id",
            "A valid entertainment_id is required.",
        ));
    };
    let Some(is_remind) = input.is_remind.as_ref().and_then(parse_flag) else {
        return Ok(validation_error("is_remind", "is_remind must be 0 or 1."));
    };
    let Some(profile_id) = active_profile(&viewer, input.profile_id).await? else {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "Select an active viewing profile.",
        ));
    };
    let release_from_content: Option<ReleaseDate> = db::table("entertainments")
        .select(["release_date"])
        .filter(col("id").eq(entertainment_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let release_date = input
        .release_date
        .as_deref()
        .filter(|date| valid_date(date))
        .or_else(|| {
            release_from_content
                .as_ref()
                .and_then(|row| row.release_date.as_deref())
        });
    if input.release_date.as_deref().is_some_and(|date| !valid_date(date)) {
        return Ok(validation_error(
            "release_date",
            "release_date must use YYYY-MM-DD format.",
        ));
    }

    let existing = db::table("user_reminder")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("profile_id").eq(profile_id))
        .filter(col("entertainment_id").eq(entertainment_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    if existing > 0 {
        db::table("user_reminder")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("profile_id").eq(profile_id))
            .filter(col("entertainment_id").eq(entertainment_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! { is_remind: is_remind, release_date: release_date, updated_at: now })
            .await?;
    } else {
        db::table("user_reminder")
            .insert(db::values! {
                entertainment_id: entertainment_id,
                user_id: viewer.user_id,
                profile_id: profile_id,
                release_date: release_date,
                is_remind: is_remind,
                created_at: now.clone(),
                updated_at: now,
            })
            .await?;
    }
    let message = if existing > 0 {
        "Reminder updated."
    } else {
        "Reminder saved."
    };
    Ok(Json(json!({ "status": true, "data": null, "message": message })).into_response())
}

/// Remove reminders for the requested content IDs from the authenticated account.
pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: DeleteReminderInput = request.parse()?;
    let ids = input.id.as_ref().map(parse_id_list).unwrap_or_default();
    if ids.is_empty() {
        return Ok(validation_error("id", "At least one reminder content ID is required."));
    }
    let existing = db::table("user_reminder")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("entertainment_id").is_in(&ids))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if existing == 0 {
        return Ok(error_response(
            StatusCode::BAD_REQUEST,
            "No matching reminder was found.",
        ));
    }
    db::table("user_reminder")
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("entertainment_id").is_in(&ids))
        .filter(col("deleted_at").is_null())
        .delete()
        .await?;
    Ok(Json(json!({ "status": true, "data": null, "message": "Reminder removed." })).into_response())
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
        Value::Number(number) => number.as_i64()?,
        Value::String(value) => value.trim().parse::<i64>().ok()?,
        _ => return None,
    };
    (id > 0).then_some(id)
}

fn parse_id_list(value: &Value) -> Vec<i64> {
    let raw_values: Vec<String> = match value {
        Value::Array(items) => items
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
    let mut ids = raw_values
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

fn valid_date(value: &str) -> bool {
    let mut parts = value.split('-');
    let (Some(year), Some(month), Some(day), None) = (parts.next(), parts.next(), parts.next(), parts.next()) else {
        return false;
    };
    if year.len() != 4 || month.len() != 2 || day.len() != 2 {
        return false;
    }
    let (Ok(year), Ok(month), Ok(day)) = (year.parse::<u32>(), month.parse::<u32>(), day.parse::<u32>()) else {
        return false;
    };
    if !(1..=12).contains(&month) {
        return false;
    }
    let leap = year % 4 == 0 && (year % 100 != 0 || year % 400 == 0);
    let max_day = match month {
        2 if leap => 29,
        2 => 28,
        4 | 6 | 9 | 11 => 30,
        _ => 31,
    };
    (1..=max_day).contains(&day)
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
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
    use super::{parse_flag, parse_id_list, valid_date};
    use serde_json::json;

    #[test]
    fn reminders_accept_numeric_ids_and_bound_deduplicated_lists() {
        assert_eq!(parse_id_list(&json!("3,2,3,nope")), vec![2, 3]);
        assert_eq!(parse_id_list(&json!([1, "2", -1])), vec![1, 2]);
    }

    #[test]
    fn reminder_flag_and_release_date_validation_are_strict() {
        assert_eq!(parse_flag(&json!(true)), Some(1));
        assert_eq!(parse_flag(&json!(2)), None);
        assert!(valid_date("2024-02-29"));
        assert!(!valid_date("2023-02-29"));
    }
}
