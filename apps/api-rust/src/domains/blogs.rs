use crate::{http::response::{success, ApiError, Envelope}, AppState};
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

use axum::extract::Path;
use serde_json::{json, Value};
use sqlx::{MySql, QueryBuilder};

const PUBLISHED: &str = " FROM blogs WHERE status = 1 AND deleted_at IS NULL";
const ARTICLE: &str = "SELECT JSON_OBJECT(
    'id', id, 'title', title, 'title_bn', title_bn, 'slug', slug,
    'summary', summary, 'summary_bn', summary_bn, 'content', content,
    'content_bn', content_bn, 'image_url', image_url, 'category', category,
    'category_bn', category_bn, 'tags', tags, 'tags_bn', tags_bn,
    'author_name', author_name, 'author_avatar', author_avatar,
    'reading_time', reading_time, 'views_count', views_count,
    'is_featured', IF(is_featured, CAST('true' AS JSON), CAST('false' AS JSON)),
    'status', status, 'published_at', DATE_FORMAT(published_at, '%Y-%m-%dT%H:%i:%s.000000Z'),
    'created_at', DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s.000000Z'),
    'updated_at', DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%s.000000Z'),
    'deleted_at', NULL)";

fn localize(mut article: Value, localized: bool) -> Value {
    if localized {
        for field in ["title", "summary", "content", "category", "tags"] {
            let key = format!("{field}_bn");
            let value = &article[key.as_str()];
            if !value.is_null() && value.as_str() != Some("") && !value.as_array().is_some_and(Vec::is_empty) {
                article[field] = value.clone();
            }
        }
    }
    article
}

pub async fn show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(language): Query<Language>,
    Path(key): Path<String>,
) -> Result<Json<Envelope<Value>>, ApiError> {
    let sql = format!("{ARTICLE}{PUBLISHED} AND (slug = ? OR id = ?) LIMIT 1");
    let mut article: Value = sqlx::query_scalar(&sql)
        .bind(&key)
        .bind(key.parse::<u64>().ok())
        .fetch_optional(&state.db)
        .await?
        .ok_or(ApiError::BlogMissing)?;

    let id = article["id"].as_u64();
    let result = sqlx::query("UPDATE blogs SET views_count = views_count + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 1 AND deleted_at IS NULL")
        .bind(id)
        .execute(&state.db)
        .await;
    if result.is_ok_and(|result| result.rows_affected() == 1) {
        article["views_count"] = json!(article["views_count"].as_u64().unwrap_or_default().saturating_add(1));
    }

    let sql = format!("{ARTICLE}{PUBLISHED} AND id <> ? AND category = ? ORDER BY published_at DESC LIMIT 3");
    let mut related: Vec<Value> = sqlx::query_scalar(&sql)
        .bind(id)
        .bind(article["category"].as_str())
        .fetch_all(&state.db)
        .await?;
    if related.is_empty() {
        let sql = format!("{ARTICLE}{PUBLISHED} AND id <> ? ORDER BY published_at DESC LIMIT 3");
        related = sqlx::query_scalar(&sql).bind(id).fetch_all(&state.db).await?;
    }

    let translated = bengali(&headers, &language);
    Ok(success(
        json!({"post": localize(article, translated), "related": translated_articles(related, translated)}),
        "Blog article details retrieved successfully",
    ))
}

fn translated_articles(rows: Vec<Value>, translated: bool) -> Vec<Value> {
    rows.into_iter().map(|row| localize(row, translated)).collect()
}

#[derive(Deserialize)]
pub struct Listing {
    #[serde(flatten)]
    language: Language,
    category: Option<String>,
    featured: Option<String>,
    search: Option<String>,
    tag: Option<String>,
    per_page: Option<String>,
    page: Option<String>,
}

impl Listing {
    fn filter(&self, query: &mut QueryBuilder<'_, MySql>) {
        query.push(PUBLISHED);
        if let Some(category) = filled(&self.category).filter(|value| !value.eq_ignore_ascii_case("all")) {
            query.push(" AND (category = ").push_bind(category.to_owned())
                .push(" OR category_bn = ").push_bind(category.to_owned()).push(")");
        }
        if self.featured.as_deref().is_some_and(|value| matches!(value.to_ascii_lowercase().as_str(), "1" | "true" | "on" | "yes")) {
            query.push(" AND is_featured = 1");
        }
        if let Some(search) = filled(&self.search) {
            query.push(" AND (");
            let mut terms = query.separated(" OR ");
            for column in ["title", "summary", "title_bn", "summary_bn", "author_name"] {
                terms.push(format!("{column} LIKE ")).push_bind_unseparated(format!("%{search}%"));
            }
            query.push(")");
        }
        if let Some(tag) = filled(&self.tag) {
            query.push(" AND (JSON_CONTAINS(tags, JSON_QUOTE(").push_bind(tag.to_owned())
                .push(")) OR JSON_CONTAINS(tags_bn, JSON_QUOTE(").push_bind(tag.to_owned())
                .push(")) OR tags LIKE ").push_bind(format!("%{tag}%")).push(")");
        }
    }
}

fn filled(value: &Option<String>) -> Option<&str> {
    value.as_deref().map(str::trim).filter(|value| !value.is_empty())
}

pub async fn index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<Listing>,
) -> Result<Json<Envelope<Value>>, ApiError> {
    let per_page = filters.per_page.as_deref()
        .map_or(9, |value| value.parse::<i64>().unwrap_or_default().clamp(1, 50)) as u64;
    let page = filters.page.as_deref().and_then(|value| value.parse::<u64>().ok())
        .unwrap_or(1).clamp(1, i64::MAX as u64);
    let offset = (page - 1).saturating_mul(per_page);
    let mut count_query = QueryBuilder::new("SELECT COUNT(*)");
    filters.filter(&mut count_query);
    let total = count_query.build_query_scalar::<i64>().fetch_one(&state.db).await? as u64;

    let rows = if offset < total {
        let mut data_query = QueryBuilder::new(ARTICLE);
        filters.filter(&mut data_query);
        data_query.push(" ORDER BY published_at DESC, id DESC LIMIT ").push_bind(per_page)
            .push(" OFFSET ").push_bind(offset);
        data_query.build_query_scalar::<Value>().fetch_all(&state.db).await?
    } else {
        Vec::new()
    };

    let last = total.div_ceil(per_page).max(1);
    let path = format!("{}/api/v3/blogs", state.public_api_origin.trim_end_matches('/'));
    let url = |number| format!("{path}?page={number}");
    let previous = (page > 1).then(|| url(page - 1));
    let next = (page < last).then(|| url(page + 1));
    let start = (!rows.is_empty()).then_some(offset.saturating_add(1));
    let end = (!rows.is_empty()).then_some(offset.saturating_add(rows.len() as u64));
    let mut links = vec![json!({"url": previous, "label": "&laquo; Previous", "page": (page > 1).then_some(page - 1), "active": false})];
    let mut prior = 0;
    for number in (1..=last.min(11))
        .filter(|_| last <= 11)
        .chain((1..=2).filter(|_| last > 11))
        .chain(page.saturating_sub(3).max(3)..=page.saturating_add(3).min(last.saturating_sub(2)))
        .chain(last.saturating_sub(1).max(1)..=last)
    {
        if number <= prior {
            continue;
        }
        if prior != 0 && number > prior + 1 {
            links.push(json!({"url": null, "label": "...", "active": false}));
        }
        links.push(json!({"url": url(number), "label": number.to_string(), "page": number, "active": number == page}));
        prior = number;
    }
    links.push(json!({"url": next, "label": "Next &raquo;", "page": (page < last).then_some(page + 1), "active": false}));
    Ok(success(json!({
        "current_page": page, "data": translated_articles(rows, bengali(&headers, &filters.language)),
        "first_page_url": url(1), "from": start, "last_page": last, "last_page_url": url(last),
        "links": links, "next_page_url": next, "path": path, "per_page": per_page,
        "prev_page_url": previous, "to": end, "total": total
    }), "Blog articles retrieved successfully"))
}
