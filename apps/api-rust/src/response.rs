use axum::{http::StatusCode, response::{IntoResponse, Response}, Json};
use serde::Serialize;

#[derive(Serialize)]
pub struct Envelope<T> {
    status: bool,
    message: &'static str,
    #[serde(skip_serializing_if = "Option::is_none")]
    data: Option<T>,
}

pub fn success<T>(data: T, message: &'static str) -> Json<Envelope<T>> {
    Json(Envelope { status: true, message, data: Some(data) })
}

pub enum ApiError {
    PageMissing,
    BlogMissing,
    Database(sqlx::Error),
}

impl From<sqlx::Error> for ApiError {
    fn from(error: sqlx::Error) -> Self { Self::Database(error) }
}

impl IntoResponse for ApiError {
    fn into_response(self) -> Response {
        let (status, message) = match self {
            Self::PageMissing => (StatusCode::NOT_FOUND, "Page not found."),
            Self::BlogMissing => (StatusCode::NOT_FOUND, "Blog article not found"),
            Self::Database(error) => {
                eprintln!("Database operation failed: {error}");
                (StatusCode::INTERNAL_SERVER_ERROR, "Server Error")
            }
        };
        (status, Json(Envelope::<()> { status: false, message, data: None })).into_response()
    }
}
