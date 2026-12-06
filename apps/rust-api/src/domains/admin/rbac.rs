use std::collections::{BTreeSet, HashMap, HashSet};

use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, patch, post, put},
    Json, Router,
};
use chrono::{Duration, NaiveDateTime, Utc};
use rand::{distributions::Alphanumeric, Rng};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, MySql, MySqlPool, QueryBuilder, Transaction};
use uuid::Uuid;

use crate::{
    shared::{
        has_permission, hash_laravel_bcrypt, pagination_bounds, require_admin_permission,
        verify_laravel_bcrypt, USER_MORPH,
    },
    ApiError, AppState,
};

const RESERVED_SYSTEM_ROLES: &[&str] = &[
    "super-admin",
    "platform_admin",
    "content_manager",
    "content_editor",
    "content_reviewer",
    "media_manager",
    "subscription_manager",
    "finance_manager",
    "marketing_manager",
    "customer_support",
    "analytics_manager",
    "technical_operations_admin",
];

const ROLE_MORPH: &str = "App\\Models\\Role";
const INVITATION_MORPH: &str = "App\\Models\\AdminInvitation";

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/admin/login", post(admin_login))
        .route("/api/admin/invitations/accept", post(accept_invitation))
        .route("/api/admin/roles", get(list_roles).post(create_role))
        .route(
            "/api/admin/roles/{role}",
            get(show_role).put(update_role).delete(delete_role),
        )
        .route("/api/admin/staff", get(list_staff))
        .route("/api/admin/staff/invitations", post(invite_staff))
        .route("/api/admin/staff/{user}/roles", put(update_staff_roles))
        .route("/api/admin/staff/{user}/status", patch(update_staff_status))
        .route(
            "/api/admin/staff/{user}/sessions/revoke",
            post(revoke_staff_sessions),
        )
        .route(
            "/api/admin/staff/{user}/permissions",
            get(staff_effective_permissions),
        )
}

fn permission_catalog() -> HashMap<String, String> {
    serde_json::from_str(include_str!(
        "../../../resources/admin_permission_catalog.json"
    ))
    .expect("permission catalog generated from RbacRegistry")
}

fn error_json(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "message": message }))).into_response()
}

fn slugify_underscore(input: &str) -> String {
    let mut out = String::new();
    let mut prev_sep = true;
    for ch in input.trim().chars() {
        if ch.is_ascii_alphanumeric() {
            out.push(ch.to_ascii_lowercase());
            prev_sep = false;
        } else if !prev_sep {
            out.push('_');
            prev_sep = true;
        }
    }
    out.trim_matches('_').to_owned()
}

fn request_id_from_headers(headers: &HeaderMap) -> String {
    if let Some(raw) = headers.get("X-Request-ID").and_then(|v| v.to_str().ok()) {
        if !raw.is_empty()
            && raw.len() <= 64
            && raw
                .chars()
                .all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | ':' | '-'))
        {
            return raw.to_owned();
        }
    }
    Uuid::new_v4().to_string()
}

async fn record_audit(
    tx: &mut Transaction<'_, MySql>,
    actor_id: Option<u64>,
    action: &str,
    resource_type: Option<&str>,
    resource_id: Option<String>,
    before_values: Option<Value>,
    after_values: Option<Value>,
    outcome: &str,
    request_id: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO admin_audit_logs \
         (actor_id, action, resource_type, resource_id, request_id, before_values, after_values, outcome, created_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())",
    )
    .bind(actor_id)
    .bind(action)
    .bind(resource_type)
    .bind(resource_id)
    .bind(request_id)
    .bind(before_values.map(|v| v.to_string()))
    .bind(after_values.map(|v| v.to_string()))
    .bind(outcome)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

#[derive(FromRow)]
struct AdminLoginUser {
    id: u64,
    first_name: Option<String>,
    last_name: Option<String>,
    email: String,
    password: String,
    status: i8,
    is_banned: i8,
}

#[derive(Deserialize)]
struct AdminLoginPayload {
    email: Option<String>,
    password: Option<String>,
}

async fn admin_login(
    State(state): State<AppState>,
    Json(payload): Json<AdminLoginPayload>,
) -> Result<Response, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim();
    let password = payload.password.as_deref().unwrap_or("");
    if email.is_empty() || password.is_empty() || email.len() > 255 || password.len() > 255 {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email and password fields are required.",
        ));
    }

    let mut tx = state.pool.begin().await?;
    let user: Option<AdminLoginUser> = sqlx::query_as(
        "SELECT id, first_name, last_name, email, password, status, is_banned \
         FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(email)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(user) = user else {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The provided credentials are invalid.",
        ));
    };

    if user.status != 1 || user.is_banned == 1 || !verify_laravel_bcrypt(password, &user.password) {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The provided credentials are invalid.",
        ));
    }

    if !has_permission(&state.pool, user.id, "admin.access").await? {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The provided credentials are invalid.",
        ));
    }

    let plain: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(40)
        .map(char::from)
        .collect();
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let token_res = sqlx::query(
        "INSERT INTO personal_access_tokens \
         (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at) \
         VALUES (?, ?, 'ott-admin-ui', ?, '[\"admin\"]', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 8 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(USER_MORPH)
    .bind(user.id)
    .bind(digest)
    .execute(&mut *tx)
    .await?;
    let token_id = token_res.last_insert_id();
    let token = format!("{token_id}|{plain}");
    tx.commit().await?;

    let roles: Vec<String> = sqlx::query_scalar(
        "SELECT r.name FROM model_has_roles mr JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_active = 1 AND r.is_admin_role = 1 ORDER BY r.id",
    )
    .bind(user.id)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?;

    let permissions: Vec<String> = sqlx::query_scalar(
        "SELECT DISTINCT p.name FROM permissions p \
         WHERE EXISTS (SELECT 1 FROM model_has_permissions mp WHERE mp.permission_id = p.id AND mp.model_id = ? AND mp.model_type = ?) \
         OR EXISTS (SELECT 1 FROM role_has_permissions rp JOIN roles r ON r.id = rp.role_id AND r.is_active = 1 AND r.is_admin_role = 1 \
         JOIN model_has_roles mr ON mr.role_id = r.id AND mr.model_id = ? AND mr.model_type = ? WHERE rp.permission_id = p.id) \
         ORDER BY p.name",
    )
    .bind(user.id)
    .bind(USER_MORPH)
    .bind(user.id)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?;

    let name = format!(
        "{} {}",
        user.first_name.as_deref().unwrap_or(""),
        user.last_name.as_deref().unwrap_or("")
    )
    .trim()
    .to_owned();

    Ok(Json(json!({
        "token": token,
        "user": {
            "id": user.id,
            "name": if name.is_empty() { user.email.clone() } else { name },
            "email": user.email,
            "role": roles.first(),
            "roles": roles,
            "permissions": permissions,
        }
    }))
    .into_response())
}

#[derive(FromRow)]
struct InvitationRow {
    id: u64,
    email: String,
    role_names: Value,
    expires_at: NaiveDateTime,
    accepted_at: Option<NaiveDateTime>,
    revoked_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
struct AcceptInvitationPayload {
    token: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
    password: Option<String>,
    password_confirmation: Option<String>,
}

async fn accept_invitation(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<AcceptInvitationPayload>,
) -> Result<Response, ApiError> {
    let token = payload.token.as_deref().unwrap_or("");
    let first_name = payload.first_name.as_deref().unwrap_or("").trim();
    let password = payload.password.as_deref().unwrap_or("");
    let confirm = payload.password_confirmation.as_deref().unwrap_or("");

    if token.len() != 64
        || first_name.is_empty()
        || first_name.len() > 191
        || password.len() < 14
        || password != confirm
    {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Invalid invitation acceptance payload.",
        ));
    }

    let token_hash = hex::encode(Sha256::digest(token.as_bytes()));
    let password_hash = hash_laravel_bcrypt(password)?;
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let invitation: Option<InvitationRow> = sqlx::query_as(
        "SELECT id, email, role_names, expires_at, accepted_at, revoked_at \
         FROM admin_invitations \
         WHERE token_hash = ? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1 FOR UPDATE",
    )
    .bind(&token_hash)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(inv) = invitation else {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This invitation is invalid or expired.",
        ));
    };

    if inv.accepted_at.is_some()
        || inv.revoked_at.is_some()
        || inv.expires_at <= Utc::now().naive_utc()
    {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This invitation is invalid or expired.",
        ));
    }

    let existing_email: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL",
    )
    .bind(inv.email.to_lowercase())
    .fetch_one(&mut *tx)
    .await?;
    if existing_email > 0 {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::CONFLICT,
            "This email already has an account.",
        ));
    }

    let role_names: Vec<String> =
        serde_json::from_value(inv.role_names.clone()).unwrap_or_default();
    if role_names.is_empty() {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A role in this invitation is no longer available. Request a new invitation.",
        ));
    }

    let placeholders = vec!["?"; role_names.len()].join(", ");
    let role_query = format!(
        "SELECT id, name FROM roles WHERE guard_name = 'web' AND is_admin_role = 1 AND is_active = 1 AND name IN ({placeholders}) FOR UPDATE"
    );
    let mut rq = sqlx::query_as::<_, (u64, String)>(&role_query);
    for r in &role_names {
        rq = rq.bind(r);
    }
    let found_roles = rq.fetch_all(&mut *tx).await?;
    if found_roles.len() != role_names.len() {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A role in this invitation is no longer available. Request a new invitation.",
        ));
    }

    let res = sqlx::query(
        "INSERT INTO users \
         (first_name, last_name, username, email, password, user_type, status, is_banned, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'admin', 1, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(first_name)
    .bind(payload.last_name.as_deref())
    .bind(&inv.email)
    .bind(&inv.email)
    .bind(password_hash)
    .execute(&mut *tx)
    .await?;
    let user_id = res.last_insert_id();

    for (role_id, _) in &found_roles {
        sqlx::query(
            "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)",
        )
        .bind(role_id)
        .bind(USER_MORPH)
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    }

    sqlx::query(
        "UPDATE admin_invitations SET accepted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(inv.id)
    .execute(&mut *tx)
    .await?;

    let accepted_names: Vec<String> = found_roles.into_iter().map(|(_, n)| n).collect();
    record_audit(
        &mut tx,
        Some(user_id),
        "staff.invitation.accepted",
        Some(USER_MORPH),
        Some(user_id.to_string()),
        None,
        Some(json!({ "role_names": accepted_names })),
        "success",
        &req_id,
    )
    .await?;

    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "message": "Invitation accepted. You can now sign in.",
            "user_id": user_id,
        })),
    )
        .into_response())
}

#[derive(FromRow)]
struct RoleRow {
    id: u64,
    name: String,
    title: String,
    description: Option<String>,
    is_fixed: i8,
    is_admin_role: i8,
    is_active: i8,
}

async fn serialize_role(
    pool: &MySqlPool,
    role: &RoleRow,
    catalog: &HashMap<String, String>,
) -> Result<Value, ApiError> {
    let staff_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_roles WHERE role_id = ? AND model_type = ?",
    )
    .bind(role.id)
    .bind(USER_MORPH)
    .fetch_one(pool)
    .await?;

    let perm_names: Vec<String> = sqlx::query_scalar(
        "SELECT p.name FROM role_has_permissions rp \
         JOIN permissions p ON p.id = rp.permission_id \
         WHERE rp.role_id = ? ORDER BY p.name",
    )
    .bind(role.id)
    .fetch_all(pool)
    .await?;

    let mut perm_descriptions = serde_json::Map::new();
    for name in &perm_names {
        let desc = catalog
            .get(name)
            .cloned()
            .unwrap_or_else(|| "Legacy permission".to_owned());
        perm_descriptions.insert(name.clone(), Value::String(desc));
    }

    Ok(json!({
        "id": role.id,
        "name": role.name,
        "title": role.title,
        "description": role.description,
        "is_system": role.is_fixed == 1,
        "is_active": role.is_active == 1,
        "staff_count": staff_count,
        "permissions": perm_names,
        "permission_descriptions": perm_descriptions,
    }))
}

#[derive(Default, Deserialize)]
struct RoleListFilters {
    search: Option<String>,
    scope: Option<String>,
    active: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

async fn list_roles(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<RoleListFilters>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.roles.view")).await?;
    let (page, per_page, offset) = pagination_bounds(filters.page, filters.per_page, 25);

    let mut count_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT COUNT(*) FROM roles WHERE guard_name = 'web' AND is_admin_role = 1",
    );
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active \
         FROM roles WHERE guard_name = 'web' AND is_admin_role = 1",
    );

    if let Some(search) = filters
        .search
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
    {
        let pattern = format!("%{search}%");
        count_qb
            .push(" AND (title LIKE ")
            .push_bind(pattern.clone())
            .push(" OR name LIKE ")
            .push_bind(pattern.clone())
            .push(")");
        data_qb
            .push(" AND (title LIKE ")
            .push_bind(pattern.clone())
            .push(" OR name LIKE ")
            .push_bind(pattern)
            .push(")");
    }

    if let Some(scope) = filters.scope.as_deref() {
        if scope == "system" || scope == "custom" {
            let fixed = i8::from(scope == "system");
            count_qb.push(" AND is_fixed = ").push_bind(fixed);
            data_qb.push(" AND is_fixed = ").push_bind(fixed);
        }
    }

    if let Some(active_raw) = filters.active.as_deref() {
        let active_flag = i8::from(active_raw == "1" || active_raw.eq_ignore_ascii_case("true"));
        count_qb.push(" AND is_active = ").push_bind(active_flag);
        data_qb.push(" AND is_active = ").push_bind(active_flag);
    }

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    data_qb
        .push(" ORDER BY title ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let roles: Vec<RoleRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let catalog = permission_catalog();
    let mut items = Vec::with_capacity(roles.len());
    for role in &roles {
        items.push(serialize_role(&state.pool, role, &catalog).await?);
    }

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(Json(json!({
        "data": items,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
    .into_response())
}

#[derive(Deserialize)]
struct RoleUpsertPayload {
    title: Option<String>,
    description: Option<String>,
    is_active: Option<bool>,
    permissions: Option<Vec<String>>,
}

async fn validate_role_permissions(
    pool: &MySqlPool,
    actor_id: u64,
    names: &[String],
    catalog: &HashMap<String, String>,
) -> Result<(), Response> {
    match has_permission(pool, actor_id, "admin.permissions.manage").await {
        Ok(true) => {}
        Ok(false) => return Err(ApiError::Forbidden.into_response()),
        Err(e) => return Err(e.into_response()),
    }
    if names.len() > 100 {
        return Err(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Too many permissions selected.",
        ));
    }
    let mut seen = HashSet::new();
    for name in names {
        if !seen.insert(name) {
            return Err(error_json(
                StatusCode::UNPROCESSABLE_ENTITY,
                "Duplicate permissions are not allowed.",
            ));
        }
        if !catalog.contains_key(name) {
            return Err(error_json(
                StatusCode::UNPROCESSABLE_ENTITY,
                "The permission list contains unrecognized permissions.",
            ));
        }
    }
    Ok(())
}

async fn sync_role_permissions_in_tx(
    tx: &mut Transaction<'_, MySql>,
    role_id: u64,
    names: &[String],
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM role_has_permissions WHERE role_id = ?")
        .bind(role_id)
        .execute(&mut **tx)
        .await?;

    if names.is_empty() {
        return Ok(());
    }

    let placeholders = vec!["?"; names.len()].join(", ");
    let q =
        format!("SELECT id FROM permissions WHERE guard_name = 'web' AND name IN ({placeholders})");
    let mut query = sqlx::query_scalar::<_, u64>(&q);
    for name in names {
        query = query.bind(name);
    }
    let perm_ids = query.fetch_all(&mut **tx).await?;
    for pid in perm_ids {
        sqlx::query(
            "INSERT IGNORE INTO role_has_permissions (permission_id, role_id) VALUES (?, ?)",
        )
        .bind(pid)
        .bind(role_id)
        .execute(&mut **tx)
        .await?;
    }
    Ok(())
}

async fn create_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<RoleUpsertPayload>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.roles.create")).await?;
    let title = payload.title.as_deref().unwrap_or("").trim();
    if title.len() < 2 || title.len() > 191 {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The title field must be between 2 and 191 characters.",
        ));
    }

    let catalog = permission_catalog();
    let perm_names = payload.permissions.clone().unwrap_or_default();
    if payload.permissions.is_some() {
        if let Err(resp) =
            validate_role_permissions(&state.pool, actor.id, &perm_names, &catalog).await
        {
            return Ok(resp);
        }
    }

    let name = slugify_underscore(title);
    if name.is_empty() || name.len() > 125 {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The role name is invalid.",
        ));
    }
    if RESERVED_SYSTEM_ROLES.contains(&name.as_str()) {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "System role names are reserved.",
        ));
    }

    let exists: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM roles WHERE name = ? AND guard_name = 'web'")
            .bind(&name)
            .fetch_one(&state.pool)
            .await?;
    if exists > 0 {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A role with this name already exists.",
        ));
    }

    let is_active = i8::from(payload.is_active.unwrap_or(true));
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO roles \
         (name, title, description, guard_name, is_fixed, is_admin_role, is_active, created_at, updated_at) \
         VALUES (?, ?, ?, 'web', 0, 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&name)
    .bind(title)
    .bind(payload.description.as_deref())
    .bind(is_active)
    .execute(&mut *tx)
    .await?;
    let role_id = res.last_insert_id();

    if !perm_names.is_empty() {
        sync_role_permissions_in_tx(&mut tx, role_id, &perm_names).await?;
    }

    let mut sorted_perms = perm_names.clone();
    sorted_perms.sort();
    record_audit(
        &mut tx,
        Some(actor.id),
        "role.created",
        Some(ROLE_MORPH),
        Some(role_id.to_string()),
        None,
        Some(json!({
            "name": name,
            "title": title,
            "description": payload.description,
            "is_fixed": false,
            "is_active": is_active == 1,
            "permissions": sorted_perms,
        })),
        "success",
        &req_id,
    )
    .await?;
    tx.commit().await?;

    let created: RoleRow = sqlx::query_as(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active FROM roles WHERE id = ?",
    )
    .bind(role_id)
    .fetch_one(&state.pool)
    .await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": serialize_role(&state.pool, &created, &catalog).await? })),
    )
        .into_response())
}

async fn show_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(role_id): Path<u64>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.roles.view")).await?;
    let role: Option<RoleRow> = sqlx::query_as(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active \
         FROM roles WHERE id = ? AND guard_name = 'web' AND is_admin_role = 1 LIMIT 1",
    )
    .bind(role_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(role) = role else {
        return Err(ApiError::NotFound);
    };

    let catalog = permission_catalog();
    let role_json = serialize_role(&state.pool, &role, &catalog).await?;

    #[derive(FromRow)]
    struct StaffMember {
        id: u64,
        first_name: Option<String>,
        last_name: Option<String>,
        email: String,
        status: i8,
    }
    let staff_rows: Vec<StaffMember> = sqlx::query_as(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.status \
         FROM model_has_roles mr \
         JOIN users u ON u.id = mr.model_id \
         WHERE mr.role_id = ? AND mr.model_type = ? AND u.deleted_at IS NULL \
         LIMIT 100",
    )
    .bind(role.id)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?;

    let staff: Vec<Value> = staff_rows
        .into_iter()
        .map(|s| {
            json!({
                "id": s.id,
                "first_name": s.first_name,
                "last_name": s.last_name,
                "email": s.email,
                "status": s.status,
            })
        })
        .collect();

    #[derive(FromRow)]
    struct AuditRow {
        id: u64,
        actor_id: Option<u64>,
        action: String,
        resource_type: Option<String>,
        resource_id: Option<String>,
        request_id: Option<String>,
        before_values: Option<Value>,
        after_values: Option<Value>,
        outcome: String,
        created_at: NaiveDateTime,
    }
    let history_rows: Vec<AuditRow> = sqlx::query_as(
        "SELECT id, actor_id, action, resource_type, resource_id, request_id, \
                before_values, after_values, outcome, created_at \
         FROM admin_audit_logs \
         WHERE resource_type = ? AND resource_id = ? \
         ORDER BY created_at DESC LIMIT 25",
    )
    .bind(ROLE_MORPH)
    .bind(role.id.to_string())
    .fetch_all(&state.pool)
    .await?;

    let history: Vec<Value> = history_rows
        .into_iter()
        .map(|h| {
            json!({
                "id": h.id,
                "actor_id": h.actor_id,
                "action": h.action,
                "resource_type": h.resource_type,
                "resource_id": h.resource_id,
                "request_id": h.request_id,
                "before_values": h.before_values,
                "after_values": h.after_values,
                "outcome": h.outcome,
                "created_at": h.created_at.format("%Y-%m-%d %H:%M:%S").to_string(),
            })
        })
        .collect();

    Ok(Json(json!({
        "data": role_json,
        "staff": staff,
        "history": history,
    }))
    .into_response())
}

async fn update_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(role_id): Path<u64>,
    Json(payload): Json<RoleUpsertPayload>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.roles.update")).await?;
    let role: Option<RoleRow> = sqlx::query_as(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active \
         FROM roles WHERE id = ? AND guard_name = 'web' AND is_admin_role = 1 LIMIT 1",
    )
    .bind(role_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(role) = role else {
        return Err(ApiError::NotFound);
    };
    if role.is_fixed == 1 {
        return Err(ApiError::Forbidden);
    }

    let catalog = permission_catalog();
    if let Some(ref perms) = payload.permissions {
        if let Err(resp) = validate_role_permissions(&state.pool, actor.id, perms, &catalog).await {
            return Ok(resp);
        }
    }

    let new_title = match payload.title.as_deref() {
        Some(t) => {
            let trimmed = t.trim();
            if trimmed.len() < 2 || trimmed.len() > 191 {
                return Ok(error_json(
                    StatusCode::UNPROCESSABLE_ENTITY,
                    "The title field must be between 2 and 191 characters.",
                ));
            }
            Some(trimmed.to_owned())
        }
        None => None,
    };

    let before_perms: Vec<String> = sqlx::query_scalar(
        "SELECT p.name FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? ORDER BY p.name",
    )
    .bind(role.id)
    .fetch_all(&state.pool)
    .await?;
    let before_snapshot = json!({
        "name": role.name,
        "title": role.title,
        "description": role.description,
        "is_fixed": role.is_fixed == 1,
        "is_active": role.is_active == 1,
        "permissions": before_perms,
    });

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let final_name = if let Some(ref t) = new_title {
        let slug = slugify_underscore(t);
        if slug.is_empty() || RESERVED_SYSTEM_ROLES.contains(&slug.as_str()) {
            tx.rollback().await?;
            return Ok(error_json(
                StatusCode::UNPROCESSABLE_ENTITY,
                "System role names are reserved.",
            ));
        }
        let clash: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM roles WHERE name = ? AND guard_name = 'web' AND id != ?",
        )
        .bind(&slug)
        .bind(role.id)
        .fetch_one(&mut *tx)
        .await?;
        if clash > 0 {
            tx.rollback().await?;
            return Ok(error_json(
                StatusCode::UNPROCESSABLE_ENTITY,
                "A role with this name already exists or is invalid.",
            ));
        }
        slug
    } else {
        role.name.clone()
    };

    let final_title = new_title.unwrap_or_else(|| role.title.clone());
    let final_desc = payload.description.or_else(|| role.description.clone());
    let final_active = payload.is_active.map(i8::from).unwrap_or(role.is_active);

    sqlx::query(
        "UPDATE roles SET name = ?, title = ?, description = ?, is_active = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(&final_name)
    .bind(&final_title)
    .bind(&final_desc)
    .bind(final_active)
    .bind(role.id)
    .execute(&mut *tx)
    .await?;

    if let Some(ref perms) = payload.permissions {
        sync_role_permissions_in_tx(&mut tx, role.id, perms).await?;
    }

    let after_perms: Vec<String> = sqlx::query_scalar(
        "SELECT p.name FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? ORDER BY p.name",
    )
    .bind(role.id)
    .fetch_all(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        Some(actor.id),
        "role.updated",
        Some(ROLE_MORPH),
        Some(role.id.to_string()),
        Some(before_snapshot),
        Some(json!({
            "name": final_name,
            "title": final_title,
            "description": final_desc,
            "is_fixed": role.is_fixed == 1,
            "is_active": final_active == 1,
            "permissions": after_perms,
        })),
        "success",
        &req_id,
    )
    .await?;
    tx.commit().await?;

    let updated: RoleRow = sqlx::query_as(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active FROM roles WHERE id = ?",
    )
    .bind(role.id)
    .fetch_one(&state.pool)
    .await?;

    Ok(
        Json(json!({ "data": serialize_role(&state.pool, &updated, &catalog).await? }))
            .into_response(),
    )
}

async fn delete_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(role_id): Path<u64>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.roles.delete")).await?;
    let role: Option<RoleRow> = sqlx::query_as(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active \
         FROM roles WHERE id = ? AND guard_name = 'web' AND is_admin_role = 1 LIMIT 1",
    )
    .bind(role_id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(role) = role else {
        return Err(ApiError::NotFound);
    };
    if role.is_fixed == 1 {
        return Err(ApiError::Forbidden);
    }

    let assigned_count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM model_has_roles WHERE role_id = ?")
            .bind(role.id)
            .fetch_one(&state.pool)
            .await?;
    if assigned_count > 0 {
        return Ok(error_json(
            StatusCode::CONFLICT,
            "Remove this role from assigned staff before deleting it.",
        ));
    }

    let before_perms: Vec<String> = sqlx::query_scalar(
        "SELECT p.name FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? ORDER BY p.name",
    )
    .bind(role.id)
    .fetch_all(&state.pool)
    .await?;

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    record_audit(
        &mut tx,
        Some(actor.id),
        "role.deleted",
        Some(ROLE_MORPH),
        Some(role.id.to_string()),
        Some(json!({
            "name": role.name,
            "title": role.title,
            "description": role.description,
            "is_fixed": role.is_fixed == 1,
            "is_active": role.is_active == 1,
            "permissions": before_perms,
        })),
        None,
        "success",
        &req_id,
    )
    .await?;

    sqlx::query("DELETE FROM role_has_permissions WHERE role_id = ?")
        .bind(role.id)
        .execute(&mut *tx)
        .await?;
    sqlx::query("DELETE FROM roles WHERE id = ?")
        .bind(role.id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;

    Ok(Json(json!({ "message": "Role deleted." })).into_response())
}

#[derive(FromRow)]
struct StaffRow {
    id: u64,
    first_name: Option<String>,
    last_name: Option<String>,
    email: String,
    status: i8,
}

#[derive(FromRow)]
struct StaffRoleBadge {
    name: String,
    title: String,
    is_active: i8,
}

async fn serialize_staff(pool: &MySqlPool, staff: &StaffRow) -> Result<Value, ApiError> {
    let roles: Vec<StaffRoleBadge> = sqlx::query_as(
        "SELECT r.name, r.title, r.is_active \
         FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_admin_role = 1 \
         ORDER BY r.title",
    )
    .bind(staff.id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;

    let full_name = format!(
        "{} {}",
        staff.first_name.as_deref().unwrap_or(""),
        staff.last_name.as_deref().unwrap_or("")
    )
    .trim()
    .to_owned();

    let role_json: Vec<Value> = roles
        .into_iter()
        .map(|r| {
            json!({
                "name": r.name,
                "title": r.title,
                "active": r.is_active == 1,
            })
        })
        .collect();

    Ok(json!({
        "id": staff.id,
        "name": if full_name.is_empty() { staff.email.clone() } else { full_name },
        "email": staff.email,
        "active": staff.status == 1,
        "roles": role_json,
    }))
}

#[derive(Default, Deserialize)]
struct StaffFilters {
    search: Option<String>,
    status: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

async fn list_staff(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<StaffFilters>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.staff.view")).await?;
    let (page, per_page, offset) = pagination_bounds(filters.page, filters.per_page, 25);

    let base_where = "FROM users u WHERE u.deleted_at IS NULL AND EXISTS (\
        SELECT 1 FROM model_has_roles mr JOIN roles r ON r.id = mr.role_id \
        WHERE mr.model_id = u.id AND mr.model_type = ? AND r.is_admin_role = 1)";

    let mut count_qb: QueryBuilder<MySql> = QueryBuilder::new("SELECT COUNT(*) ");
    count_qb.push(base_where).push_bind(USER_MORPH);

    let mut data_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT u.id, u.first_name, u.last_name, u.email, u.status ");
    data_qb.push(base_where).push_bind(USER_MORPH);

    if let Some(search) = filters
        .search
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
    {
        let pattern = format!("%{search}%");
        count_qb
            .push(" AND (u.email LIKE ")
            .push_bind(pattern.clone())
            .push(" OR u.first_name LIKE ")
            .push_bind(pattern.clone())
            .push(" OR u.last_name LIKE ")
            .push_bind(pattern.clone())
            .push(")");
        data_qb
            .push(" AND (u.email LIKE ")
            .push_bind(pattern.clone())
            .push(" OR u.first_name LIKE ")
            .push_bind(pattern.clone())
            .push(" OR u.last_name LIKE ")
            .push_bind(pattern)
            .push(")");
    }

    if let Some(status_raw) = filters.status.as_deref() {
        let active_flag = i8::from(status_raw == "1" || status_raw.eq_ignore_ascii_case("true"));
        count_qb.push(" AND u.status = ").push_bind(active_flag);
        data_qb.push(" AND u.status = ").push_bind(active_flag);
    }

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    data_qb
        .push(" ORDER BY u.first_name ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<StaffRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let mut items = Vec::with_capacity(rows.len());
    for row in &rows {
        items.push(serialize_staff(&state.pool, row).await?);
    }

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(Json(json!({
        "data": items,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
    .into_response())
}

#[derive(Deserialize)]
struct InviteStaffPayload {
    email: Option<String>,
    role_names: Option<Vec<String>>,
    current_password: Option<String>,
}

fn masked_email(email: &str) -> String {
    let (local, domain) = email.split_once('@').unwrap_or((email, ""));
    let prefix: String = local.chars().take(1).collect();
    format!("{prefix}***@{domain}")
}

async fn invite_staff(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<InviteStaffPayload>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.staff.invite")).await?;
    let email = payload.email.as_deref().unwrap_or("").trim().to_lowercase();
    let role_names = payload.role_names.unwrap_or_default();

    if email.is_empty() || !email.contains('@') || email.len() > 191 {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The email field must be a valid email address.",
        ));
    }
    if role_names.is_empty() || role_names.len() > 10 {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Between 1 and 10 roles must be selected.",
        ));
    }
    let unique_names: BTreeSet<&String> = role_names.iter().collect();
    if unique_names.len() != role_names.len() {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Duplicate roles are not allowed.",
        ));
    }

    let existing: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL",
    )
    .bind(&email)
    .fetch_one(&state.pool)
    .await?;
    if existing > 0 {
        return Ok(error_json(
            StatusCode::CONFLICT,
            "This email already has an account.",
        ));
    }

    let placeholders = vec!["?"; role_names.len()].join(", ");
    let q = format!(
        "SELECT id, name FROM roles WHERE guard_name = 'web' AND is_admin_role = 1 AND is_active = 1 AND name IN ({placeholders})"
    );
    let mut rq = sqlx::query_as::<_, (u64, String)>(&q);
    for r in &role_names {
        rq = rq.bind(r);
    }
    let roles = rq.fetch_all(&state.pool).await?;
    if roles.len() != role_names.len() {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "One or more selected roles are unavailable.",
        ));
    }

    for (_, rname) in &roles {
        let perm = if rname == "super-admin" {
            "admin.roles.super_admin.assign"
        } else {
            "admin.roles.assign"
        };
        if !has_permission(&state.pool, actor.id, perm).await? {
            return Err(ApiError::Forbidden);
        }
    }

    if roles.iter().any(|(_, n)| n == "super-admin") {
        let actor_pw: String = sqlx::query_scalar("SELECT password FROM users WHERE id = ?")
            .bind(actor.id)
            .fetch_one(&state.pool)
            .await?;
        let provided = payload.current_password.as_deref().unwrap_or("");
        if provided.is_empty() || !verify_laravel_bcrypt(provided, &actor_pw) {
            return Ok(error_json(
                StatusCode::FORBIDDEN,
                "Re-enter your password to invite a Super Admin.",
            ));
        }
    }

    let token: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(64)
        .map(char::from)
        .collect();
    let token_hash = hex::encode(Sha256::digest(token.as_bytes()));
    let expires_at = (Utc::now() + Duration::hours(48)).to_rfc3339();
    let stored_role_names: Vec<String> = roles.into_iter().map(|(_, n)| n).collect();
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    sqlx::query(
        "UPDATE admin_invitations SET revoked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE email = ? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(&email)
    .execute(&mut *tx)
    .await?;

    let res = sqlx::query(
        "INSERT INTO admin_invitations \
         (email, token_hash, role_names, invited_by, expires_at, created_at, updated_at) \
         VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 48 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&email)
    .bind(token_hash)
    .bind(json!(stored_role_names).to_string())
    .bind(actor.id)
    .execute(&mut *tx)
    .await?;
    let inv_id = res.last_insert_id();

    record_audit(
        &mut tx,
        Some(actor.id),
        "staff.invitation.created",
        Some(INVITATION_MORPH),
        Some(inv_id.to_string()),
        None,
        Some(json!({
            "email": masked_email(&email),
            "role_names": stored_role_names,
            "expires_at": expires_at,
        })),
        "success",
        &req_id,
    )
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "message": "Invitation sent.",
            "expires_at": expires_at,
        })),
    )
        .into_response())
}

async fn is_staff_user(pool: &MySqlPool, user_id: u64) -> Result<bool, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id \
         JOIN users u ON u.id = mr.model_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_admin_role = 1 AND u.deleted_at IS NULL",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_one(pool)
    .await?;
    Ok(count > 0)
}

#[derive(Deserialize)]
struct UpdateStaffRolesPayload {
    role_names: Option<Vec<String>>,
    current_password: Option<String>,
}

async fn update_staff_roles(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
    Json(payload): Json<UpdateStaffRolesPayload>,
) -> Result<Response, ApiError> {
    let actor =
        require_admin_permission(&state, &headers, Some("admin.staff.roles.update")).await?;
    if !is_staff_user(&state.pool, target_user_id).await? {
        return Err(ApiError::NotFound);
    }

    let Some(role_names) = payload.role_names else {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The role_names field is required.",
        ));
    };
    if role_names.len() > 20 {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Too many roles selected.",
        ));
    }
    let unique_names: BTreeSet<&String> = role_names.iter().collect();
    if unique_names.len() != role_names.len() {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Duplicate roles are not allowed.",
        ));
    }

    let desired_roles: Vec<(u64, String)> = if role_names.is_empty() {
        Vec::new()
    } else {
        let placeholders = vec!["?"; role_names.len()].join(", ");
        let q = format!(
            "SELECT id, name FROM roles WHERE guard_name = 'web' AND is_admin_role = 1 AND is_active = 1 AND name IN ({placeholders})"
        );
        let mut rq = sqlx::query_as::<_, (u64, String)>(&q);
        for r in &role_names {
            rq = rq.bind(r);
        }
        rq.fetch_all(&state.pool).await?
    };

    if desired_roles.len() != role_names.len() {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "One or more selected roles are unavailable.",
        ));
    }

    for (_, rname) in &desired_roles {
        let perm = if rname == "super-admin" {
            "admin.roles.super_admin.assign"
        } else {
            "admin.roles.assign"
        };
        if !has_permission(&state.pool, actor.id, perm).await? {
            return Err(ApiError::Forbidden);
        }
    }

    let current_names: Vec<String> = sqlx::query_scalar(
        "SELECT r.name FROM model_has_roles mr JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_admin_role = 1 AND r.is_active = 1",
    )
    .bind(target_user_id)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?;

    let desired_names: Vec<String> = desired_roles.iter().map(|(_, n)| n.clone()).collect();
    let had_super = current_names.iter().any(|n| n == "super-admin");
    let wants_super = desired_names.iter().any(|n| n == "super-admin");

    if had_super != wants_super {
        if !has_permission(&state.pool, actor.id, "admin.roles.super_admin.assign").await? {
            return Err(ApiError::Forbidden);
        }
        let actor_pw: String = sqlx::query_scalar("SELECT password FROM users WHERE id = ?")
            .bind(actor.id)
            .fetch_one(&state.pool)
            .await?;
        let provided = payload.current_password.as_deref().unwrap_or("");
        if provided.is_empty() || !verify_laravel_bcrypt(provided, &actor_pw) {
            return Ok(error_json(
                StatusCode::FORBIDDEN,
                "Re-enter your password to change Super Admin access.",
            ));
        }
        if actor.id == target_user_id {
            return Ok(error_json(
                StatusCode::UNPROCESSABLE_ENTITY,
                "A Super Admin cannot change their own Super Admin access.",
            ));
        }
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let locked: Option<u64> =
        sqlx::query_scalar("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL FOR UPDATE")
            .bind(target_user_id)
            .fetch_optional(&mut *tx)
            .await?;
    if locked.is_none() {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    }

    if had_super && !wants_super {
        let active_supers: Vec<u64> = sqlx::query_scalar(
            "SELECT u.id FROM users u \
             JOIN model_has_roles mr ON mr.model_id = u.id AND mr.model_type = ? \
             JOIN roles r ON r.id = mr.role_id \
             WHERE u.status = 1 AND u.is_banned = 0 AND u.deleted_at IS NULL \
               AND r.name = 'super-admin' AND r.is_active = 1 \
             FOR UPDATE",
        )
        .bind(USER_MORPH)
        .fetch_all(&mut *tx)
        .await?;
        if active_supers.len() <= 1 {
            tx.rollback().await?;
            return Ok(error_json(
                StatusCode::CONFLICT,
                "The final active Super Admin cannot be removed.",
            ));
        }
    }

    sqlx::query(
        "DELETE mr FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_admin_role = 1",
    )
    .bind(target_user_id)
    .bind(USER_MORPH)
    .execute(&mut *tx)
    .await?;

    for (rid, _) in &desired_roles {
        sqlx::query(
            "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)",
        )
        .bind(rid)
        .bind(USER_MORPH)
        .bind(target_user_id)
        .execute(&mut *tx)
        .await?;
    }

    record_audit(
        &mut tx,
        Some(actor.id),
        "staff.roles.updated",
        Some(USER_MORPH),
        Some(target_user_id.to_string()),
        Some(json!({ "role_names": current_names })),
        Some(json!({ "role_names": desired_names })),
        "success",
        &req_id,
    )
    .await?;
    tx.commit().await?;

    let updated: StaffRow =
        sqlx::query_as("SELECT id, first_name, last_name, email, status FROM users WHERE id = ?")
            .bind(target_user_id)
            .fetch_one(&state.pool)
            .await?;

    Ok(Json(json!({ "data": serialize_staff(&state.pool, &updated).await? })).into_response())
}

#[derive(Deserialize)]
struct UpdateStaffStatusPayload {
    active: Option<bool>,
}

async fn update_staff_status(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
    Json(payload): Json<UpdateStaffStatusPayload>,
) -> Result<Response, ApiError> {
    let actor =
        require_admin_permission(&state, &headers, Some("admin.staff.status.update")).await?;
    let Some(active) = payload.active else {
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The active field is required.",
        ));
    };

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let target: Option<StaffRow> = sqlx::query_as(
        "SELECT id, first_name, last_name, email, status FROM users WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(target_user_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(target) = target else {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    };

    if !is_staff_user(&state.pool, target.id).await? {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    }
    if actor.id == target.id {
        tx.rollback().await?;
        return Ok(error_json(
            StatusCode::UNPROCESSABLE_ENTITY,
            "You cannot deactivate your own staff account.",
        ));
    }

    let was_active = target.status == 1;
    let is_super: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_roles mr JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.name = 'super-admin' AND r.is_admin_role = 1 AND r.is_active = 1",
    )
    .bind(target.id)
    .bind(USER_MORPH)
    .fetch_one(&mut *tx)
    .await?;

    if was_active && !active && is_super > 0 {
        let active_supers: Vec<u64> = sqlx::query_scalar(
            "SELECT u.id FROM users u \
             JOIN model_has_roles mr ON mr.model_id = u.id AND mr.model_type = ? \
             JOIN roles r ON r.id = mr.role_id \
             WHERE u.status = 1 AND u.is_banned = 0 AND u.deleted_at IS NULL \
               AND r.name = 'super-admin' AND r.is_active = 1 \
             FOR UPDATE",
        )
        .bind(USER_MORPH)
        .fetch_all(&mut *tx)
        .await?;
        if active_supers.len() <= 1 {
            tx.rollback().await?;
            return Ok(error_json(
                StatusCode::CONFLICT,
                "The final active Super Admin cannot be deactivated.",
            ));
        }
    }

    let new_status = i8::from(active);
    sqlx::query("UPDATE users SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(new_status)
        .bind(target.id)
        .execute(&mut *tx)
        .await?;

    if !active {
        sqlx::query(
            "DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?",
        )
        .bind(target.id)
        .bind(USER_MORPH)
        .execute(&mut *tx)
        .await?;
    }

    record_audit(
        &mut tx,
        Some(actor.id),
        "staff.status.updated",
        Some(USER_MORPH),
        Some(target.id.to_string()),
        Some(json!({ "active": was_active })),
        Some(json!({ "active": active })),
        "success",
        &req_id,
    )
    .await?;
    tx.commit().await?;

    let updated: StaffRow =
        sqlx::query_as("SELECT id, first_name, last_name, email, status FROM users WHERE id = ?")
            .bind(target.id)
            .fetch_one(&state.pool)
            .await?;

    Ok(Json(json!({ "data": serialize_staff(&state.pool, &updated).await? })).into_response())
}

async fn revoke_staff_sessions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
) -> Result<Response, ApiError> {
    let actor =
        require_admin_permission(&state, &headers, Some("admin.staff.sessions.revoke")).await?;
    if !is_staff_user(&state.pool, target_user_id).await? {
        return Err(ApiError::NotFound);
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let token_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?",
    )
    .bind(target_user_id)
    .bind(USER_MORPH)
    .fetch_one(&mut *tx)
    .await?;

    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?")
        .bind(target_user_id)
        .bind(USER_MORPH)
        .execute(&mut *tx)
        .await?;

    record_audit(
        &mut tx,
        Some(actor.id),
        "staff.sessions.revoked",
        Some(USER_MORPH),
        Some(target_user_id.to_string()),
        Some(json!({ "active_token_count": token_count })),
        Some(json!({ "active_token_count": 0 })),
        "success",
        &req_id,
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "message": "Staff sessions revoked." })).into_response())
}

async fn staff_effective_permissions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.staff.view")).await?;
    if !is_staff_user(&state.pool, target_user_id).await? {
        return Err(ApiError::NotFound);
    }

    let direct_names: HashSet<String> = sqlx::query_scalar(
        "SELECT p.name FROM model_has_permissions mp \
         JOIN permissions p ON p.id = mp.permission_id \
         WHERE mp.model_id = ? AND mp.model_type = ? AND p.guard_name = 'web'",
    )
    .bind(target_user_id)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?
    .into_iter()
    .collect();

    let all_names: Vec<String> = sqlx::query_scalar(
        "SELECT DISTINCT p.name FROM permissions p \
         WHERE p.guard_name = 'web' AND ( \
           EXISTS (SELECT 1 FROM model_has_permissions mp WHERE mp.permission_id = p.id AND mp.model_id = ? AND mp.model_type = ?) \
           OR EXISTS ( \
             SELECT 1 FROM role_has_permissions rp \
             JOIN roles r ON r.id = rp.role_id AND r.is_active = 1 AND r.is_admin_role = 1 \
             JOIN model_has_roles mr ON mr.role_id = r.id AND mr.model_id = ? AND mr.model_type = ? \
             WHERE rp.permission_id = p.id \
           ) \
         ) ORDER BY p.name",
    )
    .bind(target_user_id)
    .bind(USER_MORPH)
    .bind(target_user_id)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?;

    let catalog = permission_catalog();
    let data: Vec<Value> = all_names
        .into_iter()
        .map(|name| {
            let desc = catalog
                .get(&name)
                .cloned()
                .unwrap_or_else(|| "Legacy permission".to_owned());
            let direct = direct_names.contains(&name);
            json!({
                "name": name,
                "description": desc,
                "direct": direct,
            })
        })
        .collect();

    Ok(Json(json!({ "data": data })).into_response())
}
