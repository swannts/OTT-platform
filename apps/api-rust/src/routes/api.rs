use laravel::prelude::*;

use crate::http::handlers::{
    banners, blogs, cast_crew, catalog, coming_soon, commercial, content_details, dashboard, episodes, faqs, genres,
    homepage, homepage_experiments, image_blurhash, live_tv, marketing, pages, reviews, search, short_drama,
    site_config, videos,
};
use crate::http::openapi;

pub fn routes(route: &mut Router) {
    route.get("/openapi.json", openapi::document);
    route.get("/docs", openapi::swagger_ui);
    route.get("/v3/movie-list", catalog::movies);
    route.get("/v3/tvshow-list", catalog::tv_shows);
    route.get("/v3/content-list", catalog::content_list);
    route.get("/v3/video-list", videos::index);
    route.get("/v3/banner-data", banners::index);
    route.get("/v3/coming-soon", coming_soon::index);
    route.get("/v3/get-search-data", search::index);
    route.get("/v3/get-search", search::index);
    route.get("/get-rating", reviews::index);
    route.get("/genre-list", genres::index);
    route.get("/castcrew-list", cast_crew::index);
    route.get("/v3/cast-details", cast_crew::show);
    route.get("/v3/episode-list", episodes::index);
    route.get("/v3/faqs", faqs::index);
    route.get("/v3/pages/{slug}", pages::show);
    route.get("/v3/blogs", blogs::index);
    route.get("/v3/blogs/{slug}", blogs::show);
    route.get("/v3/blog-categories", blogs::categories);
    route.get("/v3/marketing/featured-collections", marketing::featured_collections);
    route.get("/v3/marketing/campaigns/{slug}", marketing::landing);
    route.get("/v3/branding", site_config::branding);
    route.get("/v3/seo-settings", site_config::seo_settings);
    route.get("/v3/app-configuration", site_config::app_configuration);
    route.get("/v3/platform-runtime", site_config::runtime_config);
    route.get("/v3/homepage-config", homepage::show);
    route.get("/v3/homepage/experiment", homepage_experiments::show);
    route.get("/v3/image-blurhash", image_blurhash::show);
    route.get("/short-drama-config", short_drama::show);
    route.get("/v3/content-details", content_details::show);
    route.get("/v3/dashboard-detail", dashboard::detail);
    route.get("/v3/dashboard-detail-data", dashboard::detail_data);
    route.get("/v3/livetv-dashboard", live_tv::dashboard);
    route.get("/v3/livetv-details", live_tv::show);
    route.get("/livetv-details", live_tv::show);
    route.get("/live-tv/schedules", live_tv::schedules);
    route.get("/v3/live-tv/schedules", live_tv::schedules);
    route.get("/v3/subscription/plans", commercial::plans);
    route.get("/v3/payment-methods", commercial::payment_methods);

    route.get("/version", async || {
        Json(serde_json::json!({
            "service": "customer-api-rust",
            "framework": laravel::VERSION,
        }))
    });
    route.fallback(crate::http::handlers::customer_proxy::forward);
}
