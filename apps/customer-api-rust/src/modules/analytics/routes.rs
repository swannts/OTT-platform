use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use crate::http::handlers::{analytics_batch, analytics_identity, visitor_analytics};

pub(crate) fn routes(route: &mut Router) {
    route
        .post("/v3/analytics/anonymous-identity", analytics_identity::issue)
        .middleware(Throttle::per_minute(30));
    route
        .post("/v3/analytics/events", visitor_analytics::store)
        .middleware(Throttle::per_minute(120));
    route
        .post("/v3/analytics/events/batch", analytics_batch::store)
        .middleware(Throttle::per_minute(120));
}
