use axum::{
    http::StatusCode,
    response::{IntoResponse, Response},
    Json,
};
use serde_json::json;
use sqlx::MySqlPool;

pub mod admin_auth;
pub mod admin_marketing_audit;
pub mod admin_rbac;
pub mod blogs;
pub mod branding;
pub mod castcrew;
pub mod catalog_movies;
pub mod customer_auth;
pub mod dashboard;
pub mod entertainment;
pub mod genres;
pub mod live_categories;
pub mod livetv;
pub mod marketing;
pub mod media_admin;
pub mod notifications_settings;
pub mod ops_support;
pub mod pages;
pub mod payments;
pub mod playback;
pub mod search_engagement;
pub mod seo;
pub mod shared;
pub mod short_drama;
pub mod subscriptions;
pub mod tv_auth;
pub mod users_profiles;
pub mod webhooks;

#[derive(Clone)]
pub struct AppState {
    pub pool: MySqlPool,
}

#[derive(Debug, thiserror::Error)]
pub enum ApiError {
    #[error("resource not found")]
    NotFound,
    #[error("invalid request: {0}")]
    BadRequest(&'static str),
    #[error("Unauthenticated.")]
    Unauthorized,
    #[error("Forbidden.")]
    Forbidden,
    #[error("conflict: {0}")]
    Conflict(&'static str),
    #[error("database operation failed")]
    Database(#[from] sqlx::Error),
}

impl IntoResponse for ApiError {
    fn into_response(self) -> Response {
        let status = match self {
            Self::NotFound => StatusCode::NOT_FOUND,
            Self::BadRequest(_) => StatusCode::UNPROCESSABLE_ENTITY,
            Self::Unauthorized => StatusCode::UNAUTHORIZED,
            Self::Forbidden => StatusCode::FORBIDDEN,
            Self::Conflict(_) => StatusCode::CONFLICT,
            Self::Database(_) => StatusCode::SERVICE_UNAVAILABLE,
        };
        if let Self::Database(ref error) = self {
            tracing::error!(?error, "database request failed");
        }
        (status, Json(json!({ "message": self.to_string() }))).into_response()
    }
}

pub fn router(state: AppState) -> axum::Router {
    axum::Router::new()
        .route("/up", axum::routing::get(|| async { StatusCode::OK }))
        .merge(branding::router())
        .merge(castcrew::router())
        .merge(admin_auth::router())
        .merge(admin_rbac::router())
        .merge(admin_marketing_audit::router())
        .merge(blogs::router())
        .merge(customer_auth::router())
        .merge(users_profiles::router())
        .merge(genres::router())
        .merge(marketing::router())
        .merge(live_categories::router())
        .merge(livetv::router())
        .merge(pages::router())
        .merge(seo::router())
        .merge(short_drama::router())
        .merge(entertainment::router())
        .merge(dashboard::router())
        .merge(search_engagement::router())
        .merge(payments::router())
        .merge(subscriptions::router())
        .merge(webhooks::router())
        .merge(playback::router())
        .merge(tv_auth::router())
        .merge(media_admin::router())
        .merge(ops_support::router())
        .merge(notifications_settings::router())
        .with_state(state)
}
