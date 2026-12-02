use super::repository;
use crate::{http::response::ApiError, AppState};
use serde::Serialize;
use url::Url;

#[derive(Serialize)]
pub struct Slide {
    id: u64,
    title: Option<String>,
    description: Option<String>,
    image: String,
    status: u8,
}

pub async fn list(state: &AppState, (limit, offset): (u64, u64)) -> Result<Vec<Slide>, ApiError> {
    let rows = repository::published(&state.db, limit, offset).await?;
    let origin = state.public_api_origin.trim_end_matches('/');
    Ok(rows.into_iter().map(|row| Slide {
        id: row.id,
        title: row.title,
        description: row.description,
        image: image_url(row.file_url.as_deref(), origin),
        status: 1,
    }).collect())
}

fn image_url(source: Option<&str>, origin: &str) -> String {
    if let Some(source) = source {
        if Url::parse(source).is_ok_and(|url| matches!(url.scheme(), "https" | "http") && url.has_host()) {
            return source.to_owned();
        }

        if let Some(name) = std::path::Path::new(source).file_name().and_then(|name| name.to_str()) {
            return format!("{origin}/storage/onboarding/image/{}", urlencoding::encode(name));
        }
    }
    format!("{origin}/default-image/Default-Image.jpg")
}
