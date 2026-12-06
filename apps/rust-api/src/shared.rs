use std::collections::HashMap;

use axum::{
    http::{header::AUTHORIZATION, HeaderMap, StatusCode},
    Json,
};
use rand::{distributions::Alphanumeric, Rng};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, MySqlPool};

use crate::{ApiError, AppState};

pub const USER_MORPH: &str = "App\\Models\\User";

#[derive(Debug, Clone, FromRow)]
pub struct AuthUser {
    pub token_id: u64,
    pub token_name: String,
    pub abilities: Option<String>,
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub mobile: Option<String>,
    pub user_type: Option<String>,
    pub is_subscribe: Option<i8>,
    pub is_parental_lock_enable: Option<i8>,
    pub pin: Option<String>,
    pub file_url: Option<String>,
}

impl AuthUser {
    pub fn full_name(&self) -> String {
        match (&self.first_name, &self.last_name) {
            (Some(f), Some(l)) if !f.is_empty() || !l.is_empty() => {
                format!("{f} {l}").trim().to_owned()
            }
            (Some(f), None) if !f.is_empty() => f.clone(),
            _ => self.email.clone(),
        }
    }

    pub fn has_ability(&self, ability: &str) -> bool {
        let Some(ref raw) = self.abilities else {
            return true;
        };
        if let Ok(list) = serde_json::from_str::<Vec<String>>(raw) {
            return list.iter().any(|item| item == "*" || item == ability);
        }
        false
    }
}

pub async fn authenticate(state: &AppState, headers: &HeaderMap) -> Result<AuthUser, ApiError> {
    let authorization = headers
        .get(AUTHORIZATION)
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
    let user: Option<AuthUser> = sqlx::query_as(
        "SELECT t.id AS token_id, t.name AS token_name, t.abilities, \
                u.id, u.first_name, u.last_name, u.email, u.mobile, u.user_type, \
                u.is_subscribe, u.is_parental_lock_enable, u.pin, u.file_url \
         FROM personal_access_tokens t \
         JOIN users u ON u.id = t.tokenable_id \
         WHERE t.id = ? AND t.token = ? AND t.tokenable_type = ? \
           AND (t.expires_at IS NULL OR t.expires_at > UTC_TIMESTAMP()) \
           AND u.status = 1 AND u.is_banned = 0 AND u.deleted_at IS NULL \
         LIMIT 1",
    )
    .bind(token_id)
    .bind(digest)
    .bind(USER_MORPH)
    .fetch_optional(&state.pool)
    .await?;

    let user = user.ok_or(ApiError::Unauthorized)?;
    let _ = sqlx::query(
        "UPDATE personal_access_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(user.token_id)
    .execute(&state.pool)
    .await;
    Ok(user)
}

pub async fn authenticate_optional(state: &AppState, headers: &HeaderMap) -> Option<AuthUser> {
    if !headers.contains_key(AUTHORIZATION) {
        return None;
    }
    authenticate(state, headers).await.ok()
}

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

pub async fn issue_sanctum_token(
    pool: &MySqlPool,
    user_id: u64,
    token_name: &str,
    abilities_json: &str,
) -> Result<String, ApiError> {
    let plain: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(40)
        .map(char::from)
        .collect();
    let digest = hex::encode(Sha256::digest(plain.as_bytes()));
    let result = sqlx::query(
        "INSERT INTO personal_access_tokens \
         (tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .bind(token_name)
    .bind(digest)
    .bind(abilities_json)
    .execute(pool)
    .await?;
    let id = result.last_insert_id();
    Ok(format!("{id}|{plain}"))
}

pub async fn revoke_sanctum_token(pool: &MySqlPool, token_id: u64) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
        .bind(token_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub fn verify_laravel_bcrypt(plain: &str, hash: &str) -> bool {
    // Laravel uses $2y$ prefix; rust bcrypt supports $2y$/$2b$/$2a$
    let normalized = if let Some(rest) = hash.strip_prefix("$2y$") {
        format!("$2b${rest}")
    } else {
        hash.to_owned()
    };
    bcrypt::verify(plain, &normalized).unwrap_or(false)
}

pub fn hash_laravel_bcrypt(plain: &str) -> Result<String, ApiError> {
    let hashed =
        bcrypt::hash(plain, 12).map_err(|_| ApiError::BadRequest("password hashing failed"))?;
    Ok(if let Some(rest) = hashed.strip_prefix("$2b$") {
        format!("$2y${rest}")
    } else {
        hashed
    })
}

#[derive(FromRow)]
struct SettingEntry {
    name: String,
    val: Option<String>,
}

pub async fn get_settings(
    pool: &MySqlPool,
    names: &[&str],
) -> Result<HashMap<String, Option<String>>, ApiError> {
    if names.is_empty() {
        return Ok(HashMap::new());
    }
    let placeholders = vec!["?"; names.len()].join(", ");
    let query_str = format!(
        "SELECT name, val FROM settings WHERE deleted_at IS NULL AND name IN ({placeholders})"
    );
    let mut query = sqlx::query_as::<_, SettingEntry>(&query_str);
    for name in names {
        query = query.bind(*name);
    }
    let rows = query.fetch_all(pool).await?;
    Ok(rows.into_iter().map(|r| (r.name, r.val)).collect())
}

pub async fn get_setting(pool: &MySqlPool, name: &str) -> Result<Option<String>, ApiError> {
    let val: Option<Option<String>> = sqlx::query_scalar(
        "SELECT val FROM settings WHERE deleted_at IS NULL AND name = ? LIMIT 1",
    )
    .bind(name)
    .fetch_optional(pool)
    .await?;
    Ok(val.flatten())
}

pub fn storage_url(path: Option<&str>, media_type: &str, folder: &str) -> Option<String> {
    let raw = path?.trim();
    if raw.is_empty() {
        return None;
    }
    if raw.starts_with("http://") || raw.starts_with("https://") {
        return Some(raw.to_owned());
    }
    let cleaned = raw.trim_start_matches('/');
    if cleaned.starts_with("storage/") {
        return Some(format!("/{cleaned}"));
    }
    if folder.is_empty() {
        Some(format!("/storage/{media_type}/{cleaned}"))
    } else {
        Some(format!("/storage/{folder}/{media_type}/{cleaned}"))
    }
}

pub fn pagination_bounds(
    page: Option<u64>,
    per_page: Option<u64>,
    default_per_page: u64,
) -> (u64, u64, u64) {
    let page = page.unwrap_or(1).max(1);
    let per_page = per_page.unwrap_or(default_per_page).clamp(1, 100);
    let offset = (page - 1) * per_page;
    (page, per_page, offset)
}

pub fn ok_response(message: &str, data: Value) -> (StatusCode, Json<Value>) {
    (
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": message,
            "data": data,
        })),
    )
}
