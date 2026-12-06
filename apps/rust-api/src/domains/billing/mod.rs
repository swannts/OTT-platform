pub mod payments;
pub mod subscriptions;
pub mod webhooks;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    Router::new()
        .merge(payments::router())
        .merge(subscriptions::router())
        .merge(webhooks::router())
}
