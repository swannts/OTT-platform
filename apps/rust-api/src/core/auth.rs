use axum::http::{header::AUTHORIZATION, HeaderMap};
use rand::{distributions::Alphanumeric, Rng};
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
