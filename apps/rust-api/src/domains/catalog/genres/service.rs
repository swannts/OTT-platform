use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::ApiError;

use super::{
    models::{GenreItem, GenreQuery, GenreRow},
    repository,
};

pub async fn get_genre_list(pool: &MySqlPool, query: GenreQuery) -> Result<Value, ApiError> {
    let per_page = query.per_page.unwrap_or(10);
    let page = query.page.unwrap_or(1);
    if per_page < 1 || page < 1 {
        return Err(ApiError::BadRequest(
            "page and per_page must be positive integers",
        ));
    }
    let offset = (page - 1)
        .checked_mul(per_page)
        .ok_or(ApiError::BadRequest("pagination offset is too large"))?;

    let search = query.search.unwrap_or_default();
    let pattern = format!("%{search}%");
    // Fetch one extra row to match LengthAwarePaginator::hasMorePages without
    // making a separate count query. The public JSON response is still an array.
    let rows =
        repository::fetch_genres(pool, &search, &pattern, per_page.saturating_add(1), offset)
            .await?;
    let has_more = rows.len() as i64 > per_page;
    let items: Vec<GenreItem> = rows
        .into_iter()
        .take(per_page as usize)
        .map(map_genre_item)
        .collect();

    if query.is_ajax.as_deref() == Some("1") {
        let html = items.iter().map(genre_card).collect::<String>();
        Ok(json!({
            "status": true,
            "html": html,
            "message": "Search List",
            "hasMore": has_more,
        }))
    } else {
        Ok(json!({
            "status": true,
            "data": items,
            "message": "Genres List",
        }))
    }
}

fn map_genre_item(row: GenreRow) -> GenreItem {
    let name = row.name;
    GenreItem {
        id: row.id,
        name: name.clone(),
        title: name.clone(),
        name_bn: row.name_bn,
        name_en: name,
        poster_image: poster_image(row.file_url.as_deref()),
        status: row.status,
    }
}

fn poster_image(file_url: Option<&str>) -> String {
    let base = std::env::var("APP_URL").unwrap_or_else(|_| "http://localhost:8000".into());
    let base = base.trim_end_matches('/');
    let Some(url) = file_url.filter(|url| !url.trim().is_empty()) else {
        return format!("{base}/default-image/Default-Image.jpg");
    };
    if url.starts_with("https://") || url.starts_with("http://") {
        return url.to_owned();
    }
    let filename = url.rsplit('/').next().unwrap_or(url);
    if filename.is_empty() || filename == "." || filename == ".." {
        return format!("{base}/default-image/Default-Image.jpg");
    }
    match std::env::var("ACTIVE_STORAGE").as_deref() {
        Ok("bunny") => {
            let pull_zone = std::env::var("BUNNY_PULL_ZONE").unwrap_or_default();
            format!(
                "{}/genres/image/{filename}",
                pull_zone.trim_end_matches('/')
            )
        }
        Ok("local") | Err(_) => format!("{base}/storage/genres/image/{filename}"),
        _ => {
            let spaces_url = std::env::var("DO_SPACES_URL").unwrap_or_default();
            format!(
                "{}/genres/image/{filename}",
                spaces_url.trim_end_matches('/')
            )
        }
    }
}

fn genre_card(item: &GenreItem) -> String {
    let base = std::env::var("APP_URL").unwrap_or_else(|_| "http://localhost:8000".into());
    format!(
        "<a href=\"{}/movies/genre/{}\" class=\"text-center genres-card d-block position-relative\">\
         <img src=\"{}\" alt=\"genres img\" class=\"object-cover rounded genres-img\">\
         <span class=\"h6 mb-0 geners-title line-count-1\">  {}</span></a>",
        html_escape(base.trim_end_matches('/')),
        item.id,
        html_escape(&item.poster_image),
        html_escape(&item.name),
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
