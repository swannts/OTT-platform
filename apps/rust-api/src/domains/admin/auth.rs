//! Bearer-token subset of Laravel Sanctum's administrative API.
//! Session-cookie auth remains on Laravel until its CSRF/session contract is ported.

use axum::{
    extract::{Query, State},
    http::HeaderMap,
    routing::{get, post},
    Json, Router,
};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, Row};

use crate::{ApiError, AppState};

const USER_MORPH: &str = "App\\Models\\User";

#[derive(FromRow)]
struct TokenIdentity {
    token_id: u64,
    id: u64,
    first_name: Option<String>,
    last_name: Option<String>,
    email: String,
}

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/admin/me", get(me))
        .route("/api/admin/logout", post(logout))
        .route("/api/admin/dashboard", get(dashboard))
        .route("/api/admin/permissions", get(permissions))
}

async fn authenticate(state: &AppState, headers: &HeaderMap) -> Result<TokenIdentity, ApiError> {
    let authorization = headers
        .get(axum::http::header::AUTHORIZATION)
        .and_then(|value| value.to_str().ok())
        .ok_or(ApiError::Unauthorized)?;
    let token = authorization
        .strip_prefix("Bearer ")
        .ok_or(ApiError::Unauthorized)?;
    let (token_id, plain) = token.split_once('|').ok_or(ApiError::Unauthorized)?;
    let token_id = token_id
        .parse::<u64>()
        .map_err(|_| ApiError::Unauthorized)?;
    if plain.is_empty() || plain.len() > 1024 {
        return Err(ApiError::Unauthorized);
    }
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let identity: Option<TokenIdentity> = sqlx::query_as(
        "SELECT t.id AS token_id, u.id, u.first_name, u.last_name, u.email \
         FROM personal_access_tokens t JOIN users u ON u.id = t.tokenable_id \
         WHERE t.id = ? AND t.token = ? AND t.tokenable_type = ? \
         AND (t.expires_at IS NULL OR t.expires_at > UTC_TIMESTAMP()) \
         AND u.status = 1 AND u.is_banned = 0 AND u.deleted_at IS NULL LIMIT 1",
    )
    .bind(token_id)
    .bind(digest)
    .bind(USER_MORPH)
    .fetch_optional(&state.pool)
    .await?;
    let identity = identity.ok_or(ApiError::Unauthorized)?;
    if !has_permission(state, identity.id, "admin.access").await? {
        return Err(ApiError::Forbidden);
    }
    // Sanctum records token use. Failure to update this metadata does not grant access.
    sqlx::query("UPDATE personal_access_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(identity.token_id)
        .execute(&state.pool)
        .await?;
    Ok(identity)
}

async fn has_permission(state: &AppState, user_id: u64, name: &str) -> Result<bool, ApiError> {
    let direct: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_permissions mp \
         JOIN permissions p ON p.id = mp.permission_id \
         WHERE mp.model_id = ? AND mp.model_type = ? AND p.name = ? AND p.guard_name = 'web'",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .bind(name)
    .fetch_one(&state.pool)
    .await?;
    if direct > 0 {
        return Ok(true);
    }
    let via_role: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id AND r.is_active = 1 \
         JOIN role_has_permissions rp ON rp.role_id = r.id \
         JOIN permissions p ON p.id = rp.permission_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND p.name = ? AND p.guard_name = 'web'",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .bind(name)
    .fetch_one(&state.pool)
    .await?;
    Ok(via_role > 0)
}

async fn user_payload(state: &AppState, identity: &TokenIdentity) -> Result<Value, ApiError> {
    let roles: Vec<String> = sqlx::query_scalar(
        "SELECT r.name FROM model_has_roles mr JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_active = 1 AND r.is_admin_role = 1 ORDER BY r.id",
    ).bind(identity.id).bind(USER_MORPH).fetch_all(&state.pool).await?;
    let permissions: Vec<String> = sqlx::query_scalar(
        "SELECT DISTINCT p.name FROM permissions p \
         WHERE EXISTS (SELECT 1 FROM model_has_permissions mp WHERE mp.permission_id = p.id AND mp.model_id = ? AND mp.model_type = ?) \
         OR EXISTS (SELECT 1 FROM role_has_permissions rp JOIN roles r ON r.id = rp.role_id AND r.is_active = 1 AND r.is_admin_role = 1 \
         JOIN model_has_roles mr ON mr.role_id = r.id AND mr.model_id = ? AND mr.model_type = ? WHERE rp.permission_id = p.id) ORDER BY p.name",
    ).bind(identity.id).bind(USER_MORPH).bind(identity.id).bind(USER_MORPH)
        .fetch_all(&state.pool).await?;
    let name = format!(
        "{} {}",
        identity.first_name.as_deref().unwrap_or(""),
        identity.last_name.as_deref().unwrap_or("")
    )
    .trim()
    .to_owned();
    Ok(json!({
        "id": identity.id,
        "name": if name.is_empty() { &identity.email } else { &name },
        "email": identity.email,
        "role": roles.first(),
        "roles": roles,
        "permissions": permissions,
    }))
}

async fn me(State(state): State<AppState>, headers: HeaderMap) -> Result<Json<Value>, ApiError> {
    let identity = authenticate(&state, &headers).await?;
    Ok(Json(
        json!({"user": user_payload(&state, &identity).await?}),
    ))
}

async fn logout(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let identity = authenticate(&state, &headers).await?;
    sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
        .bind(identity.token_id)
        .execute(&state.pool)
        .await?;
    Ok(Json(json!({"message": "Signed out."})))
}

async fn dashboard(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let identity = authenticate(&state, &headers).await?;
    if !has_permission(&state, identity.id, "admin.dashboard.view").await? {
        return Err(ApiError::Forbidden);
    }
    let row = sqlx::query(
        "SELECT \
         (SELECT COUNT(*) FROM users WHERE user_type = 'user' AND deleted_at IS NULL) AS viewers, \
         (SELECT COUNT(*) FROM users WHERE user_type = 'user' AND is_subscribe = 1 AND deleted_at IS NULL) AS subscribers, \
         (SELECT COUNT(*) FROM entertainments WHERE status = 1 AND type = 'movie' AND deleted_at IS NULL) AS movies, \
         (SELECT COUNT(*) FROM entertainments WHERE status = 1 AND type = 'tvshow' AND deleted_at IS NULL) AS series, \
         (SELECT COUNT(*) FROM videos WHERE status = 1 AND deleted_at IS NULL) AS videos, \
         (SELECT COUNT(*) FROM live_tv_channel WHERE status = 1 AND deleted_at IS NULL) AS liveChannels",
    ).fetch_one(&state.pool).await?;
    Ok(Json(json!({
        "viewers": row.try_get::<i64, _>("viewers")?,
        "subscribers": row.try_get::<i64, _>("subscribers")?,
        "movies": row.try_get::<i64, _>("movies")?,
        "series": row.try_get::<i64, _>("series")?,
        "videos": row.try_get::<i64, _>("videos")?,
        "liveChannels": row.try_get::<i64, _>("liveChannels")?,
    })))
}

#[derive(Default, Deserialize)]
struct PermissionFilters {
    search: Option<String>,
    module: Option<String>,
}

#[derive(FromRow)]
struct PermissionRoleRow {
    permission_name: String,
    role_id: Option<u64>,
    role_name: Option<String>,
    role_title: Option<String>,
}

async fn permissions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<PermissionFilters>,
) -> Result<Json<Value>, ApiError> {
    let identity = authenticate(&state, &headers).await?;
    if !has_permission(&state, identity.id, "admin.permissions.view").await? {
        return Err(ApiError::Forbidden);
    }
    if filters
        .search
        .as_ref()
        .is_some_and(|value| value.len() > 125)
        || filters
            .module
            .as_ref()
            .is_some_and(|value| value.len() > 40)
    {
        return Err(ApiError::BadRequest("invalid permission filters"));
    }
    // Generated from RbacRegistry; only recognized permissions can be returned.
    let catalog: std::collections::HashMap<String, String> = serde_json::from_str(include_str!(
        "../../../resources/admin_permission_catalog.json"
    ))
    .expect("permission catalog generated from RbacRegistry");
    let rows: Vec<PermissionRoleRow> = sqlx::query_as(
        "SELECT p.name AS permission_name, r.id AS role_id, r.name AS role_name, r.title AS role_title \
         FROM permissions p LEFT JOIN role_has_permissions rp ON rp.permission_id = p.id \
         LEFT JOIN roles r ON r.id = rp.role_id AND r.guard_name = 'web' AND r.is_admin_role = 1 \
         WHERE p.guard_name = 'web' ORDER BY p.name, r.title",
    ).fetch_all(&state.pool).await?;
    let search = filters.search.as_deref().unwrap_or("").to_lowercase();
    let module_filter = filters.module.as_deref().unwrap_or("");
    let mut by_permission: std::collections::BTreeMap<String, Vec<Value>> =
        std::collections::BTreeMap::new();
    for row in rows {
        if !catalog.contains_key(&row.permission_name)
            || !row.permission_name.to_lowercase().contains(&search)
            || (!module_filter.is_empty()
                && !row
                    .permission_name
                    .starts_with(&format!("{module_filter}.")))
        {
            continue;
        }
        let roles = by_permission.entry(row.permission_name).or_default();
        if let (Some(id), Some(name), Some(title)) = (row.role_id, row.role_name, row.role_title) {
            roles.push(json!({"id": id, "name": name, "title": title}));
        }
    }
    let mut data = Vec::with_capacity(by_permission.len());
    let mut groups = serde_json::Map::new();
    for (name, roles) in by_permission {
        let module = name.split('.').next().unwrap_or_default();
        let item = json!({
            "name": name,
            "description": catalog.get(&name),
            "module": module,
            "roles": roles,
        });
        groups
            .entry(module.to_owned())
            .or_insert_with(|| json!([]))
            .as_array_mut()
            .expect("group is an array")
            .push(item.clone());
        data.push(item);
    }
    Ok(Json(json!({"data": data, "groups": groups})))
}
