use axum::{
    extract::{Query, State},
    http::HeaderMap,
    routing::get,
    Json, Router,
};
use serde_json::Value;

use crate::{ApiError, AppState};

use super::{models::CategoryQuery, service};

pub fn router() -> Router<AppState> {
    Router::new().route("/api/livetv-category-list", get(category_list))
}

fn extract_locale(headers: &HeaderMap, query: &CategoryQuery) -> String {
    for header in ["app-locale", "global-localization", "x-locale"] {
        if let Some(value) = headers.get(header).and_then(|value| value.to_str().ok()) {
            return value.trim().to_ascii_lowercase();
        }
    }
    if let Some(value) = query.lang.as_ref().or(query.locale.as_ref()) {
        return value.trim().to_ascii_lowercase();
    }
    headers
        .get("accept-language")
        .and_then(|value| value.to_str().ok())
        .and_then(|value| value.split(',').next())
        .map(|value| {
            value
                .trim()
                .chars()
                .take(2)
                .collect::<String>()
                .to_ascii_lowercase()
        })
        .unwrap_or_else(|| "en".to_owned())
}

async fn category_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<CategoryQuery>,
) -> Result<Json<Value>, ApiError> {
    let locale = extract_locale(&headers, &query);
    let body = service::get_category_list(&state.pool, query, locale).await?;
    Ok(Json(body))
}
