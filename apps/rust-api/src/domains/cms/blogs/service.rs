use serde_json::{json, Value};
use sqlx::MySqlPool;

use crate::ApiError;

use super::{
    models::{Blog, CategoryCount, Filters},
    repository,
};

fn normalize_locale(locale: Option<&str>) -> String {
    locale.unwrap_or("en").trim().to_ascii_lowercase()
}

fn localized(mut blog: Blog, locale: Option<&str>) -> Blog {
    let locale = normalize_locale(locale);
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

pub async fn get_blogs(
    pool: &MySqlPool,
    filters: Filters,
    locale: Option<&str>,
) -> Result<Value, ApiError> {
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

    let total = repository::count_blogs(pool, &filters).await?;
    let last_page = ((total + per_page - 1) / per_page).max(1);

    let offset = (page - 1).saturating_mul(per_page);
    let blogs = repository::list_blogs(pool, &filters, per_page, offset).await?;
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
    let data: Vec<Blog> = blogs.into_iter().map(|v| localized(v, locale)).collect();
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

    Ok(json!({
        "status": true,
        "message": "Blog articles retrieved successfully",
        "data": {
            "current_page": page,
            "data": data,
            "first_page_url": page_url(1),
            "from": from,
            "last_page": last_page,
            "last_page_url": page_url(last_page),
            "links": links,
            "next_page_url": if page < last_page { Some(page_url(page + 1)) } else { None },
            "path": path,
            "per_page": per_page,
            "prev_page_url": if page > 1 { Some(page_url(page - 1)) } else { None },
            "to": to,
            "total": total
        }
    }))
}

pub async fn get_blog_details(
    pool: &MySqlPool,
    slug: &str,
    locale: Option<&str>,
) -> Result<Option<Value>, ApiError> {
    let Some(blog) = repository::find_blog_by_slug_or_id(pool, slug).await? else {
        return Ok(None);
    };

    // Eloquent treats view-count updates as best effort; the response still uses the prior count.
    if let Err(error) = repository::increment_views_count(pool, blog.id).await {
        tracing::warn!(?error, blog_id = blog.id, "blog view count update failed");
    }

    let mut related =
        repository::list_related_by_category(pool, blog.id, &blog.category, 3).await?;
    if related.is_empty() {
        related = repository::list_recent_excluding(pool, blog.id, 3).await?;
    }

    Ok(Some(json!({
        "status": true,
        "message": "Blog article details retrieved successfully",
        "data": {
            "post": localized(blog, locale),
            "related": related.into_iter().map(|v| localized(v, locale)).collect::<Vec<_>>()
        }
    })))
}

pub async fn get_blog_categories(
    pool: &MySqlPool,
    locale: Option<&str>,
) -> Result<Vec<CategoryCount>, ApiError> {
    let bn = normalize_locale(locale).starts_with("bn");
    repository::list_category_counts(pool, bn).await
}
