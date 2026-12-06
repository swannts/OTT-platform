pub mod session;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    session::router()
}
