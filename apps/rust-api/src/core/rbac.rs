use axum::http::HeaderMap;
use sqlx::MySqlPool;

use crate::{
    core::auth::{authenticate, AuthUser, USER_MORPH},
    ApiError, AppState,
};

pub async fn has_permission(pool: &MySqlPool, user_id: u64, name: &str) -> Result<bool, ApiError> {
    let direct: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_permissions mp \
         JOIN permissions p ON p.id = mp.permission_id \
         WHERE mp.model_id = ? AND mp.model_type = ? AND p.name = ? AND p.guard_name = 'web'",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .bind(name)
    .fetch_one(pool)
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
    .fetch_one(pool)
    .await?;
    Ok(via_role > 0)
}

pub async fn require_admin_permission(
    state: &AppState,
    headers: &HeaderMap,
    permission: Option<&str>,
) -> Result<AuthUser, ApiError> {
    let user = authenticate(state, headers).await?;
    if !has_permission(&state.pool, user.id, "admin.access").await? {
        return Err(ApiError::Forbidden);
    }
    if let Some(perm) = permission {
        if !has_permission(&state.pool, user.id, perm).await? {
            return Err(ApiError::Forbidden);
        }
    }
    Ok(user)
}
