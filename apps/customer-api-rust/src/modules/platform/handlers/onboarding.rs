use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct OnboardingFilters {
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow)]
struct OnboardingRecord {
    id: i64,
    title: Option<String>,
    description: Option<String>,
    file_url: Option<String>,
    status: i64,
}

#[derive(Serialize)]
struct OnboardingItem {
    id: i64,
    title: Option<String>,
    description: Option<String>,
    image: Option<String>,
    status: i64,
}

pub async fn index(Query(filters): Query<OnboardingFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let records: Vec<OnboardingRecord> = db::table("onboardings")
        .select(["id", "title", "description", "file_url", "status"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .paginate::<OnboardingRecord>(per_page)
        .await?
        .into_items();

    let items = records
        .into_iter()
        .map(|record| OnboardingItem {
            id: record.id,
            title: record.title,
            description: record.description,
            image: public_asset_url(record.file_url, "onboarding", "image"),
            status: record.status,
        })
        .collect::<Vec<_>>();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Onboarding list",
        "data": items,
    })))
}
