use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use crate::http::handlers::{customer_privacy_export, customer_privacy_requests};

pub(crate) fn routes(route: &mut Router) {
    route.get("/me/privacy-requests", customer_privacy_requests::index);
    route.get("/me/privacy-requests/{request_id}/export", customer_privacy_export::download);
    route
        .post("/me/privacy-requests", customer_privacy_requests::store)
        .middleware(Throttle::per_minute(5));
}
