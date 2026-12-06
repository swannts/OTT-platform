use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::get,
    Json, Router,
};
use chrono::NaiveDateTime;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sqlx::{MySql, QueryBuilder};

use crate::{ApiError, AppState};

#[derive(Clone, Default, Deserialize)]
struct Filters {
    category: Option<String>,
    featured: Option<String>,
    search: Option<String>,
    tag: Option<String>,
    per_page: Option<String>,
    page: Option<String>,
}

#[derive(Clone, Serialize, sqlx::FromRow)]
struct Blog {
    id: u64,
    title: String,
    title_bn: Option<String>,
    slug: String,
    summary: Option<String>,
    summary_bn: Option<String>,
    content: String,
    content_bn: Option<String>,
    image_url: Option<String>,
    category: String,
    category_bn: Option<String>,
    tags: Option<Value>,
    tags_bn: Option<Value>,
    author_name: String,
    author_avatar: Option<String>,
    reading_time: i32,
    views_count: u64,
    is_featured: bool,
    status: i8,
    published_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
    deleted_at: Option<NaiveDateTime>,
}

fn localized(mut blog: Blog, headers: &HeaderMap) -> Blog {
    let locale = headers
        .get("app-locale")
        .and_then(|v| v.to_str().ok())
        .or_else(|| headers.get("accept-language").and_then(|v| v.to_str().ok()))
        .unwrap_or("en")
        .trim()
        .to_ascii_lowercase();
    if locale == "bn" || locale.starts_with("bn-") {
        if let Some(value) = blog.title_bn.as_ref().filter(|v| !v.is_empty()) {
            blog.title = value.clone();
        }
        if let Some(value) = blog.summary_bn.as_ref().filter(|v| !v.is_empty()) {
            blog.summary = Some(value.clone());
        }
        if let Some(value) = blog.content_bn.as_ref().filter(|v| !v.is_empty()) {
            blog.content = value.clone();
        }
        if let Some(value) = blog.category_bn.as_ref().filter(|v| !v.is_empty()) {
            blog.category = value.clone();
        }
        if let Some(value) = blog
            .tags_bn
            .as_ref()
            .filter(|v| !v.is_null() && *v != &json!([]))
        {
            blog.tags = Some(value.clone());
        }
    }
    blog
}

fn append_filters(q: &mut QueryBuilder<'_, MySql>, f: &Filters) {
    if let Some(category) = f
        .category
        .as_ref()
        .map(|v| v.trim())
        .filter(|v| !v.is_empty() && !v.eq_ignore_ascii_case("all"))
    {
        q.push(" AND (category = ")
            .push_bind(category.to_owned())
            .push(" OR category_bn = ")
            .push_bind(category.to_owned())
            .push(")");
    }
    if f.featured
        .as_deref()
        .is_some_and(|v| matches!(v.to_ascii_lowercase().as_str(), "1" | "true" | "on" | "yes"))
    {
        q.push(" AND is_featured = 1");
    }
    if let Some(search) = f
        .search
        .as_ref()
        .map(|v| v.trim())
        .filter(|v| !v.is_empty())
    {
        let term = format!("%{search}%");
        q.push(" AND (title LIKE ")
            .push_bind(term.clone())
            .push(" OR summary LIKE ")
            .push_bind(term.clone())
            .push(" OR title_bn LIKE ")
            .push_bind(term.clone())
            .push(" OR summary_bn LIKE ")
            .push_bind(term.clone())
            .push(" OR author_name LIKE ")
            .push_bind(term)
            .push(")");
    }
    if let Some(tag) = f.tag.as_ref().map(|v| v.trim()).filter(|v| !v.is_empty()) {
        q.push(" AND (JSON_CONTAINS(tags, JSON_QUOTE(")
            .push_bind(tag.to_owned())
            .push(")) OR JSON_CONTAINS(tags_bn, JSON_QUOTE(")
            .push_bind(tag.to_owned())
            .push(")) OR tags LIKE ")
            .push_bind(format!("%{tag}%"))
            .push(")");
    }
}

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/blogs", get(index))
        .route("/api/v3/blogs/{slug}", get(show))
        .route("/api/v3/blog-categories", get(categories))
}

async fn index(
    State(state): State<AppState>,
    Query(filters): Query<Filters>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let per_page = filters
        .per_page
        .as_deref()
        .unwrap_or("9")
        .parse::<i64>()
        .unwrap_or(9)
        .clamp(1, 50);
    let page = filters
        .page
        .as_deref()
        .unwrap_or("1")
        .parse::<i64>()
        .unwrap_or(1)
        .max(1);
    let mut count = QueryBuilder::<MySql>::new(
        "SELECT COUNT(*) FROM blogs WHERE status = 1 AND deleted_at IS NULL",
    );
    append_filters(&mut count, &filters);
    let total: i64 = count.build_query_scalar().fetch_one(&state.pool).await?;
    let last_page = ((total + per_page - 1) / per_page).max(1);

    let mut rows =
        QueryBuilder::<MySql>::new("SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL");
    append_filters(&mut rows, &filters);
    rows.push(" ORDER BY published_at DESC, id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind((page - 1).saturating_mul(per_page));
    let blogs: Vec<Blog> = rows.build_query_as().fetch_all(&state.pool).await?;
    let from = if blogs.is_empty() {
        Value::Null
    } else {
        json!((page - 1) * per_page + 1)
    };
    let to = if blogs.is_empty() {
        Value::Null
    } else {
        json!((page - 1) * per_page + blogs.len() as i64)
    };
    let data: Vec<Blog> = blogs.into_iter().map(|v| localized(v, &headers)).collect();
    let path = "/api/v3/blogs";
    let page_url = |n: i64| format!("{path}?page={n}");
    // Laravel's paginator keeps a small window; never allocate one link per DB page.
    let mut pages = vec![1, 2, last_page.saturating_sub(1), last_page];
    for n in page.saturating_sub(3)..=page.saturating_add(3).min(last_page) {
        pages.push(n);
    }
    pages.retain(|n| *n >= 1 && *n <= last_page);
    pages.sort_unstable();
    pages.dedup();
    let mut links = vec![
        json!({"url": if page > 1 { Some(page_url(page - 1)) } else { None }, "label": "&laquo; Previous", "active": false}),
    ];
    let mut previous = 0;
    for n in pages {
        if n > previous + 1 {
            links.push(json!({"url": null, "label": "...", "active": false}));
        }
        links.push(json!({"url": page_url(n), "label": n.to_string(), "active": n == page}));
        previous = n;
    }
    links.push(json!({"url": if page < last_page { Some(page_url(page + 1)) } else { None }, "label": "Next &raquo;", "active": false}));
    Ok(Json(
        json!({"status": true, "message": "Blog articles retrieved successfully", "data": {
            "current_page": page, "data": data, "first_page_url": page_url(1), "from": from,
            "last_page": last_page, "last_page_url": page_url(last_page), "links": links,
            "next_page_url": if page < last_page { Some(page_url(page + 1)) } else { None },
            "path": path, "per_page": per_page, "prev_page_url": if page > 1 { Some(page_url(page - 1)) } else { None },
            "to": to, "total": total
        }}),
    ))
}

async fn show(
    State(state): State<AppState>,
    Path(slug): Path<String>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let blog: Option<Blog> = sqlx::query_as("SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL AND (slug = ? OR CAST(id AS CHAR) = ?) LIMIT 1")
        .bind(&slug).bind(&slug).fetch_optional(&state.pool).await?;
    let Some(blog) = blog else {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({"status": false, "message": "Blog article not found"})),
        )
            .into_response());
    };
    // Eloquent treats view-count updates as best effort; the response still uses the prior count.
    if let Err(error) = sqlx::query("UPDATE blogs SET views_count = views_count + 1 WHERE id = ?")
        .bind(blog.id)
        .execute(&state.pool)
        .await
    {
        tracing::warn!(?error, blog_id = blog.id, "blog view count update failed");
    }
    let mut related: Vec<Blog> = sqlx::query_as("SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL AND id != ? AND category = ? ORDER BY published_at DESC LIMIT 3")
        .bind(blog.id).bind(&blog.category).fetch_all(&state.pool).await?;
    if related.is_empty() {
        related = sqlx::query_as("SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL AND id != ? ORDER BY published_at DESC LIMIT 3")
            .bind(blog.id).fetch_all(&state.pool).await?;
    }
    Ok(Json(
        json!({"status": true, "message": "Blog article details retrieved successfully", "data": {
            "post": localized(blog, &headers),
            "related": related.into_iter().map(|v| localized(v, &headers)).collect::<Vec<_>>()
        }}),
    )
    .into_response())
}

#[derive(Serialize, sqlx::FromRow)]
struct CategoryCount {
    category: String,
    count: i64,
}

async fn categories(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let bn = headers
        .get("app-locale")
        .and_then(|v| v.to_str().ok())
        .or_else(|| headers.get("accept-language").and_then(|v| v.to_str().ok()))
        .unwrap_or("en")
        .trim()
        .to_ascii_lowercase()
        .starts_with("bn");
    let expression = if bn {
        "COALESCE(NULLIF(category_bn, ''), category)"
    } else {
        "category"
    };
    let sql = format!("SELECT {expression} AS category, COUNT(*) AS count FROM blogs WHERE status = 1 AND deleted_at IS NULL GROUP BY {expression} ORDER BY count DESC");
    let data: Vec<CategoryCount> = sqlx::query_as(&sql).fetch_all(&state.pool).await?;
    Ok(Json(
        json!({"status": true, "message": "Blog categories retrieved successfully", "data": data}),
    ))
}
