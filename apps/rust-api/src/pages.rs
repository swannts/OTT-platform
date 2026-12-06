//! Public CMS page and FAQ endpoints backed by the existing Laravel tables.

use axum::{
    extract::{Path, Query, State},
    http::StatusCode,
    routing::get,
    Json, Router,
};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::FromRow;

use crate::{ApiError, AppState};

#[derive(Deserialize)]
struct ListQuery {
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct PageRow {
    id: u64,
    slug: String,
    name: String,
}

#[derive(FromRow)]
struct FaqRow {
    id: u64,
    question: String,
    answer: String,
    status: Option<i8>,
    created_by: Option<u32>,
    updated_by: Option<u32>,
    deleted_by: Option<u32>,
    created_at: Option<String>,
    updated_at: Option<String>,
    deleted_at: Option<String>,
    feature_media_id: Option<u64>,
    feature_file_name: Option<String>,
    feature_disk: Option<String>,
}

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/page-list", get(page_list))
        .route("/api/faq-list", get(faq_list))
        .route("/api/v3/pages/{slug}", get(page_details))
}

fn encode_path_segment(value: &str) -> String {
    let mut encoded = String::new();
    for byte in value.bytes() {
        if byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_' | b'.' | b'~') {
            encoded.push(byte as char);
        } else {
            encoded.push_str(&format!("%{byte:02X}"));
        }
    }
    encoded
}

fn page_resource(page: PageRow) -> Value {
    let frontend_url =
        std::env::var("FRONTEND_URL").unwrap_or_else(|_| "http://localhost:3000".to_owned());
    json!({
        "id": page.id,
        "slug": page.slug,
        "name": page.name,
        "url": format!("{}/pages/{}", frontend_url.trim_end_matches('/'), encode_path_segment(&page.slug)),
    })
}

async fn page_list(
    State(state): State<AppState>,
    Query(query): Query<ListQuery>,
) -> Result<Json<Value>, ApiError> {
    let per_page = query.per_page.unwrap_or(10);
    let page = query.page.unwrap_or(1);
    if per_page == 0 || per_page > i64::MAX as u64 || page == 0 {
        return Err(ApiError::BadRequest(
            "page and per_page must be positive integers",
        ));
    }
    let offset = page
        .saturating_sub(1)
        .checked_mul(per_page)
        .and_then(|value| i64::try_from(value).ok())
        .ok_or(ApiError::BadRequest("page is too large"))?;

    // Eloquent's default pagination has no explicit ordering.
    let pages: Vec<PageRow> = sqlx::query_as(
        "SELECT id, slug, name FROM pages WHERE status = 1 AND deleted_at IS NULL LIMIT ? OFFSET ?",
    )
    .bind(per_page as i64)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;
    let data: Vec<Value> = pages.into_iter().map(page_resource).collect();
    Ok(Json(
        json!({ "status": true, "message": "Page List", "data": data }),
    ))
}

async fn page_details(
    State(state): State<AppState>,
    Path(slug): Path<String>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let page: Option<PageRow> = sqlx::query_as(
        "SELECT id, slug, name FROM pages WHERE (slug = ? OR CAST(id AS CHAR) = ?) AND status = 1 AND deleted_at IS NULL LIMIT 1",
    )
    .bind(&slug)
    .bind(&slug)
    .fetch_optional(&state.pool)
    .await?;
    match page {
        Some(page) => Ok((
            StatusCode::OK,
            Json(json!({
                "status": true,
                "message": "Page details retrieved successfully",
                "data": page_resource(page),
            })),
        )),
        None => Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "status": false, "message": "Page not found." })),
        )),
    }
}

fn faq_resource(faq: FaqRow) -> Value {
    let feature_image = match (
        faq.feature_media_id,
        faq.feature_file_name,
        faq.feature_disk.as_deref(),
    ) {
        (Some(id), Some(file_name), Some("public")) => {
            let base =
                std::env::var("APP_URL").unwrap_or_else(|_| "http://localhost:8000".to_owned());
            let prefix = std::env::var("MEDIA_PREFIX").unwrap_or_default();
            let prefix = prefix.trim_matches('/');
            let path = if prefix.is_empty() {
                format!("{id}/{}", encode_path_segment(&file_name))
            } else {
                format!("{prefix}/{id}/{}", encode_path_segment(&file_name))
            };
            format!("{}/storage/{path}", base.trim_end_matches('/'))
        }
        _ => "https://dummyimage.com/600x300/cfcfcf/000000.png".to_owned(),
    };
    json!({
        "id": faq.id,
        "question": faq.question,
        "answer": faq.answer,
        "status": faq.status,
        "created_by": faq.created_by,
        "updated_by": faq.updated_by,
        "deleted_by": faq.deleted_by,
        "created_at": faq.created_at,
        "updated_at": faq.updated_at,
        "deleted_at": faq.deleted_at,
        "feature_image": feature_image,
    })
}

async fn faq_list(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    // Laravel accepts per_page here but does not paginate this endpoint.
    let faqs: Vec<FaqRow> = sqlx::query_as(
        "SELECT f.id, f.question, f.answer, f.status, f.created_by, f.updated_by, f.deleted_by, DATE_FORMAT(f.created_at, '%Y-%m-%dT%H:%i:%s.000000Z') AS created_at, DATE_FORMAT(f.updated_at, '%Y-%m-%dT%H:%i:%s.000000Z') AS updated_at, DATE_FORMAT(f.deleted_at, '%Y-%m-%dT%H:%i:%s.000000Z') AS deleted_at, m.id AS feature_media_id, m.file_name AS feature_file_name, m.disk AS feature_disk FROM faqs f LEFT JOIN media m ON m.id = (SELECT m2.id FROM media m2 WHERE m2.model_type = ? AND m2.model_id = f.id AND m2.collection_name = 'feature_image' ORDER BY m2.order_column, m2.id LIMIT 1) WHERE f.status = 1 AND f.deleted_at IS NULL",
    )
    .bind(r"Modules\FAQ\Models\FAQ")
    .fetch_all(&state.pool)
    .await?;
    let data: Vec<Value> = faqs.into_iter().map(faq_resource).collect();
    Ok(Json(
        json!({ "status": true, "message": "Faq List", "data": data }),
    ))
}
