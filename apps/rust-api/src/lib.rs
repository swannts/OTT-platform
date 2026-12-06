use axum::{
    http::StatusCode,
    response::{IntoResponse, Response},
    Json,
};
use serde_json::json;
use sqlx::MySqlPool;

pub mod admin_auth;
pub mod blogs;
pub mod branding;
pub mod castcrew;
pub mod catalog_movies;
pub mod genres;
pub mod live_categories;
pub mod marketing;
pub mod pages;
pub mod seo;
pub mod short_drama;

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
        .merge(blogs::router())
        .merge(genres::router())
        .merge(marketing::router())
        .merge(live_categories::router())
        .merge(pages::router())
        .merge(seo::router())
        .merge(short_drama::router())
        .with_state(state)
}
