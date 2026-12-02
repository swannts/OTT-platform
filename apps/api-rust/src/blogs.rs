use crate::{response::{success, ApiError, Envelope}, AppState};
use axum::{extract::{Query, State}, http::HeaderMap, Json};
use serde::{Deserialize, Serialize};

#[derive(Deserialize, Default)]
pub struct Language {
    lang: Option<String>,
    locale: Option<String>,
}

fn bengali(headers: &HeaderMap, query: &Language) -> bool {
    let explicit = ["app-locale", "global-localization", "x-locale"].iter()
        .find_map(|key| headers.get(*key).and_then(|value| value.to_str().ok()))
        .or(query.lang.as_deref()).or(query.locale.as_deref());
    if let Some(locale) = explicit {
        return locale.trim().eq_ignore_ascii_case("bn");
    }
    headers.get("accept-language").and_then(|value| value.to_str().ok())
        .and_then(|value| value.trim().get(..2))
        .is_some_and(|code| code.eq_ignore_ascii_case("bn"))
}

#[derive(Serialize, sqlx::FromRow)]
pub struct Category {
    category: Option<String>,
    count: i64,
}

pub async fn categories(State(state): State<AppState>, headers: HeaderMap, Query(language): Query<Language>)
    -> Result<Json<Envelope<Vec<Category>>>, ApiError>
{
    let column = if bengali(&headers, &language) { "COALESCE(NULLIF(category_bn, ''), category)" } else { "category" };
    let sql = format!("SELECT {column} AS category, COUNT(*) AS count FROM blogs
                       WHERE status = 1 AND deleted_at IS NULL GROUP BY {column} ORDER BY count DESC");
    let rows = sqlx::query_as::<_, Category>(&sql).fetch_all(&state.db).await?;
    Ok(success(rows, "Blog categories retrieved successfully"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn explicit_locale_overrides_browser_preference() {
        let mut headers = HeaderMap::new();
        headers.insert("accept-language", "bn-BD,en;q=0.5".parse().unwrap());
        assert!(bengali(&headers, &Language::default()));
        headers.insert("app-locale", "en".parse().unwrap());
        assert!(!bengali(&headers, &Language::default()));
    }
}
