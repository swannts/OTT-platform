use laravel::prelude::Router;

use crate::modules::homepage::handlers::{dashboard, homepage, homepage_experiments};

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/homepage-config", homepage::show);
    route.get("/v3/homepage/experiment", homepage_experiments::show);
    route.get("/v3/dashboard-detail", dashboard::detail);
    route.get("/v3/dashboard-detail-data", dashboard::detail_data);
}
