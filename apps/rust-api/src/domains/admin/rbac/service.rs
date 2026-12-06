use std::collections::{BTreeSet, HashMap, HashSet};

use chrono::{Duration, Utc};
use rand::{distributions::Alphanumeric, Rng};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::MySqlPool;

use crate::{
    shared::{
        has_permission, hash_laravel_bcrypt, pagination_bounds, verify_laravel_bcrypt, USER_MORPH,
    },
    ApiError,
};

use super::{
    models::{
        AcceptInvitationPayload, AdminLoginPayload, InviteStaffPayload, RbacOutcome,
        RoleListFilters, RoleRow, RoleUpsertPayload, StaffFilters, StaffRow,
        UpdateStaffRolesPayload, UpdateStaffStatusPayload, INVITATION_MORPH, RESERVED_SYSTEM_ROLES,
        ROLE_MORPH,
    },
    repository,
};

fn permission_catalog() -> HashMap<String, String> {
    serde_json::from_str(include_str!(
        "../../../../resources/admin_permission_catalog.json"
    ))
    .expect("permission catalog generated from RbacRegistry")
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

fn masked_email(email: &str) -> String {
    let (local, domain) = email.split_once('@').unwrap_or((email, ""));
    let prefix: String = local.chars().take(1).collect();
    format!("{prefix}***@{domain}")
}

pub async fn admin_login(
    pool: &MySqlPool,
    payload: AdminLoginPayload,
) -> Result<RbacOutcome, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim();
    let password = payload.password.as_deref().unwrap_or("");
    if email.is_empty() || password.is_empty() || email.len() > 255 || password.len() > 255 {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The email and password fields are required.",
        });
    }

    let mut tx = pool.begin().await?;
    let user = repository::find_user_for_login_tx(&mut tx, email).await?;

    let Some(user) = user else {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The provided credentials are invalid.",
        });
    };

    if user.status != 1 || user.is_banned == 1 || !verify_laravel_bcrypt(password, &user.password) {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The provided credentials are invalid.",
        });
    }

    if !has_permission(pool, user.id, "admin.access").await? {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The provided credentials are invalid.",
        });
    }

    let plain: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(40)
        .map(char::from)
        .collect();
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let token_id = repository::insert_admin_token_tx(&mut tx, user.id, &digest).await?;
    let token = format!("{token_id}|{plain}");
    tx.commit().await?;

    let roles = repository::fetch_active_admin_role_names(pool, user.id).await?;
    let permissions = repository::fetch_effective_permission_names(pool, user.id).await?;

    let name = format!(
        "{} {}",
        user.first_name.as_deref().unwrap_or(""),
        user.last_name.as_deref().unwrap_or("")
    )
    .trim()
    .to_owned();

    Ok(RbacOutcome::Ok(json!({
        "token": token,
        "user": {
            "id": user.id,
            "name": if name.is_empty() { user.email.clone() } else { name },
            "email": user.email,
            "role": roles.first(),
            "roles": roles,
            "permissions": permissions,
        }
    })))
}

pub async fn accept_invitation(
    pool: &MySqlPool,
    req_id: &str,
    payload: AcceptInvitationPayload,
) -> Result<RbacOutcome, ApiError> {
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
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "Invalid invitation acceptance payload.",
        });
    }

    let token_hash = hex::encode(Sha256::digest(token.as_bytes()));
    let password_hash = hash_laravel_bcrypt(password)?;

    let mut tx = pool.begin().await?;
    let invitation = repository::find_pending_invitation_tx(&mut tx, &token_hash).await?;

    let Some(inv) = invitation else {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "This invitation is invalid or expired.",
        });
    };

    if inv.accepted_at.is_some()
        || inv.revoked_at.is_some()
        || inv.expires_at <= Utc::now().naive_utc()
    {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "This invitation is invalid or expired.",
        });
    }

    let existing_email =
        repository::count_users_by_email_tx(&mut tx, &inv.email.to_lowercase()).await?;
    if existing_email > 0 {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 409,
            message: "This email already has an account.",
        });
    }

    let role_names: Vec<String> =
        serde_json::from_value(inv.role_names.clone()).unwrap_or_default();
    if role_names.is_empty() {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "A role in this invitation is no longer available. Request a new invitation.",
        });
    }

    let found_roles =
        repository::fetch_active_admin_roles_by_names_tx(&mut tx, &role_names).await?;
    if found_roles.len() != role_names.len() {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "A role in this invitation is no longer available. Request a new invitation.",
        });
    }

    let user_id = repository::insert_admin_user_tx(
        &mut tx,
        first_name,
        payload.last_name.as_deref(),
        &inv.email,
        &password_hash,
    )
    .await?;

    for (role_id, _) in &found_roles {
        repository::assign_role_to_user_tx(&mut tx, *role_id, user_id).await?;
    }

    repository::mark_invitation_accepted_tx(&mut tx, inv.id).await?;

    let accepted_names: Vec<String> = found_roles.into_iter().map(|(_, n)| n).collect();
    repository::record_audit(
        &mut tx,
        Some(user_id),
        "staff.invitation.accepted",
        Some(USER_MORPH),
        Some(user_id.to_string()),
        None,
        Some(json!({ "role_names": accepted_names })),
        "success",
        req_id,
    )
    .await?;

    tx.commit().await?;

    Ok(RbacOutcome::Created(json!({
        "message": "Invitation accepted. You can now sign in.",
        "user_id": user_id,
    })))
}

async fn serialize_role(
    pool: &MySqlPool,
    role: &RoleRow,
    catalog: &HashMap<String, String>,
) -> Result<Value, ApiError> {
    let staff_count = repository::count_role_staff(pool, role.id).await?;
    let perm_names = repository::fetch_role_permission_names(pool, role.id).await?;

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

pub async fn list_roles(pool: &MySqlPool, filters: RoleListFilters) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(filters.page, filters.per_page, 25);
    let (total, roles) = repository::list_roles_paginated(pool, &filters, per_page, offset).await?;
    let catalog = permission_catalog();
    let mut items = Vec::with_capacity(roles.len());
    for role in &roles {
        items.push(serialize_role(pool, role, &catalog).await?);
    }

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": items,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

async fn validate_role_permissions(
    pool: &MySqlPool,
    actor_id: u64,
    names: &[String],
    catalog: &HashMap<String, String>,
) -> Result<Option<RbacOutcome>, ApiError> {
    if !has_permission(pool, actor_id, "admin.permissions.manage").await? {
        return Err(ApiError::Forbidden);
    }
    if names.len() > 100 {
        return Ok(Some(RbacOutcome::MessageError {
            status: 422,
            message: "Too many permissions selected.",
        }));
    }
    let mut seen = HashSet::new();
    for name in names {
        if !seen.insert(name) {
            return Ok(Some(RbacOutcome::MessageError {
                status: 422,
                message: "Duplicate permissions are not allowed.",
            }));
        }
        if !catalog.contains_key(name) {
            return Ok(Some(RbacOutcome::MessageError {
                status: 422,
                message: "The permission list contains unrecognized permissions.",
            }));
        }
    }
    Ok(None)
}

pub async fn create_role(
    pool: &MySqlPool,
    actor_id: u64,
    req_id: &str,
    payload: RoleUpsertPayload,
) -> Result<RbacOutcome, ApiError> {
    let title = payload.title.as_deref().unwrap_or("").trim();
    if title.len() < 2 || title.len() > 191 {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The title field must be between 2 and 191 characters.",
        });
    }

    let catalog = permission_catalog();
    let perm_names = payload.permissions.clone().unwrap_or_default();
    if payload.permissions.is_some() {
        if let Some(err_outcome) =
            validate_role_permissions(pool, actor_id, &perm_names, &catalog).await?
        {
            return Ok(err_outcome);
        }
    }

    let name = slugify_underscore(title);
    if name.is_empty() || name.len() > 125 {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The role name is invalid.",
        });
    }
    if RESERVED_SYSTEM_ROLES.contains(&name.as_str()) {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "System role names are reserved.",
        });
    }

    if repository::count_role_by_name(pool, &name).await? > 0 {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "A role with this name already exists.",
        });
    }

    let is_active = i8::from(payload.is_active.unwrap_or(true));

    let mut tx = pool.begin().await?;
    let role_id = repository::insert_role_tx(
        &mut tx,
        &name,
        title,
        payload.description.as_deref(),
        is_active,
    )
    .await?;

    if !perm_names.is_empty() {
        repository::sync_role_permissions_in_tx(&mut tx, role_id, &perm_names).await?;
    }

    let mut sorted_perms = perm_names.clone();
    sorted_perms.sort();
    repository::record_audit(
        &mut tx,
        Some(actor_id),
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
        req_id,
    )
    .await?;
    tx.commit().await?;

    let created = repository::fetch_role_by_id(pool, role_id).await?;
    Ok(RbacOutcome::Created(json!({
        "data": serialize_role(pool, &created, &catalog).await?
    })))
}

pub async fn show_role(pool: &MySqlPool, role_id: u64) -> Result<Value, ApiError> {
    let role = repository::find_admin_role_by_id(pool, role_id)
        .await?
        .ok_or(ApiError::NotFound)?;

    let catalog = permission_catalog();
    let role_json = serialize_role(pool, &role, &catalog).await?;

    let staff_rows = repository::fetch_role_staff_members(pool, role.id).await?;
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

    let history_rows = repository::fetch_role_audit_history(pool, role.id).await?;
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

    Ok(json!({
        "data": role_json,
        "staff": staff,
        "history": history,
    }))
}

pub async fn update_role(
    pool: &MySqlPool,
    actor_id: u64,
    req_id: &str,
    role_id: u64,
    payload: RoleUpsertPayload,
) -> Result<RbacOutcome, ApiError> {
    let role = repository::find_admin_role_by_id(pool, role_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    if role.is_fixed == 1 {
        return Err(ApiError::Forbidden);
    }

    let catalog = permission_catalog();
    if let Some(ref perms) = payload.permissions {
        if let Some(err_outcome) =
            validate_role_permissions(pool, actor_id, perms, &catalog).await?
        {
            return Ok(err_outcome);
        }
    }

    let new_title = match payload.title.as_deref() {
        Some(t) => {
            let trimmed = t.trim();
            if trimmed.len() < 2 || trimmed.len() > 191 {
                return Ok(RbacOutcome::MessageError {
                    status: 422,
                    message: "The title field must be between 2 and 191 characters.",
                });
            }
            Some(trimmed.to_owned())
        }
        None => None,
    };

    let before_perms = repository::fetch_role_permission_names(pool, role.id).await?;
    let before_snapshot = json!({
        "name": role.name,
        "title": role.title,
        "description": role.description,
        "is_fixed": role.is_fixed == 1,
        "is_active": role.is_active == 1,
        "permissions": before_perms,
    });

    let mut tx = pool.begin().await?;

    let final_name = if let Some(ref t) = new_title {
        let slug = slugify_underscore(t);
        if slug.is_empty() || RESERVED_SYSTEM_ROLES.contains(&slug.as_str()) {
            tx.rollback().await?;
            return Ok(RbacOutcome::MessageError {
                status: 422,
                message: "System role names are reserved.",
            });
        }
        if repository::count_role_name_clash_tx(&mut tx, &slug, role.id).await? > 0 {
            tx.rollback().await?;
            return Ok(RbacOutcome::MessageError {
                status: 422,
                message: "A role with this name already exists or is invalid.",
            });
        }
        slug
    } else {
        role.name.clone()
    };

    let final_title = new_title.unwrap_or_else(|| role.title.clone());
    let final_desc = payload.description.or_else(|| role.description.clone());
    let final_active = payload.is_active.map(i8::from).unwrap_or(role.is_active);

    repository::update_role_tx(
        &mut tx,
        role.id,
        &final_name,
        &final_title,
        final_desc.as_deref(),
        final_active,
    )
    .await?;

    if let Some(ref perms) = payload.permissions {
        repository::sync_role_permissions_in_tx(&mut tx, role.id, perms).await?;
    }

    let after_perms = repository::fetch_role_permission_names_tx(&mut tx, role.id).await?;

    repository::record_audit(
        &mut tx,
        Some(actor_id),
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
        req_id,
    )
    .await?;
    tx.commit().await?;

    let updated = repository::fetch_role_by_id(pool, role.id).await?;
    Ok(RbacOutcome::Ok(
        json!({ "data": serialize_role(pool, &updated, &catalog).await? }),
    ))
}

pub async fn delete_role(
    pool: &MySqlPool,
    actor_id: u64,
    req_id: &str,
    role_id: u64,
) -> Result<RbacOutcome, ApiError> {
    let role = repository::find_admin_role_by_id(pool, role_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    if role.is_fixed == 1 {
        return Err(ApiError::Forbidden);
    }

    if repository::count_role_assignments(pool, role.id).await? > 0 {
        return Ok(RbacOutcome::MessageError {
            status: 409,
            message: "Remove this role from assigned staff before deleting it.",
        });
    }

    let before_perms = repository::fetch_role_permission_names(pool, role.id).await?;

    let mut tx = pool.begin().await?;
    repository::record_audit(
        &mut tx,
        Some(actor_id),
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
        req_id,
    )
    .await?;

    repository::delete_role_tx(&mut tx, role.id).await?;
    tx.commit().await?;

    Ok(RbacOutcome::Ok(json!({ "message": "Role deleted." })))
}

async fn serialize_staff(pool: &MySqlPool, staff: &StaffRow) -> Result<Value, ApiError> {
    let roles = repository::fetch_staff_role_badges(pool, staff.id).await?;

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

pub async fn list_staff(pool: &MySqlPool, filters: StaffFilters) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(filters.page, filters.per_page, 25);
    let (total, rows) = repository::list_staff_paginated(pool, &filters, per_page, offset).await?;
    let mut items = Vec::with_capacity(rows.len());
    for row in &rows {
        items.push(serialize_staff(pool, row).await?);
    }

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": items,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

pub async fn invite_staff(
    pool: &MySqlPool,
    actor_id: u64,
    req_id: &str,
    payload: InviteStaffPayload,
) -> Result<RbacOutcome, ApiError> {
    let email = payload.email.as_deref().unwrap_or("").trim().to_lowercase();
    let role_names = payload.role_names.unwrap_or_default();

    if email.is_empty() || !email.contains('@') || email.len() > 191 {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The email field must be a valid email address.",
        });
    }
    if role_names.is_empty() || role_names.len() > 10 {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "Between 1 and 10 roles must be selected.",
        });
    }
    let unique_names: BTreeSet<&String> = role_names.iter().collect();
    if unique_names.len() != role_names.len() {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "Duplicate roles are not allowed.",
        });
    }

    if repository::count_users_by_email(pool, &email).await? > 0 {
        return Ok(RbacOutcome::MessageError {
            status: 409,
            message: "This email already has an account.",
        });
    }

    let roles = repository::fetch_active_admin_roles_by_names(pool, &role_names).await?;
    if roles.len() != role_names.len() {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "One or more selected roles are unavailable.",
        });
    }

    for (_, rname) in &roles {
        let perm = if rname == "super-admin" {
            "admin.roles.super_admin.assign"
        } else {
            "admin.roles.assign"
        };
        if !has_permission(pool, actor_id, perm).await? {
            return Err(ApiError::Forbidden);
        }
    }

    if roles.iter().any(|(_, n)| n == "super-admin") {
        let actor_pw = repository::fetch_user_password(pool, actor_id).await?;
        let provided = payload.current_password.as_deref().unwrap_or("");
        if provided.is_empty() || !verify_laravel_bcrypt(provided, &actor_pw) {
            return Ok(RbacOutcome::MessageError {
                status: 403,
                message: "Re-enter your password to invite a Super Admin.",
            });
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

    let mut tx = pool.begin().await?;
    repository::revoke_pending_invitations_tx(&mut tx, &email).await?;
    let inv_id = repository::insert_invitation_tx(
        &mut tx,
        &email,
        &token_hash,
        &json!(stored_role_names).to_string(),
        actor_id,
    )
    .await?;

    repository::record_audit(
        &mut tx,
        Some(actor_id),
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
        req_id,
    )
    .await?;
    tx.commit().await?;

    Ok(RbacOutcome::Created(json!({
        "message": "Invitation sent.",
        "expires_at": expires_at,
    })))
}

pub async fn update_staff_roles(
    pool: &MySqlPool,
    actor_id: u64,
    req_id: &str,
    target_user_id: u64,
    payload: UpdateStaffRolesPayload,
) -> Result<RbacOutcome, ApiError> {
    if !repository::is_staff_user(pool, target_user_id).await? {
        return Err(ApiError::NotFound);
    }

    let Some(role_names) = payload.role_names else {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The role_names field is required.",
        });
    };
    if role_names.len() > 20 {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "Too many roles selected.",
        });
    }
    let unique_names: BTreeSet<&String> = role_names.iter().collect();
    if unique_names.len() != role_names.len() {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "Duplicate roles are not allowed.",
        });
    }

    let desired_roles: Vec<(u64, String)> = if role_names.is_empty() {
        Vec::new()
    } else {
        repository::fetch_active_admin_roles_by_names(pool, &role_names).await?
    };

    if desired_roles.len() != role_names.len() {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "One or more selected roles are unavailable.",
        });
    }

    for (_, rname) in &desired_roles {
        let perm = if rname == "super-admin" {
            "admin.roles.super_admin.assign"
        } else {
            "admin.roles.assign"
        };
        if !has_permission(pool, actor_id, perm).await? {
            return Err(ApiError::Forbidden);
        }
    }

    let current_names = repository::fetch_active_admin_role_names(pool, target_user_id).await?;
    let desired_names: Vec<String> = desired_roles.iter().map(|(_, n)| n.clone()).collect();
    let had_super = current_names.iter().any(|n| n == "super-admin");
    let wants_super = desired_names.iter().any(|n| n == "super-admin");

    if had_super != wants_super {
        if !has_permission(pool, actor_id, "admin.roles.super_admin.assign").await? {
            return Err(ApiError::Forbidden);
        }
        let actor_pw = repository::fetch_user_password(pool, actor_id).await?;
        let provided = payload.current_password.as_deref().unwrap_or("");
        if provided.is_empty() || !verify_laravel_bcrypt(provided, &actor_pw) {
            return Ok(RbacOutcome::MessageError {
                status: 403,
                message: "Re-enter your password to change Super Admin access.",
            });
        }
        if actor_id == target_user_id {
            return Ok(RbacOutcome::MessageError {
                status: 422,
                message: "A Super Admin cannot change their own Super Admin access.",
            });
        }
    }

    let mut tx = pool.begin().await?;
    if repository::lock_user_tx(&mut tx, target_user_id)
        .await?
        .is_none()
    {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    }

    if had_super && !wants_super {
        let active_supers = repository::fetch_active_super_admin_ids_tx(&mut tx).await?;
        if active_supers.len() <= 1 {
            tx.rollback().await?;
            return Ok(RbacOutcome::MessageError {
                status: 409,
                message: "The final active Super Admin cannot be removed.",
            });
        }
    }

    repository::delete_admin_roles_for_user_tx(&mut tx, target_user_id).await?;
    for (rid, _) in &desired_roles {
        repository::assign_role_to_user_tx(&mut tx, *rid, target_user_id).await?;
    }

    repository::record_audit(
        &mut tx,
        Some(actor_id),
        "staff.roles.updated",
        Some(USER_MORPH),
        Some(target_user_id.to_string()),
        Some(json!({ "role_names": current_names })),
        Some(json!({ "role_names": desired_names })),
        "success",
        req_id,
    )
    .await?;
    tx.commit().await?;

    let updated = repository::fetch_staff_row(pool, target_user_id).await?;
    Ok(RbacOutcome::Ok(
        json!({ "data": serialize_staff(pool, &updated).await? }),
    ))
}

pub async fn update_staff_status(
    pool: &MySqlPool,
    actor_id: u64,
    req_id: &str,
    target_user_id: u64,
    payload: UpdateStaffStatusPayload,
) -> Result<RbacOutcome, ApiError> {
    let Some(active) = payload.active else {
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "The active field is required.",
        });
    };

    let mut tx = pool.begin().await?;
    let Some(target) = repository::lock_staff_row_tx(&mut tx, target_user_id).await? else {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    };

    if !repository::is_staff_user(pool, target.id).await? {
        tx.rollback().await?;
        return Err(ApiError::NotFound);
    }
    if actor_id == target.id {
        tx.rollback().await?;
        return Ok(RbacOutcome::MessageError {
            status: 422,
            message: "You cannot deactivate your own staff account.",
        });
    }

    let was_active = target.status == 1;
    let is_super = repository::user_has_active_super_admin_role_tx(&mut tx, target.id).await?;

    if was_active && !active && is_super {
        let active_supers = repository::fetch_active_super_admin_ids_tx(&mut tx).await?;
        if active_supers.len() <= 1 {
            tx.rollback().await?;
            return Ok(RbacOutcome::MessageError {
                status: 409,
                message: "The final active Super Admin cannot be deactivated.",
            });
        }
    }

    repository::update_user_status_tx(&mut tx, target.id, i8::from(active)).await?;
    if !active {
        repository::delete_user_tokens_tx(&mut tx, target.id).await?;
    }

    repository::record_audit(
        &mut tx,
        Some(actor_id),
        "staff.status.updated",
        Some(USER_MORPH),
        Some(target.id.to_string()),
        Some(json!({ "active": was_active })),
        Some(json!({ "active": active })),
        "success",
        req_id,
    )
    .await?;
    tx.commit().await?;

    let updated = repository::fetch_staff_row(pool, target.id).await?;
    Ok(RbacOutcome::Ok(
        json!({ "data": serialize_staff(pool, &updated).await? }),
    ))
}

pub async fn revoke_staff_sessions(
    pool: &MySqlPool,
    actor_id: u64,
    req_id: &str,
    target_user_id: u64,
) -> Result<Value, ApiError> {
    if !repository::is_staff_user(pool, target_user_id).await? {
        return Err(ApiError::NotFound);
    }

    let mut tx = pool.begin().await?;
    let token_count = repository::count_user_tokens_tx(&mut tx, target_user_id).await?;
    repository::delete_user_tokens_tx(&mut tx, target_user_id).await?;

    repository::record_audit(
        &mut tx,
        Some(actor_id),
        "staff.sessions.revoked",
        Some(USER_MORPH),
        Some(target_user_id.to_string()),
        Some(json!({ "active_token_count": token_count })),
        Some(json!({ "active_token_count": 0 })),
        "success",
        req_id,
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "message": "Staff sessions revoked." }))
}

pub async fn staff_effective_permissions(
    pool: &MySqlPool,
    target_user_id: u64,
) -> Result<Value, ApiError> {
    if !repository::is_staff_user(pool, target_user_id).await? {
        return Err(ApiError::NotFound);
    }

    let direct_names: HashSet<String> =
        repository::fetch_direct_permission_names(pool, target_user_id)
            .await?
            .into_iter()
            .collect();
    let all_names = repository::fetch_effective_permission_names(pool, target_user_id).await?;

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

    Ok(json!({ "data": data }))
}
