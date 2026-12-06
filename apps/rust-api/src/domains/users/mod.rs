pub mod profiles;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    profiles::router()
}
