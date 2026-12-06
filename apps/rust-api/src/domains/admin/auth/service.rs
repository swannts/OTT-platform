use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::MySqlPool;

use crate::ApiError;

use super::{
    models::{PermissionFilters, TokenIdentity},
    repository,
};

pub async fn authenticate(
    pool: &MySqlPool,
    authorization: Option<&str>,
) -> Result<TokenIdentity, ApiError> {
    let authorization = authorization.ok_or(ApiError::Unauthorized)?;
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
    let identity = repository::find_token_identity(pool, token_id, &digest)
        .await?
        .ok_or(ApiError::Unauthorized)?;
    if !has_permission(pool, identity.id, "admin.access").await? {
        return Err(ApiError::Forbidden);
    }
    // Sanctum records token use. Failure to update this metadata does not grant access.
    repository::touch_token_last_used(pool, identity.token_id).await?;
    Ok(identity)
}

pub async fn has_permission(pool: &MySqlPool, user_id: u64, name: &str) -> Result<bool, ApiError> {
    if repository::has_direct_permission(pool, user_id, name).await? {
        return Ok(true);
    }
    repository::has_role_permission(pool, user_id, name).await
}

pub async fn get_me(pool: &MySqlPool, authorization: Option<&str>) -> Result<Value, ApiError> {
    let identity = authenticate(pool, authorization).await?;
    let roles = repository::fetch_admin_role_names(pool, identity.id).await?;
    let permissions = repository::fetch_admin_permission_names(pool, identity.id).await?;
    let name = format!(
        "{} {}",
        identity.first_name.as_deref().unwrap_or(""),
        identity.last_name.as_deref().unwrap_or("")
    )
    .trim()
    .to_owned();
    Ok(json!({
        "user": {
            "id": identity.id,
            "name": if name.is_empty() { &identity.email } else { &name },
            "email": identity.email,
            "role": roles.first(),
            "roles": roles,
            "permissions": permissions,
        }
    }))
}

pub async fn logout(pool: &MySqlPool, authorization: Option<&str>) -> Result<Value, ApiError> {
    let identity = authenticate(pool, authorization).await?;
    repository::delete_token(pool, identity.token_id).await?;
    Ok(json!({"message": "Signed out."}))
}

pub async fn get_dashboard(
    pool: &MySqlPool,
    authorization: Option<&str>,
) -> Result<Value, ApiError> {
    let identity = authenticate(pool, authorization).await?;
    if !has_permission(pool, identity.id, "admin.dashboard.view").await? {
        return Err(ApiError::Forbidden);
    }
    let counts = repository::fetch_dashboard_counts(pool).await?;
    Ok(json!({
        "viewers": counts.viewers,
        "subscribers": counts.subscribers,
        "movies": counts.movies,
        "series": counts.series,
        "videos": counts.videos,
        "liveChannels": counts.live_channels,
    }))
}

pub async fn list_permissions(
    pool: &MySqlPool,
    authorization: Option<&str>,
    filters: PermissionFilters,
) -> Result<Value, ApiError> {
    let identity = authenticate(pool, authorization).await?;
    if !has_permission(pool, identity.id, "admin.permissions.view").await? {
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
        "../../../../resources/admin_permission_catalog.json"
    ))
    .expect("permission catalog generated from RbacRegistry");
    let rows = repository::fetch_permission_roles(pool).await?;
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
    Ok(json!({"data": data, "groups": groups}))
}
