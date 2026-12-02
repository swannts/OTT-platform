use crate::{domains::{blogs, onboarding, pages, shorts}, AppState};
use axum::{routing::get, Router};

pub fn api(state: AppState) -> Router {
    Router::new()
        .route("/api/onboarding-data-list", get(onboarding::index))
        .route("/api/page-list", get(pages::index))
        .route("/api/v3/pages/{slug}", get(pages::details))
        .route("/api/v3/blog-categories", get(blogs::categories))
        .route("/api/v3/blogs", get(blogs::index))
        .route("/api/v3/blogs/{key}", get(blogs::show))
        .route("/api/short-drama-config", get(shorts::config))
        .with_state(state)
}
