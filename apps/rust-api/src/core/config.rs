use std::collections::HashMap;

use axum::{http::StatusCode, Json};
use serde_json::{json, Value};
use sqlx::{FromRow, MySqlPool};

use crate::ApiError;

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
