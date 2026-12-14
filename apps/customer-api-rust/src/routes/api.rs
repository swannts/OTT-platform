use laravel::prelude::*;

use crate::{http::openapi, modules};

/// Compose the public customer API from its owning business modules.
pub fn routes(route: &mut Router) {
    route.get("/openapi.json", openapi::document);
    route.get("/docs", openapi::swagger_ui);

    modules::authentication::routes::routes(route);
    modules::catalog::routes::routes(route);
    modules::platform::routes::routes(route);
    modules::homepage::routes::routes(route);
    modules::search::routes::routes(route);
    modules::engagement::routes::routes(route);
    modules::playback::routes::routes(route);
    modules::customer::routes::routes(route);
    modules::notifications::routes::routes(route);
    modules::live_tv::routes::routes(route);
    modules::commerce::routes::routes(route);
    modules::billing::routes::routes(route);
    modules::privacy::routes::routes(route);
    modules::marketing::routes::routes(route);
    modules::advertising::routes::routes(route);
    modules::analytics::routes::routes(route);

    route.get("/version", async || {
        Json(serde_json::json!({
            "service": "customer-api-rust",
            "framework": laravel::VERSION,
        }))
    });
}
