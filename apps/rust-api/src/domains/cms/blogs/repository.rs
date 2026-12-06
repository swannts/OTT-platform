use sqlx::{MySql, MySqlPool, QueryBuilder};

use crate::ApiError;

use super::models::{Blog, CategoryCount, Filters};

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

pub async fn count_blogs(pool: &MySqlPool, filters: &Filters) -> Result<i64, ApiError> {
    let mut count = QueryBuilder::<MySql>::new(
        "SELECT COUNT(*) FROM blogs WHERE status = 1 AND deleted_at IS NULL",
    );
    append_filters(&mut count, filters);
    let total: i64 = count.build_query_scalar().fetch_one(pool).await?;
    Ok(total)
}

pub async fn list_blogs(
    pool: &MySqlPool,
    filters: &Filters,
    limit: i64,
    offset: i64,
) -> Result<Vec<Blog>, ApiError> {
    let mut rows =
        QueryBuilder::<MySql>::new("SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL");
    append_filters(&mut rows, filters);
    rows.push(" ORDER BY published_at DESC, id DESC LIMIT ")
        .push_bind(limit)
        .push(" OFFSET ")
        .push_bind(offset);
    let blogs: Vec<Blog> = rows.build_query_as().fetch_all(pool).await?;
    Ok(blogs)
}

pub async fn find_blog_by_slug_or_id(
    pool: &MySqlPool,
    slug: &str,
) -> Result<Option<Blog>, ApiError> {
    let blog: Option<Blog> = sqlx::query_as(
        "SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL AND (slug = ? OR CAST(id AS CHAR) = ?) LIMIT 1",
    )
    .bind(slug)
    .bind(slug)
    .fetch_optional(pool)
    .await?;
    Ok(blog)
}

pub async fn increment_views_count(pool: &MySqlPool, blog_id: u64) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE blogs SET views_count = views_count + 1 WHERE id = ?")
        .bind(blog_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn list_related_by_category(
    pool: &MySqlPool,
    exclude_id: u64,
    category: &str,
    limit: i64,
) -> Result<Vec<Blog>, ApiError> {
    let related: Vec<Blog> = sqlx::query_as(
        "SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL AND id != ? AND category = ? ORDER BY published_at DESC LIMIT ?",
    )
    .bind(exclude_id)
    .bind(category)
    .bind(limit)
    .fetch_all(pool)
    .await?;
    Ok(related)
}

pub async fn list_recent_excluding(
    pool: &MySqlPool,
    exclude_id: u64,
    limit: i64,
) -> Result<Vec<Blog>, ApiError> {
    let related: Vec<Blog> = sqlx::query_as(
        "SELECT * FROM blogs WHERE status = 1 AND deleted_at IS NULL AND id != ? ORDER BY published_at DESC LIMIT ?",
    )
    .bind(exclude_id)
    .bind(limit)
    .fetch_all(pool)
    .await?;
    Ok(related)
}

pub async fn list_category_counts(
    pool: &MySqlPool,
    bn: bool,
) -> Result<Vec<CategoryCount>, ApiError> {
    let expression = if bn {
        "COALESCE(NULLIF(category_bn, ''), category)"
    } else {
        "category"
    };
    let sql = format!(
        "SELECT {expression} AS category, COUNT(*) AS count FROM blogs WHERE status = 1 AND deleted_at IS NULL GROUP BY {expression} ORDER BY count DESC"
    );
    let data: Vec<CategoryCount> = sqlx::query_as(&sql).fetch_all(pool).await?;
    Ok(data)
}
