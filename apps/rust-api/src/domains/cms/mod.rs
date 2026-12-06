pub mod blogs;
pub mod branding;
pub mod pages;
pub mod seo;
pub mod short_drama;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    Router::new()
        .merge(branding::router())
        .merge(blogs::router())
        .merge(pages::router())
        .merge(seo::router())
        .merge(short_drama::router())
}
