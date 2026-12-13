use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;

#[laravel::query]
pub struct BlogFilters {
    pub category: Option<String>,
    pub featured: Option<bool>,
    pub search: Option<String>,
    pub tag: Option<String>,
    #[default = 9]
    pub per_page: u32,
}

#[derive(Clone, db::FromRow)]
struct BlogRecord {
    id: i64,
    title: Option<String>,
    title_bn: Option<String>,
    slug: String,
    summary: Option<String>,
    summary_bn: Option<String>,
    seo_title: Option<String>,
    seo_title_bn: Option<String>,
    seo_description: Option<String>,
    seo_description_bn: Option<String>,
    content: Option<String>,
    content_bn: Option<String>,
    image_url: Option<String>,
    category: Option<String>,
    category_bn: Option<String>,
    tags: Option<String>,
    tags_bn: Option<String>,
    author_name: Option<String>,
    author_avatar: Option<String>,
    reading_time: Option<i64>,
    views_count: Option<i64>,
    is_featured: Option<i64>,
    status: i64,
    published_at: Option<String>,
}

#[derive(Serialize)]
struct BlogItem {
    id: i64,
    title: Option<String>,
    title_bn: Option<String>,
    slug: String,
    summary: Option<String>,
    summary_bn: Option<String>,
    seo_title: Option<String>,
    seo_title_bn: Option<String>,
    seo_description: Option<String>,
    seo_description_bn: Option<String>,
    content: Option<String>,
    content_bn: Option<String>,
    image_url: Option<String>,
    category: Option<String>,
    category_bn: Option<String>,
    tags: Vec<String>,
    tags_bn: Vec<String>,
    author_name: Option<String>,
    author_avatar: Option<String>,
    reading_time: Option<i64>,
    views_count: i64,
    is_featured: bool,
    status: i64,
    published_at: Option<String>,
}

#[derive(db::FromRow)]
struct BlogCategoryRow {
    category: Option<String>,
    category_bn: Option<String>,
}

#[derive(Serialize)]
struct BlogCategoryCount {
    category: String,
    count: usize,
}

const BLOG_COLUMNS: [&str; 24] = [
    "id",
    "title",
    "title_bn",
    "slug",
    "summary",
    "summary_bn",
    "seo_title",
    "seo_title_bn",
    "seo_description",
    "seo_description_bn",
    "content",
    "content_bn",
    "image_url",
    "category",
    "category_bn",
    "tags",
    "tags_bn",
    "author_name",
    "author_avatar",
    "reading_time",
    "views_count",
    "is_featured",
    "status",
    "published_at",
];

pub async fn index(Query(filters): Query<BlogFilters>, request: Request) -> laravel::Result<Json<serde_json::Value>> {
    let use_bangla = is_bangla_locale(&request);
    let per_page = u64::from(filters.per_page.clamp(1, 50));

    let mut query = db::table("blogs")
        .select(BLOG_COLUMNS)
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());

    if let Some(category) = filters
        .category
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty() && !value.eq_ignore_ascii_case("all"))
    {
        query = query.filter(col("category").eq(category) | col("category_bn").eq(category));
    }

    if filters.featured == Some(true) {
        query = query.filter(col("is_featured").eq(1));
    }

    if let Some(search) = filters
        .search
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
    {
        let pattern = format!("%{search}%");
        query = query.filter(
            col("title").like(&pattern)
                | col("summary").like(&pattern)
                | col("title_bn").like(&pattern)
                | col("summary_bn").like(&pattern)
                | col("author_name").like(&pattern),
        );
    }

    if let Some(tag) = filters.tag.as_deref().map(str::trim).filter(|value| !value.is_empty()) {
        let pattern = format!("%{tag}%");
        query = query.filter(col("tags").like(&pattern) | col("tags_bn").like(&pattern));
    }

    let blogs = query
        .order_by(col("published_at").desc())
        .order_by(col("id").desc())
        .paginate::<BlogRecord>(per_page)
        .await?;

    let response_data = serde_json::to_value(blogs.map(|record| map_blog(record, use_bangla)))?;

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Blog articles retrieved successfully",
        "data": response_data,
    })))
}

pub async fn show(Params(slug_or_id): Params<String>, request: Request) -> laravel::Result<Response> {
    let use_bangla = is_bangla_locale(&request);
    let trimmed = slug_or_id.trim();
    if trimmed.is_empty() {
        return Ok(not_found_response());
    }

    let mut query = db::table("blogs")
        .select(BLOG_COLUMNS)
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());

    if let Ok(numeric_id) = trimmed.parse::<i64>() {
        query = query.filter(col("slug").eq(trimmed) | col("id").eq(numeric_id));
    } else {
        query = query.filter(col("slug").eq(trimmed));
    }

    let Some(post) = query.first::<BlogRecord>().await? else {
        return Ok(not_found_response());
    };

    let mut related: Vec<BlogRecord> = if let Some(category) = post.category.as_deref() {
        db::table("blogs")
            .select(BLOG_COLUMNS)
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null())
            .filter(col("id").ne(post.id))
            .filter(col("category").eq(category))
            .order_by(col("published_at").desc())
            .order_by(col("id").desc())
            .limit(3)
            .get()
            .await?
    } else {
        Vec::new()
    };

    if related.is_empty() {
        related = db::table("blogs")
            .select(BLOG_COLUMNS)
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null())
            .filter(col("id").ne(post.id))
            .order_by(col("published_at").desc())
            .order_by(col("id").desc())
            .limit(3)
            .get()
            .await?;
    }

    let post_item = map_blog(post, use_bangla);
    let related_items: Vec<BlogItem> = related.into_iter().map(|item| map_blog(item, use_bangla)).collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Blog article details retrieved successfully",
        "data": {
            "post": post_item,
            "related": related_items,
        },
    }))
    .into_response())
}

pub async fn categories(request: Request) -> laravel::Result<Json<serde_json::Value>> {
    let use_bangla = is_bangla_locale(&request);

    let rows: Vec<BlogCategoryRow> = db::table("blogs")
        .select(["category", "category_bn"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;

    let data = aggregate_categories(rows, use_bangla);

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Blog categories retrieved successfully",
        "data": data,
    })))
}

fn not_found_response() -> Response {
    (
        StatusCode::NOT_FOUND,
        Json(serde_json::json!({
            "status": false,
            "message": "Blog article not found",
        })),
    )
        .into_response()
}

fn is_bangla_locale(request: &Request) -> bool {
    request
        .header("app-locale")
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .to_ascii_lowercase()
        .starts_with("bn")
}

fn parse_tags(raw: Option<&str>) -> Vec<String> {
    let Some(raw) = raw.map(str::trim).filter(|value| !value.is_empty()) else {
        return Vec::new();
    };

    serde_json::from_str::<Vec<String>>(raw).unwrap_or_default()
}

fn localized_text(english: Option<String>, bangla: Option<&str>, use_bangla: bool) -> Option<String> {
    if use_bangla {
        bangla
            .filter(|value| !value.trim().is_empty())
            .map(str::to_owned)
            .or(english)
    } else {
        english
    }
}

fn localized_seo_text(english: Option<String>, bangla: Option<&str>, use_bangla: bool) -> Option<String> {
    if use_bangla {
        bangla.filter(|value| !value.trim().is_empty()).map(str::to_owned)
    } else {
        english
    }
}

fn map_blog(record: BlogRecord, use_bangla: bool) -> BlogItem {
    let tags_en = parse_tags(record.tags.as_deref());
    let tags_bn = parse_tags(record.tags_bn.as_deref());
    let tags = if use_bangla && !tags_bn.is_empty() {
        tags_bn.clone()
    } else {
        tags_en
    };

    let title = localized_text(record.title, record.title_bn.as_deref(), use_bangla);
    let summary = localized_text(record.summary, record.summary_bn.as_deref(), use_bangla);
    let content = localized_text(record.content, record.content_bn.as_deref(), use_bangla);
    let category = localized_text(record.category, record.category_bn.as_deref(), use_bangla);
    let seo_title = localized_seo_text(record.seo_title, record.seo_title_bn.as_deref(), use_bangla);
    let seo_description = localized_seo_text(record.seo_description, record.seo_description_bn.as_deref(), use_bangla);

    BlogItem {
        id: record.id,
        title,
        title_bn: record.title_bn,
        slug: record.slug,
        summary,
        summary_bn: record.summary_bn,
        seo_title,
        seo_title_bn: record.seo_title_bn,
        seo_description,
        seo_description_bn: record.seo_description_bn,
        content,
        content_bn: record.content_bn,
        image_url: record.image_url,
        category,
        category_bn: record.category_bn,
        tags,
        tags_bn,
        author_name: record.author_name,
        author_avatar: record.author_avatar,
        reading_time: record.reading_time,
        views_count: record.views_count.unwrap_or(0),
        is_featured: record.is_featured.unwrap_or(0) != 0,
        status: record.status,
        published_at: record.published_at,
    }
}

fn aggregate_categories(rows: Vec<BlogCategoryRow>, use_bangla: bool) -> Vec<BlogCategoryCount> {
    let mut counts: HashMap<String, usize> = HashMap::new();
    for row in rows {
        let label = if use_bangla {
            row.category_bn
                .filter(|value| !value.trim().is_empty())
                .or(row.category)
        } else {
            row.category
        };
        if let Some(category) = label.filter(|value| !value.trim().is_empty()) {
            *counts.entry(category).or_insert(0) += 1;
        }
    }

    let mut result: Vec<BlogCategoryCount> = counts
        .into_iter()
        .map(|(category, count)| BlogCategoryCount { category, count })
        .collect();
    result.sort_by(|a, b| b.count.cmp(&a.count).then_with(|| a.category.cmp(&b.category)));
    result
}

#[cfg(test)]
mod tests {
    use super::{BlogCategoryRow, BlogRecord, aggregate_categories, map_blog};

    #[test]
    fn blog_localization_applies_bangla_fields_and_clears_missing_bangla_seo() {
        let item = map_blog(
            BlogRecord {
                id: 7,
                title: Some("Islamic Heritage".into()),
                title_bn: Some("ইসলামী ঐতিহ্য".into()),
                slug: "islamic-heritage".into(),
                summary: Some("Summary".into()),
                summary_bn: Some("".into()),
                seo_title: Some("SEO Title".into()),
                seo_title_bn: None,
                seo_description: Some("SEO Desc".into()),
                seo_description_bn: Some("এসইও বিবরণ".into()),
                content: Some("<p>Body</p>".into()),
                content_bn: Some("<p>মূল লেখা</p>".into()),
                image_url: None,
                category: Some("History".into()),
                category_bn: Some("ইতিহাস".into()),
                tags: Some("[\"history\"]".into()),
                tags_bn: Some("[\"ইতিহাস\"]".into()),
                author_name: Some("Editorial".into()),
                author_avatar: None,
                reading_time: Some(5),
                views_count: Some(42),
                is_featured: Some(1),
                status: 1,
                published_at: Some("2026-12-01 10:00:00".into()),
            },
            true,
        );

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["title"], "ইসলামী ঐতিহ্য");
        assert_eq!(json["summary"], "Summary");
        assert_eq!(json["content"], "<p>মূল লেখা</p>");
        assert_eq!(json["category"], "ইতিহাস");
        assert_eq!(json["tags"], serde_json::json!(["ইতিহাস"]));
        assert!(json["seo_title"].is_null());
        assert_eq!(json["seo_description"], "এসইও বিবরণ");
        assert_eq!(json["is_featured"], true);
    }

    #[test]
    fn blog_categories_aggregate_with_bangla_fallback_and_descending_count() {
        let categories = aggregate_categories(
            vec![
                BlogCategoryRow {
                    category: Some("History".into()),
                    category_bn: Some("ইতিহাস".into()),
                },
                BlogCategoryRow {
                    category: Some("History".into()),
                    category_bn: Some("ইতিহাস".into()),
                },
                BlogCategoryRow {
                    category: Some("Cinema".into()),
                    category_bn: None,
                },
            ],
            true,
        );

        assert_eq!(categories.len(), 2);
        assert_eq!(categories[0].category, "ইতিহাস");
        assert_eq!(categories[0].count, 2);
        assert_eq!(categories[1].category, "Cinema");
        assert_eq!(categories[1].count, 1);
    }
}
