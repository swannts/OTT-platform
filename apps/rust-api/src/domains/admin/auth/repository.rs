use sqlx::MySqlPool;

use crate::ApiError;

use super::models::{DashboardCounts, PermissionRoleRow, TokenIdentity, USER_MORPH};

pub async fn find_token_identity(
    pool: &MySqlPool,
    token_id: u64,
    digest: &str,
) -> Result<Option<TokenIdentity>, ApiError> {
    let row = sqlx::query_as(
        "SELECT t.id AS token_id, u.id, u.first_name, u.last_name, u.email \
         FROM personal_access_tokens t JOIN users u ON u.id = t.tokenable_id \
         WHERE t.id = ? AND t.token = ? AND t.tokenable_type = ? \
         AND (t.expires_at IS NULL OR t.expires_at > UTC_TIMESTAMP()) \
         AND u.status = 1 AND u.is_banned = 0 AND u.deleted_at IS NULL LIMIT 1",
    )
    .bind(token_id)
    .bind(digest)
    .bind(USER_MORPH)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn touch_token_last_used(pool: &MySqlPool, token_id: u64) -> Result<(), ApiError> {
    sqlx::query("UPDATE personal_access_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(token_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn has_direct_permission(
    pool: &MySqlPool,
    user_id: u64,
    name: &str,
) -> Result<bool, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_permissions mp \
         JOIN permissions p ON p.id = mp.permission_id \
         WHERE mp.model_id = ? AND mp.model_type = ? AND p.name = ? AND p.guard_name = 'web'",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .bind(name)
    .fetch_one(pool)
    .await?;
    Ok(count > 0)
}

pub async fn has_role_permission(
    pool: &MySqlPool,
    user_id: u64,
    name: &str,
) -> Result<bool, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id AND r.is_active = 1 \
         JOIN role_has_permissions rp ON rp.role_id = r.id \
         JOIN permissions p ON p.id = rp.permission_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND p.name = ? AND p.guard_name = 'web'",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .bind(name)
    .fetch_one(pool)
    .await?;
    Ok(count > 0)
}

pub async fn fetch_admin_role_names(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<String>, ApiError> {
    let roles = sqlx::query_scalar(
        "SELECT r.name FROM model_has_roles mr JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_active = 1 AND r.is_admin_role = 1 ORDER BY r.id",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;
    Ok(roles)
}

pub async fn fetch_admin_permission_names(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<String>, ApiError> {
    let permissions = sqlx::query_scalar(
        "SELECT DISTINCT p.name FROM permissions p \
         WHERE EXISTS (SELECT 1 FROM model_has_permissions mp WHERE mp.permission_id = p.id AND mp.model_id = ? AND mp.model_type = ?) \
         OR EXISTS (SELECT 1 FROM role_has_permissions rp JOIN roles r ON r.id = rp.role_id AND r.is_active = 1 AND r.is_admin_role = 1 \
         JOIN model_has_roles mr ON mr.role_id = r.id AND mr.model_id = ? AND mr.model_type = ? WHERE rp.permission_id = p.id) ORDER BY p.name",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;
    Ok(permissions)
}

pub async fn delete_token(pool: &MySqlPool, token_id: u64) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
        .bind(token_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn fetch_dashboard_counts(pool: &MySqlPool) -> Result<DashboardCounts, ApiError> {
    let row = sqlx::query_as(
        "SELECT \
         (SELECT COUNT(*) FROM users WHERE user_type = 'user' AND deleted_at IS NULL) AS viewers, \
         (SELECT COUNT(*) FROM users WHERE user_type = 'user' AND is_subscribe = 1 AND deleted_at IS NULL) AS subscribers, \
         (SELECT COUNT(*) FROM entertainments WHERE status = 1 AND type = 'movie' AND deleted_at IS NULL) AS movies, \
         (SELECT COUNT(*) FROM entertainments WHERE status = 1 AND type = 'tvshow' AND deleted_at IS NULL) AS series, \
         (SELECT COUNT(*) FROM videos WHERE status = 1 AND deleted_at IS NULL) AS videos, \
         (SELECT COUNT(*) FROM live_tv_channel WHERE status = 1 AND deleted_at IS NULL) AS liveChannels",
    )
    .fetch_one(pool)
    .await?;
    Ok(row)
}

pub async fn fetch_permission_roles(pool: &MySqlPool) -> Result<Vec<PermissionRoleRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT p.name AS permission_name, r.id AS role_id, r.name AS role_name, r.title AS role_title \
         FROM permissions p LEFT JOIN role_has_permissions rp ON rp.permission_id = p.id \
         LEFT JOIN roles r ON r.id = rp.role_id AND r.guard_name = 'web' AND r.is_admin_role = 1 \
         WHERE p.guard_name = 'web' ORDER BY p.name, r.title",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}
