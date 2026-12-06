use serde_json::Value;
use sqlx::{MySql, MySqlPool, QueryBuilder, Transaction};

use crate::{shared::USER_MORPH, ApiError};

use super::models::{
    AdminLoginUser, AuditRow, InvitationRow, RoleListFilters, RoleRow, StaffFilters, StaffMember,
    StaffRoleBadge, StaffRow, ROLE_MORPH,
};

#[allow(clippy::too_many_arguments)]
pub async fn record_audit(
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

pub async fn find_user_for_login_tx(
    tx: &mut Transaction<'_, MySql>,
    email: &str,
) -> Result<Option<AdminLoginUser>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, first_name, last_name, email, password, status, is_banned \
         FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(email)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn insert_admin_token_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    digest: &str,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO personal_access_tokens \
         (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at) \
         VALUES (?, ?, 'ott-admin-ui', ?, '[\"admin\"]', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 8 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .bind(digest)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn fetch_active_admin_role_names(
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

pub async fn fetch_effective_permission_names(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<String>, ApiError> {
    let permissions = sqlx::query_scalar(
        "SELECT DISTINCT p.name FROM permissions p \
         WHERE EXISTS (SELECT 1 FROM model_has_permissions mp WHERE mp.permission_id = p.id AND mp.model_id = ? AND mp.model_type = ?) \
         OR EXISTS (SELECT 1 FROM role_has_permissions rp JOIN roles r ON r.id = rp.role_id AND r.is_active = 1 AND r.is_admin_role = 1 \
         JOIN model_has_roles mr ON mr.role_id = r.id AND mr.model_id = ? AND mr.model_type = ? WHERE rp.permission_id = p.id) \
         ORDER BY p.name",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;
    Ok(permissions)
}

pub async fn find_pending_invitation_tx(
    tx: &mut Transaction<'_, MySql>,
    token_hash: &str,
) -> Result<Option<InvitationRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, email, role_names, expires_at, accepted_at, revoked_at \
         FROM admin_invitations \
         WHERE token_hash = ? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() \
         LIMIT 1 FOR UPDATE",
    )
    .bind(token_hash)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn count_users_by_email_tx(
    tx: &mut Transaction<'_, MySql>,
    email_lower: &str,
) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL",
    )
    .bind(email_lower)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

pub async fn count_users_by_email(pool: &MySqlPool, email_lower: &str) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL",
    )
    .bind(email_lower)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn fetch_active_admin_roles_by_names_tx(
    tx: &mut Transaction<'_, MySql>,
    role_names: &[String],
) -> Result<Vec<(u64, String)>, ApiError> {
    let placeholders = vec!["?"; role_names.len()].join(", ");
    let role_query = format!(
        "SELECT id, name FROM roles WHERE guard_name = 'web' AND is_admin_role = 1 AND is_active = 1 AND name IN ({placeholders}) FOR UPDATE"
    );
    let mut rq = sqlx::query_as::<_, (u64, String)>(&role_query);
    for r in role_names {
        rq = rq.bind(r);
    }
    Ok(rq.fetch_all(&mut **tx).await?)
}

pub async fn fetch_active_admin_roles_by_names(
    pool: &MySqlPool,
    role_names: &[String],
) -> Result<Vec<(u64, String)>, ApiError> {
    let placeholders = vec!["?"; role_names.len()].join(", ");
    let q = format!(
        "SELECT id, name FROM roles WHERE guard_name = 'web' AND is_admin_role = 1 AND is_active = 1 AND name IN ({placeholders})"
    );
    let mut rq = sqlx::query_as::<_, (u64, String)>(&q);
    for r in role_names {
        rq = rq.bind(r);
    }
    Ok(rq.fetch_all(pool).await?)
}

pub async fn insert_admin_user_tx(
    tx: &mut Transaction<'_, MySql>,
    first_name: &str,
    last_name: Option<&str>,
    email: &str,
    password_hash: &str,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO users \
         (first_name, last_name, username, email, password, user_type, status, is_banned, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'admin', 1, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(first_name)
    .bind(last_name)
    .bind(email)
    .bind(email)
    .bind(password_hash)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn assign_role_to_user_tx(
    tx: &mut Transaction<'_, MySql>,
    role_id: u64,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)",
    )
    .bind(role_id)
    .bind(USER_MORPH)
    .bind(user_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn mark_invitation_accepted_tx(
    tx: &mut Transaction<'_, MySql>,
    invitation_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE admin_invitations SET accepted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(invitation_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn count_role_staff(pool: &MySqlPool, role_id: u64) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_roles WHERE role_id = ? AND model_type = ?",
    )
    .bind(role_id)
    .bind(USER_MORPH)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn fetch_role_permission_names(
    pool: &MySqlPool,
    role_id: u64,
) -> Result<Vec<String>, ApiError> {
    let names = sqlx::query_scalar(
        "SELECT p.name FROM role_has_permissions rp \
         JOIN permissions p ON p.id = rp.permission_id \
         WHERE rp.role_id = ? ORDER BY p.name",
    )
    .bind(role_id)
    .fetch_all(pool)
    .await?;
    Ok(names)
}

pub async fn fetch_role_permission_names_tx(
    tx: &mut Transaction<'_, MySql>,
    role_id: u64,
) -> Result<Vec<String>, ApiError> {
    let names = sqlx::query_scalar(
        "SELECT p.name FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? ORDER BY p.name",
    )
    .bind(role_id)
    .fetch_all(&mut **tx)
    .await?;
    Ok(names)
}

pub async fn list_roles_paginated(
    pool: &MySqlPool,
    filters: &RoleListFilters,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<RoleRow>), ApiError> {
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

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    data_qb
        .push(" ORDER BY title ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let roles: Vec<RoleRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, roles))
}

pub async fn sync_role_permissions_in_tx(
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

pub async fn count_role_by_name(pool: &MySqlPool, name: &str) -> Result<i64, ApiError> {
    let count =
        sqlx::query_scalar("SELECT COUNT(*) FROM roles WHERE name = ? AND guard_name = 'web'")
            .bind(name)
            .fetch_one(pool)
            .await?;
    Ok(count)
}

pub async fn count_role_name_clash_tx(
    tx: &mut Transaction<'_, MySql>,
    name: &str,
    exclude_role_id: u64,
) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM roles WHERE name = ? AND guard_name = 'web' AND id != ?",
    )
    .bind(name)
    .bind(exclude_role_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

pub async fn insert_role_tx(
    tx: &mut Transaction<'_, MySql>,
    name: &str,
    title: &str,
    description: Option<&str>,
    is_active: i8,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO roles \
         (name, title, description, guard_name, is_fixed, is_admin_role, is_active, created_at, updated_at) \
         VALUES (?, ?, ?, 'web', 0, 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(name)
    .bind(title)
    .bind(description)
    .bind(is_active)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn fetch_role_by_id(pool: &MySqlPool, role_id: u64) -> Result<RoleRow, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active FROM roles WHERE id = ?",
    )
    .bind(role_id)
    .fetch_one(pool)
    .await?;
    Ok(row)
}

pub async fn find_admin_role_by_id(
    pool: &MySqlPool,
    role_id: u64,
) -> Result<Option<RoleRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, name, title, description, is_fixed, is_admin_role, is_active \
         FROM roles WHERE id = ? AND guard_name = 'web' AND is_admin_role = 1 LIMIT 1",
    )
    .bind(role_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn fetch_role_staff_members(
    pool: &MySqlPool,
    role_id: u64,
) -> Result<Vec<StaffMember>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.status \
         FROM model_has_roles mr \
         JOIN users u ON u.id = mr.model_id \
         WHERE mr.role_id = ? AND mr.model_type = ? AND u.deleted_at IS NULL \
         LIMIT 100",
    )
    .bind(role_id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_role_audit_history(
    pool: &MySqlPool,
    role_id: u64,
) -> Result<Vec<AuditRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, actor_id, action, resource_type, resource_id, request_id, \
                before_values, after_values, outcome, created_at \
         FROM admin_audit_logs \
         WHERE resource_type = ? AND resource_id = ? \
         ORDER BY created_at DESC LIMIT 25",
    )
    .bind(ROLE_MORPH)
    .bind(role_id.to_string())
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn update_role_tx(
    tx: &mut Transaction<'_, MySql>,
    role_id: u64,
    name: &str,
    title: &str,
    description: Option<&str>,
    is_active: i8,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE roles SET name = ?, title = ?, description = ?, is_active = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(name)
    .bind(title)
    .bind(description)
    .bind(is_active)
    .bind(role_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn count_role_assignments(pool: &MySqlPool, role_id: u64) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar("SELECT COUNT(*) FROM model_has_roles WHERE role_id = ?")
        .bind(role_id)
        .fetch_one(pool)
        .await?;
    Ok(count)
}

pub async fn delete_role_tx(tx: &mut Transaction<'_, MySql>, role_id: u64) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM role_has_permissions WHERE role_id = ?")
        .bind(role_id)
        .execute(&mut **tx)
        .await?;
    sqlx::query("DELETE FROM roles WHERE id = ?")
        .bind(role_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn fetch_staff_role_badges(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<StaffRoleBadge>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT r.name, r.title, r.is_active \
         FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_admin_role = 1 \
         ORDER BY r.title",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn list_staff_paginated(
    pool: &MySqlPool,
    filters: &StaffFilters,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<StaffRow>), ApiError> {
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

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    data_qb
        .push(" ORDER BY u.first_name ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<StaffRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn fetch_user_password(pool: &MySqlPool, user_id: u64) -> Result<String, ApiError> {
    let pw = sqlx::query_scalar("SELECT password FROM users WHERE id = ?")
        .bind(user_id)
        .fetch_one(pool)
        .await?;
    Ok(pw)
}

pub async fn revoke_pending_invitations_tx(
    tx: &mut Transaction<'_, MySql>,
    email: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE admin_invitations SET revoked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE email = ? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(email)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_invitation_tx(
    tx: &mut Transaction<'_, MySql>,
    email: &str,
    token_hash: &str,
    role_names_json: &str,
    invited_by: u64,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO admin_invitations \
         (email, token_hash, role_names, invited_by, expires_at, created_at, updated_at) \
         VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 48 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(email)
    .bind(token_hash)
    .bind(role_names_json)
    .bind(invited_by)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn is_staff_user(pool: &MySqlPool, user_id: u64) -> Result<bool, ApiError> {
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

pub async fn lock_user_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<Option<u64>, ApiError> {
    let id =
        sqlx::query_scalar("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL FOR UPDATE")
            .bind(user_id)
            .fetch_optional(&mut **tx)
            .await?;
    Ok(id)
}

pub async fn lock_staff_row_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<Option<StaffRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, first_name, last_name, email, status FROM users WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn fetch_staff_row(pool: &MySqlPool, user_id: u64) -> Result<StaffRow, ApiError> {
    let row =
        sqlx::query_as("SELECT id, first_name, last_name, email, status FROM users WHERE id = ?")
            .bind(user_id)
            .fetch_one(pool)
            .await?;
    Ok(row)
}

pub async fn fetch_active_super_admin_ids_tx(
    tx: &mut Transaction<'_, MySql>,
) -> Result<Vec<u64>, ApiError> {
    let ids = sqlx::query_scalar(
        "SELECT u.id FROM users u \
         JOIN model_has_roles mr ON mr.model_id = u.id AND mr.model_type = ? \
         JOIN roles r ON r.id = mr.role_id \
         WHERE u.status = 1 AND u.is_banned = 0 AND u.deleted_at IS NULL \
           AND r.name = 'super-admin' AND r.is_active = 1 \
         FOR UPDATE",
    )
    .bind(USER_MORPH)
    .fetch_all(&mut **tx)
    .await?;
    Ok(ids)
}

pub async fn delete_admin_roles_for_user_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "DELETE mr FROM model_has_roles mr \
         JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.is_admin_role = 1",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn user_has_active_super_admin_role_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<bool, ApiError> {
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM model_has_roles mr JOIN roles r ON r.id = mr.role_id \
         WHERE mr.model_id = ? AND mr.model_type = ? AND r.name = 'super-admin' AND r.is_admin_role = 1 AND r.is_active = 1",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count > 0)
}

pub async fn update_user_status_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    status: i8,
) -> Result<(), ApiError> {
    sqlx::query("UPDATE users SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(status)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn count_user_tokens_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_one(&mut **tx)
    .await?;
    Ok(count)
}

pub async fn delete_user_tokens_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND tokenable_type = ?")
        .bind(user_id)
        .bind(USER_MORPH)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn fetch_direct_permission_names(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<String>, ApiError> {
    let names = sqlx::query_scalar(
        "SELECT p.name FROM model_has_permissions mp \
         JOIN permissions p ON p.id = mp.permission_id \
         WHERE mp.model_id = ? AND mp.model_type = ? AND p.guard_name = 'web'",
    )
    .bind(user_id)
    .bind(USER_MORPH)
    .fetch_all(pool)
    .await?;
    Ok(names)
}
