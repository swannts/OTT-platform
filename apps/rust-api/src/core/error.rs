use axum::{
    http::StatusCode,
    response::{IntoResponse, Response},
    Json,
};
use serde_json::json;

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
