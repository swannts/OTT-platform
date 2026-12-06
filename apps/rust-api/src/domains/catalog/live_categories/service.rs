use std::path::PathBuf;

use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::ApiError;

use super::{
    models::{CategoryQuery, ChannelRow},
    repository,
};

pub async fn get_category_list(
    pool: &MySqlPool,
    query: CategoryQuery,
    locale: String,
) -> Result<Value, ApiError> {
    let page = query.page.unwrap_or(1);
    let per_page = query.per_page.unwrap_or(10);
    if page < 1 || per_page < 1 {
        return Err(ApiError::BadRequest(
            "page and per_page must be positive integers",
        ));
    }
    let offset = (page - 1)
        .checked_mul(per_page)
        .ok_or(ApiError::BadRequest("pagination offset is too large"))?;
    let search = query.search.as_deref().unwrap_or_default();
    let pattern = format!("%{search}%");
    let categories = repository::fetch_categories(pool, search, &pattern, per_page, offset).await?;
    let is_bangla = locale == "bn";
    let mut data = Vec::with_capacity(categories.len());
    for category in categories {
        let channels = repository::fetch_channels_by_category(pool, &category.id).await?;
        let channel_data: Vec<Value> = channels
            .into_iter()
            .map(|channel| channel_resource(channel, &category.name, is_bangla))
            .collect();
        data.push(json!({
            "id": category.id,
            "name": category.name,
            "slug": category.slug,
            "description": plain_text(category.description.as_deref()),
            "category_image": image_url(category.file_url.as_deref()),
            "channel_data": channel_data,
            "status": category.status,
        }));
    }
    let message = match locale.as_str() {
        "bn" => "LiveTV বিভাগ তালিকা",
        "ar" => "قائمة فئات التلفزيون المباشر",
        "de" => "Live-TV-Kategorienliste",
        "fr" => "Liste des Catégories de Télévision en Direct",
        "el" => "Λίστα Κατηγοριών Ζωντανής Τηλεόρασης",
        _ => "LiveTV Category List",
    };
    Ok(json!({ "status": true, "message": message, "data": data }))
}

fn plain_text(value: Option<&str>) -> String {
    let mut output = String::new();
    let mut in_tag = false;
    for character in value.unwrap_or_default().chars() {
        match character {
            '<' => in_tag = true,
            '>' if in_tag => in_tag = false,
            _ if !in_tag => output.push(character),
            _ => {}
        }
    }
    output
}

fn image_url(value: Option<&str>) -> String {
    let app_url = std::env::var("APP_URL").unwrap_or_else(|_| "http://localhost:8000".to_owned());
    let default = format!(
        "{}/default-image/Default-Image.jpg",
        app_url.trim_end_matches('/')
    );
    let Some(value) = value.filter(|value| !value.trim().is_empty()) else {
        return default;
    };
    if value.starts_with("https://") || value.starts_with("http://") {
        return value.to_owned();
    }
    let filename = value.rsplit('/').next().unwrap_or(value);
    let path = format!("livetv/image/{filename}");
    match std::env::var("ACTIVE_STORAGE").as_deref() {
        Ok("bunny") => {
            let zone = std::env::var("BUNNY_PULL_ZONE").unwrap_or_default();
            format!("{}/{}", zone.trim_end_matches('/'), path)
        }
        Ok("local") | Err(_) => {
            let roots = [
                std::env::var_os("LARAVEL_APP_ROOT").map(PathBuf::from),
                Some(PathBuf::from("../api")),
                Some(PathBuf::from("apps/api")),
            ];
            if roots
                .into_iter()
                .flatten()
                .any(|root| root.join("public/storage").join(&path).is_file())
            {
                format!("{}/storage/{path}", app_url.trim_end_matches('/'))
            } else {
                default
            }
        }
        Ok(_) => default,
    }
}

fn channel_resource(channel: ChannelRow, category_name: &str, is_bangla: bool) -> Value {
    let name = if is_bangla {
        channel
            .name_bn
            .as_deref()
            .filter(|name| !name.is_empty())
            .or(channel.name.as_deref())
    } else {
        channel.name.as_deref()
    };
    let description = if is_bangla {
        channel
            .description_bn
            .as_deref()
            .filter(|text| !text.is_empty())
            .or(channel.description.as_deref())
    } else {
        channel.description.as_deref()
    };
    let thumbnail = channel
        .thumb_url
        .as_deref()
        .or(channel.poster_url.as_deref());
    json!({
        "id": channel.id,
        "show_premium_badge": false,
        "name": name,
        "title": name,
        "name_bn": channel.name_bn,
        "name_en": channel.name,
        "plan_id": channel.plan_id,
        "plan_level": channel.plan_level.unwrap_or(0),
        "slug": channel.slug,
        "description": plain_text(description),
        "poster_image": image_url(channel.poster_url.as_deref()),
        "thumbnail_image": image_url(thumbnail),
        "category": category_name,
        "status": channel.status,
        "access": channel.access,
        "poster_tv_image": image_url(channel.poster_tv_url.as_deref()),
    })
}
