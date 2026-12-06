pub mod customer;
pub mod tv_qr;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    Router::new()
        .merge(customer::router())
        .merge(tv_qr::router())
}
