pub mod auth;
pub mod marketing_audit;
pub mod marketing_public;
pub mod notifications_settings;
pub mod ops_support;
pub mod rbac;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    Router::new()
        .merge(auth::router())
        .merge(rbac::router())
        .merge(marketing_public::router())
        .merge(marketing_audit::router())
        .merge(ops_support::router())
        .merge(notifications_settings::router())
}
