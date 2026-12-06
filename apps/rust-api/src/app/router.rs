use axum::{http::StatusCode, Router};

use crate::{core::AppState, domains};

pub fn router(state: AppState) -> Router {
    Router::new()
        .route("/up", axum::routing::get(|| async { StatusCode::OK }))
        .merge(domains::auth::router())
        .merge(domains::users::router())
        .merge(domains::catalog::router())
        .merge(domains::cms::router())
        .merge(domains::billing::router())
        .merge(domains::playback::router())
        .merge(domains::media::router())
        .merge(domains::admin::router())
        .with_state(state)
}
