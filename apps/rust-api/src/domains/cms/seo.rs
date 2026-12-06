use std::path::Path;

use axum::{extract::State, routing::get, Json, Router};
use serde_json::{json, Value};
use sqlx::FromRow;

use crate::{ApiError, AppState};

#[derive(FromRow)]
struct SeoRow {
    meta_title: Option<String>,
    meta_keywords: Option<String>,
    meta_description: Option<String>,
    short_description: Option<String>,
    seo_image: Option<String>,
    canonical_url: Option<String>,
    google_site_verification: Option<String>,
}

pub fn router() -> Router<AppState> {
    Router::new().route("/api/v3/seo-settings", get(seo_settings))
}

async fn seo_settings(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    let mut seo: Option<SeoRow> = sqlx::query_as(
        "SELECT meta_title, meta_keywords, meta_description, short_description, seo_image, \
         canonical_url, google_site_verification FROM seo ORDER BY id ASC LIMIT 1",
    )
    .fetch_optional(&state.pool)
    .await?;

    if seo.is_none() {
        // The Laravel public endpoint creates this row on the first request.
        let defaults: Vec<(String, Option<String>)> = sqlx::query_as(
            "SELECT name, val FROM settings WHERE name IN ('app_name', 'site_description') \
             AND deleted_at IS NULL",
        )
        .fetch_all(&state.pool)
        .await?;
        let setting = |key: &str| {
            defaults
                .iter()
                .find(|(name, _)| name == key)
                .and_then(|(_, value)| value.clone())
        };
        let title = setting("app_name")
            .or_else(|| std::env::var("APP_NAME").ok())
            .unwrap_or_else(|| "NOOR - Islamic Video Streaming & Live TV".to_owned());
        let description = setting("site_description").unwrap_or_else(|| {
            "Stream exclusive Islamic series, documentaries, live sacred broadcasts from Makkah and Madinah, and spiritual lectures on NOOR Islamic Cinema.".to_owned()
        });
        let canonical_url = std::env::var("APP_URL")
            .unwrap_or_else(|_| "http://localhost-starter.local".to_owned());
        sqlx::query(
            "INSERT INTO seo (meta_title, meta_keywords, short_description, canonical_url, \
             created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())",
        )
        .bind(title)
        .bind("Islamic movie,Halal cinema,Makkah live TV,Madinah live TV,Islamic streaming,NOOR Cinema")
        .bind(description)
        .bind(canonical_url)
        .execute(&state.pool)
        .await?;
        seo = sqlx::query_as(
            "SELECT meta_title, meta_keywords, meta_description, short_description, seo_image, \
             canonical_url, google_site_verification FROM seo ORDER BY id ASC LIMIT 1",
        )
        .fetch_optional(&state.pool)
        .await?;
    }

    let seo = seo.ok_or(ApiError::NotFound)?;
    let keywords: Vec<&str> = seo
        .meta_keywords
        .as_deref()
        .unwrap_or_default()
        .split(',')
        .map(str::trim)
        .filter(|keyword| !keyword.is_empty() && *keyword != "0")
        .collect();
    let image = seo
        .seo_image
        .as_deref()
        .filter(|value| !value.is_empty() && *value != "0")
        .map(resolve_seo_image);

    Ok(Json(json!({
        "status": true,
        "message": "SEO settings retrieved successfully",
        "data": {
            "meta_title": seo.meta_title,
            "meta_description": seo.short_description.or(seo.meta_description),
            "meta_keywords": keywords,
            "seo_image": image,
            "canonical_url": seo.canonical_url,
            "google_site_verification": seo.google_site_verification,
        },
    })))
}

fn resolve_seo_image(source: &str) -> String {
    if source.contains("://") {
        return source.to_owned();
    }

    let file_name = source.rsplit('/').next().unwrap_or(source);
    let asset_base = std::env::var("ASSET_URL")
        .ok()
        .filter(|value| !value.is_empty())
        .or_else(|| std::env::var("APP_URL").ok())
        .unwrap_or_else(|| "http://localhost:8000".to_owned());
    let storage = std::env::var("ACTIVE_STORAGE").unwrap_or_else(|_| "local".to_owned());

    if storage == "bunny" {
        let base = std::env::var("BUNNY_PULL_ZONE")
            .unwrap_or_else(|_| "https://your-pull-zone.b-cdn.net".to_owned());
        return format!("{}/seo/image/{file_name}", base.trim_end_matches('/'));
    }
    if storage == "local" {
        let public_root =
            std::env::var("LARAVEL_PUBLIC_PATH").unwrap_or_else(|_| "apps/api/public".to_owned());
        if Path::new(&public_root)
            .join("storage/seo/image")
            .join(file_name)
            .is_file()
        {
            return format!(
                "{}/storage/seo/image/{file_name}",
                asset_base.trim_end_matches('/')
            );
        }
    }
    format!(
        "{}/default-image/Default-Image.jpg",
        asset_base.trim_end_matches('/')
    )
}
