use std::path::Path;

use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::ApiError;

use super::{
    models::{CastCrewItem, CastCrewQuery},
    repository,
};

pub async fn get_castcrew_list(pool: &MySqlPool, query: CastCrewQuery) -> Result<Value, ApiError> {
    let per_page = query.per_page.unwrap_or(10);
    let page = query.page.unwrap_or(1);
    if per_page <= 0 || page <= 0 {
        return Err(ApiError::BadRequest(
            "page and per_page must be positive integers",
        ));
    }
    let offset = (page - 1)
        .checked_mul(per_page)
        .ok_or(ApiError::BadRequest("pagination offset is too large"))?;

    let rows = repository::fetch_castcrew(pool, &query, per_page.saturating_add(1), offset).await?;
    let has_more = rows.len() as i64 > per_page;
    let date_format = repository::fetch_date_format(pool).await?;
    let items: Vec<CastCrewItem> = rows
        .into_iter()
        .take(per_page as usize)
        .map(|row| CastCrewItem {
            id: row.id,
            name: row.name,
            r#type: row.r#type,
            bio: row.bio,
            place_of_birth: row.place_of_birth,
            dob: row
                .dob
                .map(|date| format_date(&date, date_format.as_deref().unwrap_or("Y-m-d"))),
            designation: row.designation,
            profile_image: profile_image(row.file_url.as_deref()),
        })
        .collect();

    if query.is_ajax.as_deref() == Some("1") {
        let html = items.iter().map(castcrew_card).collect::<String>();
        Ok(json!({
            "status": true,
            "message": "Movie List",
            "html": html,
            "hasMore": has_more,
        }))
    } else {
        Ok(json!({
            "status": true,
            "message": "Cast Crew List",
            "data": items,
        }))
    }
}

fn format_date(value: &str, pattern: &str) -> String {
    let Some((year, month_day)) = value.split_once('-') else {
        return "-".to_owned();
    };
    let Some((month, day)) = month_day.split_once('-') else {
        return "-".to_owned();
    };
    let mut formatted = String::new();
    for token in pattern.chars() {
        match token {
            'Y' => formatted.push_str(year),
            'y' => formatted.push_str(&year[year.len().saturating_sub(2)..]),
            'm' => formatted.push_str(month),
            'n' => formatted.push_str(month.trim_start_matches('0')),
            'd' => formatted.push_str(day),
            'j' => formatted.push_str(day.trim_start_matches('0')),
            _ => formatted.push(token),
        }
    }
    formatted
}

fn profile_image(source: Option<&str>) -> String {
    let asset_base = std::env::var("ASSET_URL")
        .ok()
        .filter(|value| !value.is_empty())
        .or_else(|| std::env::var("APP_URL").ok())
        .unwrap_or_else(|| "http://localhost:8000".to_owned());
    let base = asset_base.trim_end_matches('/');
    let fallback = || format!("{base}/default-image/Default-Image.jpg");
    let Some(source) = source.filter(|value| !value.is_empty() && *value != "0") else {
        return fallback();
    };
    if source.starts_with("http://") || source.starts_with("https://") {
        return source.to_owned();
    }
    let file_name = source.rsplit('/').next().unwrap_or(source);
    if file_name.is_empty() || file_name == "." || file_name == ".." {
        return fallback();
    }
    match std::env::var("ACTIVE_STORAGE").as_deref() {
        Ok("bunny") => {
            let cdn = std::env::var("BUNNY_PULL_ZONE")
                .unwrap_or_else(|_| "https://your-pull-zone.b-cdn.net".to_owned());
            format!("{}/castcrew/image/{file_name}", cdn.trim_end_matches('/'))
        }
        Ok("local") | Err(_) => {
            let public_root = std::env::var("LARAVEL_PUBLIC_PATH")
                .unwrap_or_else(|_| "apps/api/public".to_owned());
            if Path::new(&public_root)
                .join("storage/castcrew/image")
                .join(file_name)
                .is_file()
            {
                format!("{base}/storage/castcrew/image/{file_name}")
            } else {
                fallback()
            }
        }
        _ => {
            let spaces = std::env::var("DO_SPACES_URL").unwrap_or_default();
            format!(
                "{}/castcrew/image/{file_name}",
                spaces.trim_end_matches('/')
            )
        }
    }
}

fn castcrew_card(item: &CastCrewItem) -> String {
    let base = std::env::var("APP_URL").unwrap_or_else(|_| "http://localhost:8000".to_owned());
    format!(
        "<a href=\"{}/castcrew-detail/{}\" class=\"text-center cast-card position-relative rounded overflow-hidden d-block\">\
         <img src=\"{}\" alt=\"personality\" class=\"img-fluid object-cover position-relative cast-image\">\
         <span class=\"d-block h6 mb-0 cast-title\"> {}</span></a>",
        html_escape(base.trim_end_matches('/')),
        html_escape(&item.id),
        html_escape(&item.profile_image),
        html_escape(item.name.as_deref().unwrap_or("--")),
    )
}

fn html_escape(value: &str) -> String {
    value
        .replace('&', "&amp;")
        .replace('"', "&quot;")
        .replace('\'', "&#039;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
}
