use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use crate::http::handlers::customer_ads;

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/ads/display", customer_ads::display);
    route
        .post("/v3/ads/events", customer_ads::event)
        .middleware(Throttle::per_minute(120));
}
