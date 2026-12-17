use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;

#[derive(db::FromRow)]
struct PageRecord {
    id: i64,
    slug: String,
    name: Option<String>,
    name_bn: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
}

#[derive(Serialize)]
struct PageDetail {
    id: i64,
    slug: String,
    name: Option<String>,
    name_bn: Option<String>,
    description: String,
    description_bn: Option<String>,
    url: String,
}

#[derive(Serialize)]
struct PageListItem {
    id: i64,
    slug: String,
    name: Option<String>,
    url: String,
}

#[laravel::query]
pub struct PageFilters {
    #[default = 10]
    pub per_page: u32,
}

pub async fn index(Query(filters): Query<PageFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let frontend_url = std::env::var("FRONTEND_URL").unwrap_or_default();
    let items = db::table("pages")
        .select(["id", "slug", "name", "name_bn", "description", "description_bn"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .paginate::<PageRecord>(per_page)
        .await?
        .into_items()
        .into_iter()
        .map(|page| {
            let url = format!("{}/pages/{}", frontend_url.trim_end_matches('/'), page.slug);
            PageListItem {
                id: page.id,
                slug: page.slug,
                name: page.name,
                url,
            }
        })
        .collect::<Vec<_>>();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Page List",
        "data": items,
    })))
}

pub async fn show(Params(slug): Params<String>) -> laravel::Result<Response> {
    let trimmed = slug.trim();
    if trimmed.is_empty() {
        return Ok(not_found_response());
    }

    let mut query = db::table("pages")
        .select(["id", "slug", "name", "name_bn", "description", "description_bn"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());

    if let Ok(numeric_id) = trimmed.parse::<i64>() {
        query = query.filter(col("slug").eq(trimmed) | col("id").eq(numeric_id));
    } else {
        query = query.filter(col("slug").eq(trimmed));
    }

    let Some(record) = query.first::<PageRecord>().await? else {
        return Ok(not_found_response());
    };

    let frontend_url = std::env::var("FRONTEND_URL").unwrap_or_default();
    let detail = build_page_detail(record, &frontend_url);

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Page details retrieved successfully",
        "data": detail,
    }))
    .into_response())
}

fn not_found_response() -> Response {
    (
        StatusCode::NOT_FOUND,
        Json(serde_json::json!({
            "status": false,
            "message": "Page not found.",
        })),
    )
        .into_response()
}

fn build_page_detail(record: PageRecord, frontend_url: &str) -> PageDetail {
    let base = frontend_url.trim_end_matches('/');
    let url = format!("{base}/pages/{}", record.slug);

    PageDetail {
        id: record.id,
        slug: record.slug,
        name: record.name,
        name_bn: record.name_bn,
        description: ammonia::clean(record.description.as_deref().unwrap_or("")),
        description_bn: record.description_bn.as_deref().map(ammonia::clean),
        url,
    }
}

#[cfg(test)]
mod tests {
    use super::{PageRecord, build_page_detail};

    #[test]
    fn page_detail_sanitizes_html_and_builds_frontend_url() {
        let detail = build_page_detail(
            PageRecord {
                id: 4,
                slug: "privacy-policy".into(),
                name: Some("Privacy Policy".into()),
                name_bn: Some("গোপনীয়তা নীতি".into()),
                description: Some("<p>Safe</p><script>alert(1)</script>".into()),
                description_bn: Some("<p>নিরাপদ</p><img src=x onerror=alert(1)>".into()),
            },
            "https://noorcinema.com/",
        );

        let json = serde_json::to_value(detail).unwrap();
        assert_eq!(json["id"], 4);
        assert_eq!(json["slug"], "privacy-policy");
        assert_eq!(json["name"], "Privacy Policy");
        assert_eq!(json["name_bn"], "গোপনীয়তা নীতি");
        assert_eq!(json["description"], "<p>Safe</p>");
        assert_eq!(json["description_bn"], "<p>নিরাপদ</p><img src=\"x\">");
        assert_eq!(json["url"], "https://noorcinema.com/pages/privacy-policy");
    }
}
