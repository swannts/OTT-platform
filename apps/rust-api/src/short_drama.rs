//! Public Short Drama feature configuration.

use std::{
    collections::HashMap,
    path::{Path, PathBuf},
};

use axum::{extract::State, routing::get, Json, Router};
use serde_json::{json, Value};
use sqlx::FromRow;

use crate::{ApiError, AppState};

#[derive(FromRow)]
struct SettingRow {
    name: String,
    val: Option<String>,
}

pub fn router() -> Router<AppState> {
    Router::new().route("/api/short-drama-config", get(short_drama_config))
}

fn laravel_root() -> Option<PathBuf> {
    let candidates = [
        std::env::var_os("LARAVEL_APP_ROOT").map(PathBuf::from),
        Some(PathBuf::from("../api")),
        Some(PathBuf::from("apps/api")),
    ];
    candidates.into_iter().flatten().find(|root| root.is_dir())
}

fn addon_present(root: &Path) -> bool {
    if !root.join("Modules/ShortDrama/module.json").is_file() {
        return false;
    }
    let Ok(statuses) = std::fs::read_to_string(root.join("modules_statuses.json")) else {
        return false;
    };
    serde_json::from_str::<Value>(&statuses)
        .ok()
        .and_then(|value| value.get("ShortDrama").cloned())
        .is_some_and(|value| match value {
            Value::Bool(enabled) => enabled,
            Value::Number(number) => number.as_i64().is_some_and(|n| n != 0),
            Value::String(text) => !text.is_empty() && text != "0",
            _ => false,
        })
}

fn php_bool(value: &str) -> bool {
    !value.is_empty() && value != "0"
}

fn asset_url(path: &str) -> String {
    let base = std::env::var("ASSET_URL")
        .ok()
        .filter(|value| !value.is_empty())
        .or_else(|| std::env::var("APP_URL").ok())
        .unwrap_or_else(|| "http://localhost:8000".to_owned());
    format!(
        "{}/{}",
        base.trim_end_matches('/'),
        path.trim_start_matches('/')
    )
}

fn icon_url(value: &str, root: &Path) -> String {
    if value.starts_with("https://") || value.starts_with("http://") {
        return value.to_owned();
    }
    let file_name = Path::new(value)
        .file_name()
        .and_then(|name| name.to_str())
        .unwrap_or(value);
    let path = format!("short-drama/image/{file_name}");
    match std::env::var("ACTIVE_STORAGE").as_deref() {
        Ok("bunny") => {
            let zone = std::env::var("BUNNY_PULL_ZONE").unwrap_or_default();
            format!("{}/{}", zone.trim_end_matches('/'), path)
        }
        Ok("local") | Err(_) => {
            if root.join("public/storage").join(&path).is_file() {
                asset_url(&format!("storage/{path}"))
            } else {
                asset_url("default-image/Default-Image.jpg")
            }
        }
        Ok(_) => asset_url("default-image/Default-Image.jpg"),
    }
}

async fn short_drama_config(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    let root = laravel_root();
    let present = root.as_deref().is_some_and(addon_present);
    let data = if present {
        let rows: Vec<SettingRow> = sqlx::query_as(
            "SELECT name, val FROM settings WHERE deleted_at IS NULL AND name IN ('short_drama_feature_name', 'short_drama_feature_icon', 'short_drama_is_active') ORDER BY id",
        )
        .fetch_all(&state.pool)
        .await?;
        let mut settings: HashMap<String, Option<String>> = HashMap::new();
        for row in rows {
            settings.entry(row.name).or_insert(row.val);
        }
        let name = settings
            .get("short_drama_feature_name")
            .map_or(Some("Short Drama"), |value| value.as_deref());
        let icon = settings
            .get("short_drama_feature_icon")
            .and_then(|value| value.as_deref())
            .filter(|value| php_bool(value))
            .map(|value| icon_url(value, root.as_deref().expect("present add-on has a root")));
        let active = settings
            .get("short_drama_is_active")
            .map_or(true, |value| value.as_deref().is_some_and(php_bool));
        json!({ "feature_name": name, "feature_icon": icon, "is_active": active })
    } else {
        json!({ "feature_name": "Shorts", "feature_icon": null, "is_active": false })
    };
    Ok(Json(json!({
        "status": true,
        "message": "Short Drama config loaded",
        "data": data,
    })))
}
