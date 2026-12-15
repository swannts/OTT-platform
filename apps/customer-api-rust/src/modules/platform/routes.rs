use laravel::prelude::Router;

use super::handlers::{banners, blogs, faqs, image_blurhash, onboarding, pages, short_drama, site_config};
use crate::modules::catalog::handlers::{coming_soon, content_details};

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/banner-data", banners::index);
    route.get("/v3/coming-soon", coming_soon::index);
    route.get("/coming-soon", coming_soon::index);
    route.get("/v3/faqs", faqs::index);
    route.get("/faq-list", faqs::index);
    route.get("/v3/pages/{slug}", pages::show);
    route.get("/page-list", pages::index);
    route.get("/onboarding-data-list", onboarding::index);
    route.get("/v3/blogs", blogs::index);
    route.get("/v3/blogs/{slug}", blogs::show);
    route.get("/v3/blog-categories", blogs::categories);
    route.get("/v3/branding", site_config::branding);
    route.get("/v3/seo-settings", site_config::seo_settings);
    route.get("/v3/app-configuration", site_config::app_configuration);
    route.get("/app-configuration", site_config::app_configuration);
    route.get("/v3/platform-runtime", site_config::runtime_config);
    route.get("/v3/image-blurhash", image_blurhash::show);
    route.get("/short-drama-config", short_drama::show);
    route.get("/v3/content-details", content_details::show);
}
