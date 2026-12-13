use laravel::prelude::*;
use laravel::view::Html;
use serde_json::{Value, json};

pub async fn document() -> Json<Value> {
    Json(json!({
        "openapi": "3.1.0",
        "info": {
            "title": "OTT Customer API",
            "version": env!("CARGO_PKG_VERSION"),
            "description": "Native Rust handlers serve public read endpoints. Other customer API routes are streamed to the existing PHP API, which remains authoritative for authentication, entitlements, payments, writes, and playback authorization. Admin routes are not exposed by this service."
        },
        "servers": [{ "url": "/", "description": "Current service origin" }],
        "tags": [
            { "name": "Catalog", "description": "Published movie, TV show, video, episode, banner, coming-soon, and search endpoints" },
            { "name": "Genres", "description": "Published catalog genres" },
            { "name": "Cast and crew", "description": "People and their public catalog details" },
            { "name": "Content & CMS", "description": "Public CMS pages, blogs, FAQs, branding, and SEO metadata" },
            { "name": "Live TV", "description": "Public Live TV metadata and broadcast schedules (no private stream origins)" },
            { "name": "Commercial", "description": "Public subscription plans and non-secret payment gateway availability" },
            { "name": "Images", "description": "Public image placeholder generation" },
            { "name": "Help", "description": "Public, localized help content" },
            { "name": "Service", "description": "Service metadata and health" }
        ],
        "paths": {
            "/api/short-drama-config": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "Get mobile short-drama feature configuration",
                    "description": "Returns an inactive Shorts fallback unless the PHP add-on is registered and its module files are present. When installed, the public feature name, icon, and active flag come from PHP settings.",
                    "responses": { "200": json_response("Short-drama feature settings.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/dashboard-detail": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "Get public dashboard sections",
                    "description": "Returns localized curated public sections, public languages, and active homepage ads. Continue watching and user-specific access state are omitted or empty.",
                    "parameters": [query_parameter("locale", "string", false, "Response locale: en or bn. app-locale/Accept-Language take precedence.")],
                    "responses": { "200": json_response("Public dashboard sections.", json!({"type":"object"})) }
                }
            },
            "/api/v3/dashboard-detail-data": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "Get public discovery dashboard sections",
                    "description": "Returns localized curated public discovery sections for channels, shows, languages, personalities, free movies, genres, and videos. Personalized recommendations, watch history, and entitlement state are not returned.",
                    "parameters": [
                        query_parameter("locale", "string", false, "Response locale: en or bn. app-locale/Accept-Language take precedence."),
                        query_parameter("page", "integer", false, "Pay-per-view list page (default 1)."),
                        query_parameter("per_page", "integer", false, "Pay-per-view page size, clamped to 1–100 (default 20).")
                    ],
                    "responses": { "200": json_response("Public discovery dashboard sections.", json!({"type":"object"})) }
                }
            },
            "/api/v3/content-details": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "Get public catalog item metadata",
                    "description": "Returns published catalog metadata and public cast, director, and subtitle metadata. Playback URLs, entitlement decisions, user state, reviews, and personalized recommendations remain PHP-owned.",
                    "parameters": [
                        query_parameter("id", "string", true, "Catalog item ID."),
                        query_parameter("type", "string", true, "Catalog type: movie, tvshow, episode, or video.")
                    ],
                    "responses": {
                        "200": json_response("Public catalog metadata.", json!({ "type": "object" })),
                        "400": error_response("The id or type parameter is missing or unsupported."),
                        "404": error_response("The published catalog item was not found.")
                    }
                }
            },
            "/api/v3/movie-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List published movies",
                    "description": "Returns published movies whose release date is today or earlier, plus movies without a release date.",
                    "parameters": catalog_parameters(false),
                    "responses": public_list_responses("movie")
                }
            },
            "/api/v3/tvshow-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List published TV shows",
                    "description": "Returns published TV shows whose release date is today or earlier. The response includes cursor pagination metadata.",
                    "parameters": catalog_parameters(true),
                    "responses": public_list_responses("tvshow")
                }
            },
            "/api/v3/content-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List public catalog content with filters",
                    "description": "Supports movie, latest-movie, tvshow, video, episode, channel, configured public custom sections, and aggregate ranking feeds with the mobile PosterDataModel response shape. Per-user access, likes, watch state, downloads, and playback grants remain PHP-owned.",
                    "parameters": [
                        query_parameter("type", "string", false, "movie, latest_movie, latest-movies, tvshow, video, episode, channel, popular-movies, popular-tv-shows, most-watched-videos, top-rated-movies, based-on-likes, trending-movies, or a configured section slug."),
                        query_parameter("content_type", "string", false, "Alias for type."),
                        query_parameter("search", "string", false, "Filter by English or Bangla title."),
                        query_parameter("genre_id", "string", false, "Filter by genre ID."),
                        query_parameter("language", "string", false, "Filter by language."),
                        query_parameter("actor_id", "string", false, "Filter by associated actor ID."),
                        query_parameter("director_id", "string", false, "Filter by associated director ID."),
                        query_parameter("is_restricted", "integer", false, "Filter by restriction flag (0 or 1)."),
                        query_parameter("is_released", "integer", false, "When 1, exclude unreleased content."),
                        query_parameter("page", "integer", false, "Page number for configured custom sections (default 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": {
                        "200": json_response("Filtered public catalog items.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("A supported type parameter is required.")
                    }
                }
            },
            "/api/genre-list": {
                "get": {
                    "tags": ["Genres"],
                    "summary": "List published genres",
                    "parameters": [
                        query_parameter("search", "string", false, "Filter by English genre name."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10)."),
                        query_parameter("page", "integer", false, "Paginator page number (default 1).")
                    ],
                    "responses": paginated_resource_response("Genres list", "Genre")
                }
            },
            "/api/castcrew-list": {
                "get": {
                    "tags": ["Cast and crew"],
                    "summary": "List cast and crew members",
                    "parameters": [
                        query_parameter("search", "string", false, "Filter by name."),
                        query_parameter("type", "string", false, "Filter by the stored cast/crew type."),
                        query_parameter("entertainment_id", "string", false, "Filter to people associated with this catalog item; `all` disables this filter."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10)."),
                        query_parameter("page", "integer", false, "Paginator page number (default 1).")
                    ],
                    "responses": paginated_resource_response("Cast and crew list", "CastCrewMember")
                }
            },
            "/api/v3/cast-details": {
                "get": {
                    "tags": ["Cast and crew"],
                    "summary": "Get public cast or crew details",
                    "parameters": [
                        query_parameter("id", "string", true, "Cast/crew record ID."),
                        query_parameter("type", "string", true, "Stored cast/crew type; must match the record.")
                    ],
                    "responses": {
                        "200": json_response("Public person details.", json!({ "$ref": "#/components/schemas/CastCrewDetailsEnvelope" })),
                        "400": error_response("The required id or type query parameter is missing."),
                        "404": error_response("No matching cast/crew record exists.")
                    }
                }
            },
            "/api/v3/episode-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List published episodes",
                    "description": "Returns episode metadata for published TV shows. Playback sources and entitlement data are intentionally excluded.",
                    "parameters": [
                        query_parameter("tvshow_id", "string", false, "Filter by TV show ID; tv_show_id is accepted as an alias."),
                        query_parameter("season_id", "string", false, "Filter by season ID."),
                        query_parameter("search", "string", false, "Filter by episode name."),
                        query_parameter("is_restricted", "integer", false, "Filter by restriction flag (0 or 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10)."),
                        query_parameter("page", "integer", false, "Paginator page number (default 1).")
                    ],
                    "responses": paginated_resource_response("Published episodes", "Episode")
                }
            },
            "/api/v3/faqs": {
                "get": {
                    "tags": ["Help"],
                    "summary": "List public FAQs",
                    "description": "Returns up to 100 active, non-deleted FAQs. app-locale takes precedence over Accept-Language; Bangla content falls back to English.",
                    "parameters": [
                        { "name": "app-locale", "in": "header", "required": false, "schema": { "type": "string" }, "description": "Preferred application locale, such as bn." },
                        { "name": "Accept-Language", "in": "header", "required": false, "schema": { "type": "string" }, "description": "Fallback locale header." }
                    ],
                    "responses": {
                        "200": json_response("Localized public FAQs.", json!({
                            "type": "object", "required": ["status", "data"],
                            "properties": { "status": { "type": "boolean" }, "data": { "type": "array", "items": { "$ref": "#/components/schemas/Faq" } } }
                        }))
                    }
                }
            },
            "/api/v3/pages/{slug}": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "Get published CMS page by slug or ID",
                    "parameters": [
                        { "name": "slug", "in": "path", "required": true, "schema": { "type": "string" }, "description": "Published page slug or numeric ID." }
                    ],
                    "responses": {
                        "200": json_response("Published CMS page.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "404": error_response("Page not found.")
                    }
                }
            },
            "/api/v3/blogs": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "List published blog articles",
                    "parameters": [
                        query_parameter("category", "string", false, "Filter by category name."),
                        query_parameter("featured", "boolean", false, "Filter featured articles."),
                        query_parameter("search", "string", false, "Search title, summary, or author."),
                        query_parameter("tag", "string", false, "Filter by tag."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–50 (default 9).")
                    ],
                    "responses": { "200": json_response("Paginated published blog articles.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/blogs/{slug}": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "Get published blog article details and related posts",
                    "parameters": [
                        { "name": "slug", "in": "path", "required": true, "schema": { "type": "string" }, "description": "Blog slug or numeric ID." }
                    ],
                    "responses": {
                        "200": json_response("Blog article and related articles.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "404": error_response("Blog article not found.")
                    }
                }
            },
            "/api/v3/blog-categories": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "List published blog categories with counts",
                    "responses": { "200": json_response("Blog categories.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/marketing/featured-collections": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "List published featured collections",
                    "description": "Returns up to 20 published, unexpired public collection campaigns. No campaign editing, delivery, or tracking data is exposed.",
                    "responses": { "200": json_response("Published featured collections.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/marketing/campaigns/{slug}": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "Get a published marketing landing page",
                    "description": "Returns public landing-page or promotion content, including a coupon only while it is active and within its date window.",
                    "parameters": [
                        { "name": "slug", "in": "path", "required": true, "schema": { "type": "string" }, "description": "Published campaign slug." }
                    ],
                    "responses": {
                        "200": json_response("Published campaign landing page.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "404": error_response("Campaign not found or its coupon is no longer eligible.")
                    }
                }
            },
            "/api/v3/image-blurhash": {
                "get": {
                    "tags": ["Images"],
                    "summary": "Generate a blurhash for a public storage image",
                    "description": "Accepts image URLs whose path begins with /storage/. Files are read only beneath the public storage root, and cached responses include a one-year public Cache-Control header.",
                    "parameters": [query_parameter("url", "string", true, "Absolute or relative URL for an image in public storage.")],
                    "responses": {
                        "200": json_response("Blurhash placeholder.", json!({
                            "type": "object",
                            "required": ["blur_hash"],
                            "properties": { "blur_hash": { "type": "string" } }
                        })),
                        "404": error_response("The URL is not a public storage image or the image does not exist."),
                        "422": error_response("The image cannot be decoded or encoded.")
                    }
                }
            },
            "/api/v3/branding": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "Get public platform branding metadata",
                    "responses": { "200": json_response("Public platform branding.", json!({ "type": "object" })) }
                }
            },
            "/api/v3/seo-settings": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "Get public SEO metadata",
                    "responses": { "200": json_response("Public SEO settings.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/app-configuration": {
                "get": {
                    "tags": ["Service"],
                    "summary": "Get public app configuration",
                    "description": "Returns allowlisted public display settings, active tax and currency data, app versions, feature availability, and locale-specific runtime configuration. Authentication state is always anonymous on this endpoint.",
                    "parameters": [
                        { "name": "app-locale", "in": "header", "required": false, "schema": { "type": "string" }, "description": "Preferred application locale, such as en or bn." },
                        { "name": "Accept-Language", "in": "header", "required": false, "schema": { "type": "string" }, "description": "Fallback locale header." }
                    ],
                    "responses": { "200": json_response("Public application configuration. Secret credentials are excluded.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/platform-runtime": {
                "get": {
                    "tags": ["Service"],
                    "summary": "Get public runtime configuration",
                    "parameters": [query_parameter("locale", "string", false, "Supported locale: en or bn; defaults to en.")],
                    "responses": { "200": json_response("Locale-specific feature flags, translations, branding, and app requirements.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/homepage-config": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "Get localized public homepage layout and curated content",
                    "parameters": [
                        query_parameter("locale", "string", false, "Fallback locale: en or bn; defaults to en."),
                        { "name": "app-locale", "in": "header", "required": false, "schema": { "type": "string" }, "description": "Preferred application locale; Accept-Language is also accepted." }
                    ],
                    "responses": { "200": json_response("Published homepage layout, visible sections, and public catalog item metadata.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/homepage/experiment": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "Get anonymous homepage experiment assignment",
                    "description": "Selects the newest active experiment for the requested region and device, then assigns an anonymous viewer by the request IP address. The Rust service must receive the same trusted client IP as PHP for matching assignments.",
                    "parameters": [
                        query_parameter("region", "string", false, "Region code; defaults to BD."),
                        query_parameter("device", "string", false, "Device type; defaults to web.")
                    ],
                    "responses": { "200": json_response("Experiment assignment or null when none is active.", json!({ "type": "object" })) }
                }
            },
            "/api/v3/video-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List published standalone videos",
                    "parameters": [
                        query_parameter("search", "string", false, "Filter by video name."),
                        query_parameter("is_restricted", "integer", false, "Filter by restriction flag (0 or 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": { "200": json_response("Published videos.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/banner-data": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List currently visible banners",
                    "parameters": [
                        query_parameter("banner_for", "string", false, "Banner surface (home, movie, tv_show, video; defaults to home).")
                    ],
                    "responses": { "200": json_response("Visible banners.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/coming-soon": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List upcoming published releases",
                    "parameters": [
                        query_parameter("type", "string", false, "Filter by movie, tvshow, or all."),
                        query_parameter("is_restricted", "integer", false, "Filter by restriction flag (0 or 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": { "200": json_response("Upcoming titles.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/get-search-data": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "Search published catalog across movies, series, videos, episodes, and Live TV",
                    "parameters": [
                        query_parameter("search", "string", false, "Search query string."),
                        query_parameter("genre_id", "string", false, "Filter by genre ID."),
                        query_parameter("access", "string", false, "Filter by access tier."),
                        query_parameter("language", "string", false, "Filter by language."),
                        query_parameter("search_type", "string", false, "Comma-separated subset of movie, tvshow, video, season, episode, channel, actor, or director."),
                        query_parameter("per_page", "integer", false, "Results per category; clamped to 1–50 (default 10).")
                    ],
                    "responses": { "200": json_response("Categorized search results.", json!({ "type": "object" })) }
                }
            },
            "/api/v3/get-search": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "Search public customer catalog",
                    "description": "Legacy mobile search alias. Returns public metadata only; it does not include personalized access, watch state, or playback sources.",
                    "parameters": [
                        query_parameter("search", "string", false, "Search query string."),
                        query_parameter("genre_id", "string", false, "Filter by genre ID."),
                        query_parameter("access", "string", false, "Filter by access tier."),
                        query_parameter("language", "string", false, "Filter by language."),
                        query_parameter("search_type", "string", false, "Comma-separated subset of movie, tvshow, video, season, episode, channel, actor, or director."),
                        query_parameter("per_page", "integer", false, "Results per category; clamped to 1–50 (default 10).")
                    ],
                    "responses": { "200": json_response("Categorized public search results.", json!({ "type": "object" })) }
                }
            },
            "/api/get-rating": {
                "get": {
                    "tags": ["Reviews"],
                    "summary": "List public customer reviews",
                    "description": "Returns published review records with author display name and rating. It does not return or modify the signed-in viewer's review state.",
                    "parameters": [
                        query_parameter("entertainment_id", "integer", false, "Filter by entertainment ID."),
                        query_parameter("movie_id", "integer", false, "Legacy alias filter for entertainment ID."),
                        query_parameter("sort", "string", false, "Use top_star to sort by rating; otherwise most recently updated first."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10)."),
                        query_parameter("page", "integer", false, "Paginator page number (default 1).")
                    ],
                    "responses": { "200": json_response("Public customer reviews.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/livetv-dashboard": {
                "get": {
                    "tags": ["Live TV"],
                    "summary": "Get public Live TV categories and channels metadata",
                    "responses": { "200": json_response("Public Live TV metadata.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/livetv-details": {
                "get": {
                    "tags": ["Live TV"],
                    "summary": "Get public Live TV channel metadata",
                    "description": "Returns published channel metadata and same-category suggestions. Stream URLs, playback access, device support, and entitlements are intentionally omitted.",
                    "parameters": [query_parameter("channel_id", "string", true, "Live TV channel ID.")],
                    "responses": { "200": json_response("Public channel details.", json!({ "type": "object" })), "404": error_response("The public channel was not found.") }
                }
            },
            "/api/live-tv/schedules": {
                "get": {
                    "tags": ["Live TV"],
                    "summary": "List upcoming and active public Live TV program schedules",
                    "parameters": [
                        query_parameter("channel_id", "integer", false, "Optional channel ID filter.")
                    ],
                    "responses": { "200": json_response("Public Live TV schedules.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/live-tv/schedules": {
                "get": {
                    "tags": ["Live TV"],
                    "summary": "List upcoming and active public Live TV program schedules (v3)",
                    "parameters": [
                        query_parameter("channel_id", "integer", false, "Optional channel ID filter.")
                    ],
                    "responses": { "200": json_response("Public Live TV schedules.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/subscription/plans": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "List active public subscription plans",
                    "responses": { "200": json_response("Active BDT subscription plans.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/payment-methods": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Get public SSLCOMMERZ payment gateway availability",
                    "description": "Exposes only non-secret boolean availability, sandbox flag, currency (BDT), country (BD), and timezone (Asia/Dhaka).",
                    "responses": { "200": json_response("Public payment method availability.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/version": {
                "get": {
                    "tags": ["Service"],
                    "summary": "Get service and framework versions",
                    "responses": {
                        "200": json_response("Service metadata.", json!({
                            "type": "object",
                            "properties": {
                                "service": { "type": "string", "example": "customer-api-rust" },
                                "framework": { "type": "string" }
                            }
                        }))
                    }
                }
            },
            "/up": {
                "get": {
                    "tags": ["Service"],
                    "summary": "Check service health",
                    "description": "Framework health endpoint. Returns HTTP 200 while the application is healthy.",
                    "responses": { "200": { "description": "The service is healthy." } }
                }
            }
        },
        "components": {
            "schemas": {
                "SuccessEnvelope": {
                    "type": "object",
                    "required": ["status", "data"],
                    "properties": {
                        "status": { "type": "boolean", "const": true },
                        "message": { "type": "string" },
                        "data": { "description": "Resource data or a Laravel paginator object." }
                    }
                },
                "Genre": {
                    "type": "object",
                    "properties": {
                        "id": { "type": "string" }, "name": { "type": "string" },
                        "title": { "type": "string" }, "name_en": { "type": "string" },
                        "name_bn": { "type": ["string", "null"] },
                        "poster_image": { "type": ["string", "null"], "format": "uri" },
                        "status": { "type": "integer" }
                    }
                },
                "CastCrewMember": {
                    "type": "object",
                    "properties": {
                        "id": { "type": "string" }, "name": { "type": ["string", "null"] },
                        "type": { "type": ["string", "null"] }, "bio": { "type": ["string", "null"] },
                        "place_of_birth": { "type": ["string", "null"] }, "dob": { "type": ["string", "null"] },
                        "designation": { "type": ["string", "null"] },
                        "profile_image": { "type": ["string", "null"], "format": "uri" }
                    }
                },
                "CatalogItem": {
                    "type": "object",
                    "properties": {
                        "id": { "type": "string" }, "name": { "type": ["string", "null"] },
                        "title": { "type": ["string", "null"] }, "name_bn": { "type": ["string", "null"] },
                        "name_en": { "type": ["string", "null"] }, "slug": { "type": ["string", "null"] },
                        "description": { "type": ["string", "null"] },
                        "description_bn": { "type": ["string", "null"] },
                        "description_en": { "type": ["string", "null"] },
                        "type": { "type": ["string", "null"], "enum": ["movie", "tvshow", null] },
                        "trailer_url_type": { "type": ["string", "null"] }, "trailer_url": { "type": ["string", "null"] },
                        "movie_access": { "type": ["string", "null"] },
                        "plan_id": { "type": ["integer", "null"] }, "plan_level": { "type": ["integer", "null"] },
                        "language": { "type": ["string", "null"] }, "imdb_rating": { "type": ["string", "null"] },
                        "duration": { "type": ["string", "null"] }, "release_date": { "type": ["string", "null"] },
                        "poster_image": { "type": ["string", "null"] },
                        "poster_tv_image": { "type": ["string", "null"] },
                        "thumbnail_image": { "type": ["string", "null"] },
                        "is_restricted": { "type": "boolean" }, "is_watch_list": { "type": "boolean" },
                        "genres": { "type": "array", "items": { "type": "object", "properties": {
                            "id": { "type": "string" }, "name": { "type": ["string", "null"] }
                        } } },
                        "show_premium_badge": { "type": "boolean" }, "is_purchased": { "type": "boolean" },
                        "is_pay_per_view": { "type": "boolean" }, "is_paid": { "type": "boolean" },
                        "blurhash": { "type": ["string", "null"] }
                    }
                },
                "Episode": {
                    "type": "object",
                    "properties": {
                        "id": { "type": "string" }, "name": { "type": ["string", "null"] },
                        "name_bn": { "type": ["string", "null"] }, "slug": { "type": ["string", "null"] },
                        "entertainment_id": { "type": "string" }, "season_id": { "type": ["string", "null"] },
                        "episode_number": { "type": ["string", "null"] },
                        "poster_url": { "type": ["string", "null"] }, "poster_tv_url": { "type": ["string", "null"] },
                        "short_description": { "type": ["string", "null"] },
                        "description": { "type": ["string", "null"] }, "description_bn": { "type": ["string", "null"] },
                        "duration": { "type": ["string", "null"] }, "release_date": { "type": ["string", "null"] },
                        "is_restricted": { "type": ["integer", "null"] }, "blurhash": { "type": ["string", "null"] }
                    }
                },
                "Faq": {
                    "type": "object", "required": ["id", "question", "answer"],
                    "properties": {
                        "id": { "type": ["string", "null"], "format": "uuid" },
                        "question": { "type": ["string", "null"] },
                        "answer": { "type": ["string", "null"], "description": "Sanitized HTML." }
                    }
                },
                "CastCrewDetails": {
                    "type": "object",
                    "properties": {
                        "name": { "type": ["string", "null"] },
                        "birth_date": { "type": ["string", "null"] },
                        "birth_place": { "type": ["string", "null"] },
                        "total_movies": { "type": "integer" }, "total_tv_show": { "type": "integer" },
                        "rating": { "type": "number" }, "role": { "type": ["string", "null"] },
                        "top_genres": { "type": ["string", "null"] },
                        "profile_image": { "type": ["string", "null"], "format": "uri" },
                        "bio": { "type": ["string", "null"] }
                    }
                },
                "CastCrewDetailsEnvelope": {
                    "type": "object",
                    "required": ["status", "data"],
                    "properties": {
                        "status": { "type": "boolean", "const": true },
                        "data": { "$ref": "#/components/schemas/CastCrewDetails" }
                    }
                },
                "ErrorEnvelope": {
                    "type": "object",
                    "properties": {
                        "message": { "type": "string" },
                        "status": { "type": "integer" }
                    }
                }
            }
        }
    }))
}

pub async fn swagger_ui() -> Html {
    Html::raw(include_str!("swagger.html"))
}

fn catalog_parameters(include_cursor: bool) -> Vec<Value> {
    let mut parameters = vec![
        query_parameter(
            "search",
            "string",
            false,
            "Filter by movie name; TV shows also match genre names.",
        ),
        query_parameter("genre_id", "string", false, "Filter to a genre ID."),
        query_parameter(
            "is_restricted",
            "integer",
            false,
            "Filter by restriction flag (0 or 1).",
        ),
        query_parameter(
            "per_page",
            "integer",
            false,
            "Results per page; clamped to 1–100 (default 10).",
        ),
    ];
    if include_cursor {
        parameters.push(query_parameter(
            "cursor",
            "string",
            false,
            "Continue after the last returned TV show ID.",
        ));
    }
    parameters
}

fn query_parameter(name: &str, kind: &str, required: bool, description: &str) -> Value {
    json!({
        "name": name,
        "in": "query",
        "required": required,
        "description": description,
        "schema": { "type": kind }
    })
}

fn public_list_responses(resource: &str) -> Value {
    let response_schema = if resource == "tvshow" {
        json!({
            "type": "object",
            "required": ["status", "data", "has_more", "hasMore", "next_cursor", "per_page"],
            "properties": {
                "status": { "type": "boolean", "const": true },
                "data": { "type": "array", "items": { "$ref": "#/components/schemas/CatalogItem" } },
                "has_more": { "type": "boolean" }, "hasMore": { "type": "boolean" },
                "next_cursor": { "type": ["string", "null"] }, "per_page": { "type": "integer" }
            }
        })
    } else {
        json!({
            "type": "object",
            "required": ["status", "data"],
            "properties": {
                "status": { "type": "boolean", "const": true },
                "data": { "type": "array", "items": { "$ref": "#/components/schemas/CatalogItem" } }
            }
        })
    };

    json!({ "200": json_response("Published catalog items.", response_schema) })
}

fn paginated_resource_response(message: &str, schema_name: &str) -> Value {
    json!({
        "200": json_response(
            "Successful response containing a Laravel paginator in `data`.",
            json!({
                "type": "object",
                "required": ["status", "message", "data"],
                "properties": {
                    "status": { "type": "boolean", "const": true },
                    "message": { "type": "string", "example": message },
                    "data": {
                        "type": "object",
                        "properties": {
                            "current_page": { "type": "integer" },
                            "data": { "type": "array", "items": { "$ref": format!("#/components/schemas/{schema_name}") } },
                            "per_page": { "type": "integer" }, "total": { "type": "integer" },
                            "last_page": { "type": "integer" }
                        }
                    }
                }
            })
        )
    })
}

fn json_response(description: &str, schema: Value) -> Value {
    json!({
        "description": description,
        "content": { "application/json": { "schema": schema } }
    })
}

fn error_response(description: &str) -> Value {
    json_response(description, json!({ "$ref": "#/components/schemas/ErrorEnvelope" }))
}
