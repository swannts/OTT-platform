use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::{get, patch, post},
    Json, Router,
};
use serde_json::{json, Map, Value};

use crate::{
    shared::{authenticate, authenticate_optional, ok_response, require_admin_permission},
    ApiError, AppState,
};

use super::{
    models::{
        AdminNotificationQuery, AppConfigQuery, DeleteNotificationBody, NotificationCreateBody,
        NotificationListQuery, NotificationUpdateBody, SettingUpdateBody,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/app-configuration", get(app_configuration))
        .route("/api/v3/app-configuration", get(app_configuration_v3))
        .route("/api/store-access-token", post(store_access_token))
        .route("/api/token-revoke", post(token_revoke))
        .route("/api/optimize", get(optimize_tables))
        .route("/api/setting", get(setting_index).post(setting_store))
        .route(
            "/api/setting/{id}",
            get(setting_show)
                .put(setting_update)
                .patch(setting_update)
                .delete(setting_destroy),
        )
        .route(
            "/api/notification",
            get(notification_index).post(notification_store),
        )
        .route(
            "/api/notification/{id}",
            get(notification_show)
                .put(notification_update)
                .patch(notification_update)
                .delete(notification_destroy),
        )
        .route("/api/notification-list", get(notification_list))
        .route("/api/notification-count", get(notification_count))
        .route("/api/notification-mark-all-read", post(mark_all_as_read))
        .route("/api/notification/{id}/mark-read", post(mark_as_read))
        .route("/api/v3/delete-notification", post(delete_notification))
        .route(
            "/api/admin/notifications/counts",
            get(admin_notification_counts),
        )
        .route("/api/admin/notifications", get(admin_notifications_index))
        .route(
            "/api/admin/notifications/mark-all-read",
            post(admin_notifications_mark_all_read),
        )
        .route(
            "/api/admin/notifications/{notification}/read",
            patch(admin_notification_mark_read),
        )
        .route(
            "/api/admin/notifications/{notification}/archive",
            post(admin_notification_archive),
        )
        .route(
            "/api/admin/notifications/{notification}/restore",
            post(admin_notification_restore),
        )
}

async fn app_configuration(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AppConfigQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate_optional(&state, &headers).await;
    let device_type = headers.get("device-type").and_then(|v| v.to_str().ok());
    let user_agent = headers.get("user-agent").and_then(|v| v.to_str().ok());
    Ok(Json(
        service::get_app_configuration(
            &state.pool,
            user.map(|u| u.id),
            query.device_id.as_deref(),
            device_type,
            user_agent,
        )
        .await?,
    ))
}

async fn app_configuration_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AppConfigQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate_optional(&state, &headers).await;
    let device_type = headers.get("device-type").and_then(|v| v.to_str().ok());
    let user_agent = headers.get("user-agent").and_then(|v| v.to_str().ok());
    Ok(Json(
        service::get_app_configuration_v3(
            &state.pool,
            user.map(|u| u.id),
            query.device_id.as_deref(),
            device_type,
            user_agent,
        )
        .await?,
    ))
}

async fn store_access_token(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<Value>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::store_access_token(&state.pool, user.id, body).await;
    Ok(ok_response("Access token stored", json!(null)))
}

async fn token_revoke(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::token_revoke(&state.pool, user.token_id).await?;
    Ok(ok_response("Token revoked", json!(null)))
}

async fn optimize_tables(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("settings.security.manage")).await?;
    Ok(Json(service::optimize_tables(&state.pool).await?))
}

async fn setting_index(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    authenticate(&state, &headers).await?;
    Ok(Json(service::setting_index(&state.pool).await?))
}

async fn setting_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<Map<String, Value>>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = require_admin_permission(&state, &headers, Some("settings.general.manage")).await?;
    Ok((
        StatusCode::OK,
        Json(service::setting_store(&state.pool, user.id, body).await?),
    ))
}

async fn setting_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    authenticate(&state, &headers).await?;
    Ok(Json(service::setting_show(&state.pool, id).await?))
}

async fn setting_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
    Json(body): Json<SettingUpdateBody>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("settings.general.manage")).await?;
    Ok(Json(
        service::setting_update(&state.pool, user.id, id, body).await?,
    ))
}

async fn setting_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("settings.general.manage")).await?;
    Ok(Json(
        service::setting_destroy(&state.pool, user.id, id).await?,
    ))
}

async fn notification_index(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::notification_index(&state.pool, user.id).await?,
    ))
}

async fn notification_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<NotificationCreateBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok((
        StatusCode::CREATED,
        Json(service::notification_store(&state.pool, user.id, body).await?),
    ))
}

async fn notification_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::notification_show(&state.pool, user.id, &id).await?,
    ))
}

async fn notification_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
    Json(body): Json<NotificationUpdateBody>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::notification_update(&state.pool, user.id, &id, body).await?,
    ))
}

async fn notification_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::notification_destroy(&state.pool, user.id, &id).await?,
    ))
}

async fn notification_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<NotificationListQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::notification_list(&state.pool, user.id, query).await?,
    ))
}

async fn notification_count(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::notification_count(&state.pool, user.id).await?,
    ))
}

async fn mark_all_as_read(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::mark_all_as_read(&state.pool, user.id).await?;
    Ok(ok_response(
        "Mark read",
        json!({ "unread_notification_count": 0 }),
    ))
}

async fn mark_as_read(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::mark_as_read(&state.pool, user.id, &id).await?;
    Ok(ok_response("Mark read", Value::Null))
}

async fn delete_notification(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<DeleteNotificationBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let message = service::delete_notification(&state.pool, user.id, body).await?;
    Ok(ok_response(message, Value::Null))
}

async fn admin_notification_counts(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::admin_notification_counts(&state.pool, user.id).await?,
    ))
}

async fn admin_notifications_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AdminNotificationQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::admin_notifications_index(&state.pool, user.id, query).await?,
    ))
}

async fn admin_notifications_mark_all_read(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::admin_notifications_mark_all_read(&state.pool, user.id).await?,
    ))
}

async fn admin_notification_mark_read(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(notification): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::admin_notification_mark_read(&state.pool, user.id, &notification).await?,
    ))
}

async fn admin_notification_archive(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(notification): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::admin_notification_archive(&state.pool, user.id, &notification).await?,
    ))
}

async fn admin_notification_restore(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(notification): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::admin_notification_restore(&state.pool, user.id, &notification).await?,
    ))
}
