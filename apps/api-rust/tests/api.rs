use laravel::testing::prelude::*;

#[laravel::test]
async fn the_api_reports_laravels_version(app: Application) {
    app.get("/api/version").await.assert_ok().assert_json(json!({
        "service": "customer-api-rust",
        "framework": laravel::VERSION,
    }));
}

#[laravel::test]
async fn the_service_exposes_a_health_endpoint(app: Application) {
    app.get("/up").await.assert_ok();
}

#[laravel::test]
async fn the_customer_proxy_does_not_forward_admin_routes(app: Application) {
    app.get("/api/admin/users").await.assert_status(404);
}

#[laravel::test]
async fn blurhash_requires_a_public_storage_image_url(app: Application) {
    app.get("/api/v3/image-blurhash")
        .await
        .assert_status(404)
        .assert_json(json!({
            "message": "Only public storage images are supported.",
        }));
}

#[laravel::test]
async fn short_drama_config_is_disabled_when_php_addon_is_unavailable(app: Application) {
    app.get("/api/short-drama-config").await.assert_ok().assert_json(json!({
        "status": true,
        "message": "Short Drama config loaded",
        "data": {
            "feature_name": "Shorts",
            "feature_icon": null,
            "is_active": false,
        },
    }));
}

#[laravel::test]
async fn the_openapi_document_and_swagger_ui_are_available(app: Application) {
    app.get("/api/openapi.json")
        .await
        .assert_ok()
        .assert_json_path("openapi", "3.1.0")
        .assert_json_path("paths./api/v3/movie-list.get.summary", "List published movies")
        .assert_json_path(
            "paths./api/short-drama-config.get.summary",
            "Get mobile short-drama feature configuration",
        )
        .assert_json_path(
            "paths./api/v3/content-list.get.summary",
            "List public catalog content with filters",
        )
        .assert_json_path(
            "paths./api/v3/content-details.get.summary",
            "Get public catalog item metadata",
        )
        .assert_json_path(
            "paths./api/v3/dashboard-detail.get.summary",
            "Get public dashboard sections",
        )
        .assert_json_path(
            "paths./api/v3/dashboard-detail-data.get.summary",
            "Get public discovery dashboard sections",
        )
        .assert_json_path("paths./api/v3/tvshow-list.get.summary", "List published TV shows")
        .assert_json_path("paths./api/genre-list.get.summary", "List published genres")
        .assert_json_path("paths./api/castcrew-list.get.summary", "List cast and crew members")
        .assert_json_path(
            "paths./api/v3/cast-details.get.summary",
            "Get public cast or crew details",
        )
        .assert_json_path("paths./api/v3/episode-list.get.summary", "List published episodes")
        .assert_json_path("paths./api/v3/faqs.get.summary", "List public FAQs")
        .assert_json_path(
            "paths./api/v3/pages/{slug}.get.summary",
            "Get published CMS page by slug or ID",
        )
        .assert_json_path("paths./api/v3/blogs.get.summary", "List published blog articles")
        .assert_json_path(
            "paths./api/v3/blogs/{slug}.get.summary",
            "Get published blog article details and related posts",
        )
        .assert_json_path(
            "paths./api/v3/blog-categories.get.summary",
            "List published blog categories with counts",
        )
        .assert_json_path(
            "paths./api/v3/marketing/featured-collections.get.summary",
            "List published featured collections",
        )
        .assert_json_path(
            "paths./api/v3/marketing/campaigns/{slug}.get.summary",
            "Get a published marketing landing page",
        )
        .assert_json_path(
            "paths./api/v3/branding.get.summary",
            "Get public platform branding metadata",
        )
        .assert_json_path("paths./api/v3/seo-settings.get.summary", "Get public SEO metadata")
        .assert_json_path(
            "paths./api/v3/app-configuration.get.summary",
            "Get public app configuration",
        )
        .assert_json_path(
            "paths./api/v3/platform-runtime.get.summary",
            "Get public runtime configuration",
        )
        .assert_json_path(
            "paths./api/v3/homepage-config.get.summary",
            "Get localized public homepage layout and curated content",
        )
        .assert_json_path(
            "paths./api/v3/homepage/experiment.get.summary",
            "Get anonymous homepage experiment assignment",
        )
        .assert_json_path(
            "paths./api/v3/video-list.get.summary",
            "List published standalone videos",
        )
        .assert_json_path(
            "paths./api/v3/banner-data.get.summary",
            "List currently visible banners",
        )
        .assert_json_path(
            "paths./api/v3/coming-soon.get.summary",
            "List upcoming published releases",
        )
        .assert_json_path(
            "paths./api/v3/get-search-data.get.summary",
            "Search published catalog across movies, series, videos, episodes, and Live TV",
        )
        .assert_json_path("paths./api/v3/get-search.get.summary", "Search public customer catalog")
        .assert_json_path("paths./api/get-rating.get.summary", "List public customer reviews")
        .assert_json_path(
            "paths./api/v3/livetv-dashboard.get.summary",
            "Get public Live TV categories and channels metadata",
        )
        .assert_json_path(
            "paths./api/v3/livetv-details.get.summary",
            "Get public Live TV channel metadata",
        )
        .assert_json_path(
            "paths./api/v3/live-tv/schedules.get.summary",
            "List upcoming and active public Live TV program schedules (v3)",
        )
        .assert_json_path(
            "paths./api/v3/subscription/plans.get.summary",
            "List active public subscription plans",
        )
        .assert_json_path(
            "paths./api/v3/payment-methods.get.summary",
            "Get public SSLCOMMERZ payment gateway availability",
        )
        .assert_json_path(
            "paths./api/v3/image-blurhash.get.summary",
            "Generate a blurhash for a public storage image",
        )
        .assert_json_path("paths./api/version.get.summary", "Get service and framework versions")
        .assert_json_path("paths./up.get.summary", "Check service health");

    app.get("/api/docs")
        .await
        .assert_ok()
        .assert_header_contains("content-type", "text/html")
        .assert_see("SwaggerUIBundle")
        .assert_see("/api/openapi.json");
}

#[laravel::test]
async fn generic_content_list_requires_a_type(app: Application) {
    app.get("/api/v3/content-list")
        .await
        .assert_status(400)
        .assert_json(json!({
            "status": false,
            "message": "Type parameter is required.",
        }));
}

#[laravel::test]
async fn empty_search_query_returns_php_compatible_v3_envelope(app: Application) {
    app.get("/api/v3/get-search-data").await.assert_ok().assert_json(json!({
        "status": true,
        "message": "Search list",
        "data": null,
        "movieList": [],
        "tvshowList": [],
        "videoList": [],
        "seasonList": [],
        "episodeList": [],
        "channelList": [],
        "actors_list": [],
        "directors_list": [],
    }));

    app.get("/api/v3/get-search")
        .await
        .assert_ok()
        .assert_json_path("message", "Search list");
}
