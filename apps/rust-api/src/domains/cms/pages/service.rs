//! Public CMS page and FAQ endpoints backed by the existing Laravel tables.

use sqlx::MySqlPool;

use crate::ApiError;

use super::{
    models::{FaqResource, FaqRow, ListQuery, PageResource, PageRow},
    repository,
};

pub async fn get_page_list(
    pool: &MySqlPool,
    query: ListQuery,
) -> Result<Vec<PageResource>, ApiError> {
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

    let pages = repository::list_pages(pool, per_page as i64, offset).await?;
    Ok(pages.into_iter().map(page_resource).collect())
}

pub async fn get_page_details(
    pool: &MySqlPool,
    slug: &str,
) -> Result<Option<PageResource>, ApiError> {
    let page = repository::find_page_by_slug_or_id(pool, slug).await?;
    Ok(page.map(page_resource))
}

pub async fn get_faq_list(pool: &MySqlPool) -> Result<Vec<FaqResource>, ApiError> {
    let faqs = repository::list_faqs(pool, r"Modules\FAQ\Models\FAQ").await?;
    Ok(faqs.into_iter().map(faq_resource).collect())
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

fn page_resource(page: PageRow) -> PageResource {
    let frontend_url =
        std::env::var("FRONTEND_URL").unwrap_or_else(|_| "http://localhost:3000".to_owned());
    let url = format!(
        "{}/pages/{}",
        frontend_url.trim_end_matches('/'),
        encode_path_segment(&page.slug)
    );
    PageResource {
        id: page.id,
        slug: page.slug,
        name: page.name,
        url,
    }
}

fn faq_resource(faq: FaqRow) -> FaqResource {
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

    FaqResource {
        id: faq.id,
        question: faq.question,
        answer: faq.answer,
        status: faq.status,
        created_by: faq.created_by,
        updated_by: faq.updated_by,
        deleted_by: faq.deleted_by,
        created_at: faq.created_at,
        updated_at: faq.updated_at,
        deleted_at: faq.deleted_at,
        feature_image,
    }
}
