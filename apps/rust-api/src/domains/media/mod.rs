pub mod admin;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    admin::router()
}
