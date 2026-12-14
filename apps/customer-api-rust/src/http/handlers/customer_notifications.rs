use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use std::collections::HashSet;

use crate::http::handlers::customer_auth::{resolve_authenticated_customer, resolve_customer_viewer};

/// Return the authenticated customer's unread notification count.
pub async fn unread_count(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let count = db::table("notifications")
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(viewer.user_id))
        .filter(col("read_at").is_null())
        .count()
        .await?;

    Ok(Json(json!({ "status": true, "data": count })).into_response())
}

/// Return the authenticated customer's latest notifications in the legacy mobile shape.
pub async fn index(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("users")
        .filter(col("id").eq(viewer.user_id))
        .update(db::values! { last_notification_seen: now.clone(), updated_at: now.clone() })
        .await?;

    if query_param(&request, "type").as_deref() == Some("mark_as_read") {
        db::table("notifications")
            .filter(col("notifiable_type").eq("App\\Models\\User"))
            .filter(col("notifiable_id").eq(viewer.user_id))
            .filter(col("read_at").is_null())
            .update(db::values! { read_at: now.clone(), updated_at: now.clone() })
            .await?;
    }

    let notifications: Vec<NotificationRecord> = db::table("notifications")
        .select(["id", "notifiable_id", "data", "read_at", "created_at"])
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(viewer.user_id))
        .order_by(col("created_at").desc())
        .limit(100)
        .get()
        .await?;
    let unread_count = db::table("notifications")
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(viewer.user_id))
        .filter(col("read_at").is_null())
        .count()
        .await?;
    let data = notifications.into_iter().map(notification_item).collect::<Vec<_>>();

    Ok(Json(json!({
        "notification_data": data,
        "unread_notification_count": unread_count,
        "message": "Notifications loaded.",
        "status": true,
    }))
    .into_response())
}

#[derive(db::FromRow)]
struct NotificationRecord {
    id: String,
    notifiable_id: i64,
    data: String,
    read_at: Option<String>,
    created_at: Option<String>,
}

fn notification_item(notification: NotificationRecord) -> Value {
    let data = serde_json::from_str::<Value>(&notification.data).unwrap_or(Value::Null);
    let inner = data
        .get("data")
        .filter(|value| value.is_object())
        .cloned()
        .unwrap_or_else(|| json!({}));
    let notification_type = inner.get("notification_type").cloned().unwrap_or(Value::Null);
    let is_episode_or_season = matches!(notification_type.as_str(), Some("season_add" | "episode_add"));
    let content_id = if is_episode_or_season {
        inner.get("tv_show_id").cloned()
    } else {
        inner.get("id").cloned()
    }
    .unwrap_or(Value::Null);
    let subject = data.get("subject").cloned().unwrap_or(Value::Null);
    let message = data
        .get("message")
        .or_else(|| inner.get("message"))
        .cloned()
        .unwrap_or(Value::Null);
    let description = inner.get("message").cloned().unwrap_or(Value::Null);
    let detail = json!({
        "id": content_id,
        "notification_type": notification_type,
        "subject": subject,
        "description": description,
        "thumbnail_image": "",
    });

    json!({
        "notification_id": notification.id,
        "id": notification.notifiable_id,
        "content_id": content_id,
        "tv_show_id": inner.get("tv_show_id").cloned().unwrap_or(Value::Null),
        "title": data.get("subject").cloned().unwrap_or(Value::Null),
        "message": message,
        "notification_type": notification_type,
        "is_already_read": i64::from(notification.read_at.is_some()),
        "data": detail,
        "date_time": notification.created_at,
    })
}

fn query_param(request: &Request, name: &str) -> Option<String> {
    request.uri().query()?.split('&').rev().find_map(|pair| {
        let (key, value) = pair.split_once('=')?;
        (key == name).then(|| value.replace('+', " "))
    })
}

/// Mark all unread notifications for the authenticated customer as read.
pub async fn mark_all_read(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("notifications")
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(viewer.user_id))
        .filter(col("read_at").is_null())
        .update(db::values! { read_at: now.clone(), updated_at: now })
        .await?;

    Ok(Json(json!({
        "status": true,
        "message": "Notifications marked as read.",
        "data": { "unread_notification_count": 0 },
    }))
    .into_response())
}

/// Mark one of the authenticated customer's notifications as read.
pub async fn mark_read(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let Some(id) = notification_id_from_path(request.uri().path()) else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Notification not found."));
    };

    let notification: Option<NotificationId> = db::table("notifications")
        .select(["id"])
        .filter(col("id").eq(id))
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(viewer.user_id))
        .first()
        .await?;
    if notification.is_none() {
        return Ok(error_response(StatusCode::NOT_FOUND, "Notification not found."));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("notifications")
        .filter(col("id").eq(id))
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(viewer.user_id))
        .filter(col("read_at").is_null())
        .update(db::values! { read_at: now.clone(), updated_at: now })
        .await?;

    Ok(Json(json!({ "status": true, "message": "Notification marked as read." })).into_response())
}

#[derive(db::FromRow)]
struct NotificationId {
    id: String,
}

#[laravel::query]
pub struct DeleteNotificationFilters {
    pub id: Option<String>,
    pub r#type: Option<String>,
}

/// Delete one or more notifications owned by the authenticated customer.
pub async fn delete(Query(filters): Query<DeleteNotificationFilters>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let query = db::table("notifications")
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(user_id));
    if filters.r#type.as_deref() == Some("all") {
        query.delete().await?;
        return Ok(Json(json!({ "status": true, "message": "Notifications deleted." })).into_response());
    }

    let Some(ids) = filters.id.as_deref().and_then(parse_notification_ids) else {
        return Ok(error_response(
            StatusCode::BAD_REQUEST,
            "A notification id is required.",
        ));
    };
    let owned: Vec<NotificationId> = db::table("notifications")
        .select(["id"])
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(user_id))
        .filter(col("id").is_in(&ids))
        .get()
        .await?;
    let owned_ids: HashSet<&str> = owned.iter().map(|row| row.id.as_str()).collect();
    if ids.iter().any(|id| !owned_ids.contains(id.as_str())) {
        return Ok(error_response(StatusCode::NOT_FOUND, "Notification not found."));
    }

    db::table("notifications")
        .filter(col("notifiable_type").eq("App\\Models\\User"))
        .filter(col("notifiable_id").eq(user_id))
        .filter(col("id").is_in(&ids))
        .delete()
        .await?;

    Ok(Json(json!({ "status": true, "message": "Notifications deleted." })).into_response())
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn notification_id_from_path(path: &str) -> Option<&str> {
    let segments: Vec<_> = path.trim_matches('/').split('/').collect();
    if segments.len() != 4 || segments[0] != "api" || segments[1] != "notification" || segments[3] != "mark-read" {
        return None;
    }
    (!segments[2].is_empty()).then_some(segments[2])
}

fn parse_notification_ids(raw: &str) -> Option<Vec<String>> {
    let mut ids = Vec::new();
    let mut seen = HashSet::new();
    for id in raw.split(',').map(str::trim) {
        if id.is_empty() || id.len() > 64 {
            return None;
        }
        if seen.insert(id.to_owned()) {
            ids.push(id.to_owned());
        }
        if ids.len() > 100 {
            return None;
        }
    }
    (!ids.is_empty()).then_some(ids)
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
    use super::{notification_id_from_path, parse_notification_ids};

    #[test]
    fn notification_id_is_extracted_only_from_the_expected_action_path() {
        assert_eq!(
            notification_id_from_path("/api/notification/7d2c/mark-read"),
            Some("7d2c")
        );
        assert_eq!(notification_id_from_path("/api/notification/mark-read"), None);
        assert_eq!(
            notification_id_from_path("/api/admin/notification/7d2c/mark-read"),
            None
        );
    }

    #[test]
    fn notification_id_lists_are_trimmed_deduplicated_and_bounded() {
        assert_eq!(
            parse_notification_ids("first, second,first"),
            Some(vec!["first".to_owned(), "second".to_owned()])
        );
        assert_eq!(parse_notification_ids("one,,two"), None);
        assert_eq!(parse_notification_ids(""), None);
    }
}
