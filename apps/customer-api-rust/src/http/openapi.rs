use laravel::prelude::*;
use laravel::view::Html;
use serde_json::{Value, json};

pub async fn document() -> Json<Value> {
    Json(json!({
        "openapi": "3.1.0",
        "info": {
            "title": "OTT Customer API",
            "version": env!("CARGO_PKG_VERSION"),
            "description": "Native Rust handlers serve the customer API routes used by web and Flutter clients. Unknown routes return 404; administrative routes and provider callbacks remain on the existing PHP API."
        },
        "servers": [{ "url": "/", "description": "Current service origin" }],
        "tags": [
            { "name": "Catalog", "description": "Published movie, TV show, video, episode, banner, coming-soon, and search endpoints" },
            { "name": "Genres", "description": "Published catalog genres" },
            { "name": "Cast and crew", "description": "People and their public catalog details" },
            { "name": "Content & CMS", "description": "Public CMS pages, blogs, FAQs, branding, and SEO metadata" },
            { "name": "Live TV", "description": "Public Live TV metadata and broadcast schedules (no private stream origins)" },
            { "name": "Commercial", "description": "Public subscription plans and non-secret payment gateway availability" },
            { "name": "Account", "description": "Authenticated customer profiles, notifications, history, and device sessions" },
            { "name": "Playback", "description": "Authenticated playback session lifecycle and diagnostics" },
            { "name": "Images", "description": "Public image placeholder generation" },
            { "name": "Help", "description": "Public, localized help content" },
            { "name": "Service", "description": "Service metadata and health" }
        ],
        "paths": {
            "/api/login": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Authenticate a customer and create a device-bound Sanctum session",
                    "description": "Checks Laravel-compatible bcrypt or Argon2 password hashes, enforces account/demo status and the configured device limit, then creates the Sanctum token and device row atomically. Requests are rate limited.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["email", "password"], "properties": { "email": { "type": "string", "format": "email" }, "password": { "type": "string" }, "device_name": { "type": "string" }, "platform": { "type": "string" } } } } } },
                    "responses": {
                        "200": json_response("Customer profile and API token.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("The account is missing, disabled, or blocked."),
                        "406": error_response("The device limit was reached; a short-lived device-management token is included."),
                        "422": error_response("The email or password is invalid."),
                        "429": error_response("Too many login requests."),
                        "503": error_response("The customer authentication write database is not configured.")
                    }
                }
            },
            "/api/register": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Register a customer and create the initial profile and device session",
                    "description": "Validates customer fields, stores a Laravel-compatible bcrypt password, assigns the standard customer role, creates main and Kids profiles, and issues a device-bound Sanctum token in one transaction. Requests are rate limited.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["first_name", "last_name", "email", "mobile", "password"], "properties": { "first_name": { "type": "string", "maxLength": 191 }, "last_name": { "type": "string", "maxLength": 191 }, "username": { "type": "string" }, "email": { "type": "string", "format": "email", "maxLength": 191 }, "mobile": { "type": "string" }, "password": { "type": "string", "minLength": 8, "maxLength": 72 }, "country_code": { "type": "string" }, "device_name": { "type": "string" }, "platform": { "type": "string" } } } } } },
                    "responses": {
                        "200": json_response("Registered customer profile and API token.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "422": error_response("A required field is invalid or the email/mobile is already registered."),
                        "429": error_response("Too many registration requests."),
                        "503": error_response("The customer registration write database is not configured.")
                    }
                }
            },
            "/api/social-login": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Sign in with a Firebase-verified Google, Apple, or phone account",
                    "description": "Verifies the Firebase ID token server-side, matches the selected provider and verified email or phone number, then issues a device-bound Sanctum token. Client-supplied identity fields are never treated as proof of identity. New Google and Apple accounts receive customer role and viewer profiles.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["identity_token", "login_type"], "properties": { "identity_token": { "type": "string", "maxLength": 8192 }, "login_type": { "type": "string", "enum": ["google", "apple", "otp"] }, "email": { "type": "string", "format": "email" }, "mobile": { "type": "string" }, "first_name": { "type": "string" }, "last_name": { "type": "string" }, "device_name": { "type": "string" }, "platform": { "type": "string" } } } } } },
                    "responses": {
                        "200": json_response("Authenticated customer profile and device-bound API token.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("The Firebase token, provider, email, or phone identity is invalid."),
                        "404": error_response("A verified phone account has not completed customer registration."),
                        "406": error_response("The account device limit was reached."),
                        "409": error_response("The account uses a different login provider or is unavailable."),
                        "422": error_response("The identity token or login type is invalid."),
                        "429": error_response("Too many social sign-in requests."),
                        "502": error_response("Firebase identity verification is unavailable."),
                        "503": error_response("Firebase verification or customer write database is not configured.")
                    }
                }
            },
            "/api/forgot-password": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Send a customer a PHP-compatible password reset link",
                    "description": "Creates a hashed token in Laravel's shared password_resets table and sends a link to the existing PHP reset form. Requests are rate limited; accounts using OTP or Google login cannot reset a password here.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["email"], "properties": { "email": { "type": "string", "format": "email", "maxLength": 191 } } } } } },
                    "responses": {
                        "200": json_response("The password reset email was sent.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("A reset request was sent recently; wait before retrying."),
                        "404": error_response("The account does not exist or uses a login method without password reset."),
                        "422": error_response("A valid email address is required."),
                        "429": error_response("Too many password reset requests."),
                        "503": error_response("The customer authentication write database is not configured.")
                    }
                }
            },
            "/api/check-mobile-exists": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Check whether a mobile number has a customer account",
                    "description": "Preserves the Flutter OTP-login preflight contract. This endpoint reveals account existence just as the current PHP endpoint does; do not use it as an authentication decision.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["mobile"], "properties": { "mobile": { "type": "string" } } } } } },
                    "responses": {
                        "200": json_response("Whether the mobile is registered; a missing mobile also returns status=false with this status code.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" }))
                    }
                }
            },
            "/api/change-password": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Change the authenticated customer's password and rotate the current device token",
                    "description": "Requires a registered-device Sanctum session. Verifies the old password, ends the current device's active playback, revokes only its token, updates the bcrypt password, and atomically issues a replacement token/device session.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["old_password", "new_password"], "properties": { "old_password": { "type": "string" }, "new_password": { "type": "string", "minLength": 8, "maxLength": 72 }, "device_name": { "type": "string" }, "platform": { "type": "string" } } } } } },
                    "responses": {
                        "200": json_response("The password changed and a replacement API token was issued.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("The new password must differ from the old password or the customer was not found."),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "422": error_response("Both old and new passwords are required; the new password must be at least eight characters."),
                        "503": error_response("The customer authentication write database is not configured.")
                    }
                }
            },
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
            "/api/v3/watch-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List published content saved to the authenticated viewer profile",
                    "description": "Requires a valid Laravel Sanctum bearer token bound to an active device. The active profile is resolved from that server-side device record; user_id is never accepted as identity.",
                    "parameters": [
                        query_parameter("type", "string", false, "Optional item type: movie, tvshow, video, or all."),
                        query_parameter("profile_id", "integer", false, "If present, must match the active profile bound to the authenticated device."),
                        query_parameter("page", "integer", false, "Page number (default 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": {
                        "200": json_response("The active profile's saved content.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("The active profile is missing or the supplied profile does not match the device.")
                    }
                }
            },
            "/api/v3/profile-details": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Get the authenticated customer's profile details and viewing profiles",
                    "description": "Requires a registered-device Sanctum session. The response contains account metadata, subscription snapshot, parental-lock state, and profiles belonging to the authenticated account.",
                    "responses": {
                        "200": json_response("The authenticated customer's profile details.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required.")
                    }
                }
            },
            "/api/save-watchlist": {
                "post": {
                    "tags": ["Catalog"],
                    "summary": "Add published content to the active viewer profile watchlist",
                    "description": "Requires a registered-device Sanctum session. user_id is ignored; profile_id, when provided, must match the device's active profile. entertainment_id may be a catalog UUID or a legacy numeric video ID.",
                    "requestBody": {
                        "required": true,
                        "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id"], "properties": { "entertainment_id": { "type": "string" }, "type": { "type": "string", "description": "Set to video for standalone video records." }, "entertainment_type": { "type": "string", "enum": ["movie", "tvshow"] }, "profile_id": { "type": "integer" } } } } }
                    },
                    "responses": {
                        "200": json_response("Content was added to the watchlist.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required."),
                        "404": error_response("The requested content does not exist."),
                        "422": error_response("The request is missing a valid entertainment_id.")
                    }
                }
            },
            "/api/delete-watchlist": {
                "post": {
                    "tags": ["Catalog"],
                    "summary": "Remove content from the active viewer profile watchlist",
                    "description": "Requires a registered-device Sanctum session. IDs may be watchlist row IDs or, with is_ajax=1, content IDs. Every delete is scoped to the active profile and authenticated user.",
                    "requestBody": {
                        "required": true,
                        "content": { "application/json": { "schema": { "type": "object", "properties": { "id": { "oneOf": [{ "type": "string" }, { "type": "integer" }, { "type": "array", "items": { "type": "string" } }] }, "entertainment_id": { "oneOf": [{ "type": "string" }, { "type": "integer" }] }, "type": { "type": "string" }, "is_ajax": { "type": "boolean" }, "profile_id": { "type": "integer" } } } } }
                    },
                    "responses": {
                        "200": json_response("Content was removed from the watchlist.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("At least one watchlist id is required."),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required."),
                        "404": error_response("No matching watchlist item belongs to this profile.")
                    }
                }
            },
            "/api/save-watch-content": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Record completed content for the active viewer profile",
                    "description": "Requires a registered-device Sanctum session, a matching active profile, and DB_WRITE_URL. The authenticated user and profile are derived from the device token. The completed-history insert and continue-watching removal run in one transaction.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id", "entertainment_type"], "properties": { "entertainment_id": { "type": "string", "maxLength": 64 }, "entertainment_type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] }, "profile_id": { "type": "integer", "minimum": 1 } } } } } },
                    "responses": {
                        "200": json_response("Completed watch history was saved.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required."),
                        "422": error_response("The completed content fields are invalid."),
                        "503": error_response("The customer write database is not configured.")
                    }
                }
            },
            "/api/save-continuewatch": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "Save playback progress for the active viewer profile",
                    "description": "Requires a registered-device Sanctum session and configured DB_WRITE_URL. The supplied user_id is ignored. Accepts Flutter's entertainment_type/total_watched_time fields and the web client's type/total_time aliases; progress may be duration text or seconds.",
                    "requestBody": {
                        "required": true,
                        "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id"], "properties": { "entertainment_id": { "oneOf": [{ "type": "string" }, { "type": "integer" }] }, "type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] }, "entertainment_type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] }, "watched_time": { "oneOf": [{ "type": "string" }, { "type": "integer", "minimum": 0 }] }, "total_time": { "oneOf": [{ "type": "string" }, { "type": "integer", "minimum": 0 }] }, "total_watched_time": { "oneOf": [{ "type": "string" }, { "type": "integer", "minimum": 0 }] }, "episode_id": { "type": "string" }, "profile_id": { "type": "integer" } } } } }
                    },
                    "responses": {
                        "200": json_response("Playback progress was saved.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required."),
                        "422": error_response("The playback progress fields are invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/delete-continuewatch": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "Remove continue-watching progress from the active profile",
                    "description": "Accepts a continue_watch row ID or content ID as id, and scopes deletion to the authenticated customer and active profile. Requires DB_WRITE_URL.",
                    "parameters": [
                        query_parameter("id", "string", false, "Continue-watch row ID or comma-separated content IDs."),
                        query_parameter("profile_id", "integer", false, "If present, must match the device's active profile.")
                    ],
                    "responses": {
                        "200": json_response("Continue-watching progress was removed.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/v3/continuewatch-list": {
                "get": {
                    "tags": ["Playback"],
                    "summary": "List published continue-watching items for the active profile",
                    "parameters": [
                        query_parameter("profile_id", "integer", false, "If present, must match the device's active profile."),
                        query_parameter("is_restricted", "integer", false, "Filter the active profile's permitted restriction class; child profiles are always forced to zero."),
                        query_parameter("page", "integer", false, "Page number (default 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": {
                        "200": json_response("Continue-watching items in the mobile resource shape.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required.")
                    }
                }
            },
            "/api/save-search": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Save a search for the active viewer profile",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Duplicate search text is not stored twice for the same profile. user_id is taken from the token; profile_id must match the device's active profile.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["search_query"], "properties": { "search_query": { "type": "string", "maxLength": 200 }, "search_id": { "oneOf": [{ "type": "string" }, { "type": "integer" }] }, "type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] }, "profile_id": { "type": "integer" } } } } } },
                    "responses": {
                        "200": json_response("Search saved.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required."),
                        "422": error_response("A search_query of at most 200 characters is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/search-list": {
                "get": {
                    "tags": ["Account"],
                    "summary": "List search history for the active viewer profile",
                    "description": "Requires a registered-device Sanctum session. Results are scoped to the authenticated customer and active profile. The legacy response fields are preserved.",
                    "parameters": [
                        query_parameter("search", "string", false, "Optional substring filter."),
                        query_parameter("profile_id", "integer", false, "If present, must match the active profile bound to the device."),
                        query_parameter("page", "integer", false, "Page number (default 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–50 (default 10).")
                    ],
                    "responses": {
                        "200": json_response("The active profile's search history.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required.")
                    }
                }
            },
            "/api/v3/search-list": {
                "get": {
                    "tags": ["Account"],
                    "summary": "List search history for the active viewer profile (v3)",
                    "description": "Flutter-compatible v3 alias. Requires a registered-device Sanctum session and returns history scoped to the authenticated customer and active profile.",
                    "parameters": [
                        query_parameter("search", "string", false, "Optional substring filter."),
                        query_parameter("profile_id", "integer", false, "If present, must match the active profile bound to the device."),
                        query_parameter("page", "integer", false, "Page number (default 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–50 (default 10).")
                    ],
                    "responses": { "200": json_response("The active profile's search history.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token bound to a device is required."), "403": error_response("An active profile is required.") }
                }
            },
            "/api/popular-search-list": {
                "get": {
                    "tags": ["Account"],
                    "summary": "List the most frequently searched published titles",
                    "description": "Requires a registered-device Sanctum session and active viewing profile. Results are globally frequency-ranked, but unpublished, deleted, and child-restricted content is excluded for child profiles.",
                    "parameters": [
                        query_parameter("profile_id", "integer", false, "If present, must match the active profile bound to the device."),
                        query_parameter("per_page", "integer", false, "Number of results; clamped to 1–50 (default 5).")
                    ],
                    "responses": {
                        "200": json_response("Popular published search terms.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required.")
                    }
                }
            },
            "/api/v3/popular-search-list": {
                "get": {
                    "tags": ["Account"],
                    "summary": "List popular titles for Flutter v3",
                    "description": "Requires a registered-device Sanctum session and active viewing profile. Preserves the PHP Flutter v3 route, with published-content and child-profile restrictions.",
                    "parameters": [
                        query_parameter("profile_id", "integer", false, "If present, must match the active profile bound to the device."),
                        query_parameter("per_page", "integer", false, "Number of results; clamped to 1–50 (default 5).")
                    ],
                    "responses": { "200": json_response("Popular published search results.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token bound to a device is required."), "403": error_response("An active profile is required.") }
                }
            },
            "/api/logout": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Log out the current customer device",
                    "description": "Requires the Sanctum token bound to a registered device and DB_WRITE_URL. Ends active playback sessions and revokes only this device token; other customer devices remain signed in.",
                    "responses": {
                        "200": json_response("The current device was logged out.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/device-logout": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Log out a selected customer device",
                    "description": "Requires an authenticated registered device, or a short-lived device-management token. The target device must belong to the authenticated customer. Active playback is ended before its token and device record are removed.",
                    "parameters": [query_parameter("id", "integer", true, "Customer device record ID.")],
                    "responses": {
                        "200": json_response("The selected device was logged out.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer session is required."),
                        "404": error_response("Device not found for this customer."),
                        "422": error_response("A valid device ID is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/logout-all": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Log out all customer devices",
                    "description": "Requires an authenticated registered device, or the short-lived device-management token. Ends active playback, invalidates Laravel sessions, and removes all customer device records and Sanctum tokens.",
                    "responses": {
                        "200": json_response("All customer devices were logged out.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer session is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/account-setting": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Get customer account and device settings",
                    "description": "Requires a registered-device Sanctum session. Returns the account parental-lock flag, active subscription snapshot when present, registered mobile number, current device matched by the server-issued token ID, and the customer's other devices.",
                    "responses": {
                        "200": json_response("Account settings and customer devices.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required.")
                    }
                }
            },
            "/api/delete-account": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Delete the authenticated customer's account for legacy web clients",
                    "description": "Preserves the customer web client's existing GET contract while applying the native account-scoped deletion safeguards and DB_WRITE_URL requirement.",
                    "responses": { "200": json_response("The authenticated customer account was deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum token bound to a device is required."), "503": error_response("The scoped customer write database is not configured.") }
                },
                "post": {
                    "tags": ["Account"],
                    "summary": "Permanently delete the authenticated customer account",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. The operation runs transactionally, ends playback, revokes customer tokens and devices, removes viewing profiles, deactivates subscription access while retaining billing history, soft-deletes viewing state, and deletes the user row. The request cannot choose another account ID.",
                    "responses": {
                        "200": json_response("The authenticated customer account was deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/update-profile": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Update the authenticated customer's profile",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Email, mobile, and date of birth are required; email/mobile uniqueness is checked against other non-deleted accounts. Profile images may be uploaded as multipart file_url.",
                    "requestBody": { "required": true, "content": {
                        "application/json": { "schema": { "type": "object", "required": ["email", "mobile", "date_of_birth"], "properties": {
                            "first_name": { "type": "string", "maxLength": 50 }, "last_name": { "type": "string", "maxLength": 50 },
                            "email": { "type": "string", "format": "email" }, "mobile": { "type": "string" }, "country_code": { "type": "string" },
                            "gender": { "type": "string", "enum": ["male", "female", "other", ""] }, "date_of_birth": { "type": "string", "format": "date" }, "address": { "type": "string" }
                        } } },
                        "multipart/form-data": { "schema": { "type": "object", "required": ["email", "mobile", "date_of_birth"], "properties": {
                            "email": { "type": "string", "format": "email" }, "mobile": { "type": "string" }, "date_of_birth": { "type": "string", "format": "date" },
                            "file_url": { "type": "string", "format": "binary" }
                        } } }
                    } },
                    "responses": {
                        "200": json_response("The profile was updated.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("A required profile field is invalid or conflicts with another account."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/change-pin": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Set or change the authenticated customer's parental PIN",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Accepts a four-digit PIN and matching confirmation as strings or four digit arrays. The PIN is stored in the PHP-compatible bcrypt format.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["pin", "confirm_pin"], "properties": {
                        "pin": { "oneOf": [{ "type": "string", "pattern": "^[0-9]{4}$" }, { "type": "array", "minItems": 4, "maxItems": 4, "items": { "type": "integer", "minimum": 0, "maximum": 9 } }] },
                        "confirm_pin": { "oneOf": [{ "type": "string", "pattern": "^[0-9]{4}$" }, { "type": "array", "minItems": 4, "maxItems": 4, "items": { "type": "integer", "minimum": 0, "maximum": 9 } }] }
                    } } } } },
                    "responses": {
                        "200": json_response("The PIN was set or changed.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("The new PIN matches the current PIN."),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("The PIN is invalid or the confirmation does not match."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/update-parental-lock": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Enable or disable parental restrictions",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Updates only the authenticated customer's account flag.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["is_parental_lock_enable"], "properties": { "is_parental_lock_enable": { "oneOf": [{ "type": "integer", "enum": [0, 1] }, { "type": "boolean" }, { "type": "string", "enum": ["0", "1"] }] } } } } } },
                    "responses": {
                        "200": json_response("The parental lock setting was updated.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("The parental lock value must be 0 or 1."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/verify-pin": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Verify the authenticated customer's parental PIN",
                    "description": "Requires a registered-device Sanctum session. Supports the PHP-compatible string or digit-array PIN request shape. A verified legacy plaintext PIN is upgraded to bcrypt storage.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["pin"], "properties": {
                        "pin": { "oneOf": [{ "type": "string", "pattern": "^[0-9]{4}$" }, { "type": "array", "minItems": 4, "maxItems": 4, "items": { "type": "integer", "minimum": 0, "maximum": 9 } }] }
                    } } } } },
                    "responses": {
                        "200": json_response("PIN verified.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("The parental PIN is invalid."),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("The PIN must contain exactly four digits."),
                        "503": error_response("The scoped customer write database is required to upgrade a legacy PIN.")
                    }
                }
            },
            "/api/send-otp": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Send a parental-control OTP to the authenticated customer's email",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. The user_id query value used by the legacy Flutter client is ignored; the recipient is always derived from the bearer token.",
                    "parameters": [query_parameter("user_id", "integer", false, "Deprecated client value; ignored for identity.")],
                    "responses": {
                        "200": json_response("A four-digit parental-control OTP was sent.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("The authenticated account has no email address."),
                        "429": error_response("Only one OTP request per minute is allowed."),
                        "503": error_response("The customer write database is not configured.")
                    }
                }
            },
            "/api/verify-otp": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Verify and consume the authenticated customer's parental-control OTP",
                    "description": "Requires a registered-device Sanctum session. Accepts the PHP-compatible string or digit-array OTP shape and atomically clears the OTP after a match.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["otp"], "properties": {
                        "otp": { "oneOf": [{ "type": "string", "pattern": "^[0-9]{4}$" }, { "type": "array", "minItems": 4, "maxItems": 4, "items": { "type": "integer", "minimum": 0, "maximum": 9 } }] }
                    } } } } },
                    "responses": {
                        "200": json_response("OTP verification result.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("The OTP must contain exactly four digits."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/web-qr-scan": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Link a web QR login or confirm a TV login from Flutter",
                    "description": "Requires a registered-device Sanctum session. The television type confirms a single unconsumed TV pairing; an omitted type authenticates a recent web QR session using the authenticated customer identity.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["session_id"], "properties": { "session_id": { "type": "string", "format": "uuid" }, "type": { "type": "string", "enum": ["television"] } } } } } },
                    "responses": { "200": json_response("QR session linked to the authenticated customer.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum token bound to a device is required."), "404": error_response("The QR session was not found or is no longer available."), "410": error_response("The web QR session expired."), "422": error_response("A valid session_id is required."), "503": error_response("The customer write database is not configured.") }
                }
            },
            "/api/tv/initiate-session": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Create a short-lived TV pairing session",
                    "description": "Creates an unconfirmed TV login session that expires after five minutes. The customer write database must be configured.",
                    "responses": {
                        "200": json_response("A TV pairing UUID and expiry time.", json!({ "type": "object", "required": ["session_id", "expires_at"] })),
                        "503": error_response("The customer write database is not configured.")
                    }
                }
            },
            "/api/tv/confrim-session": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Confirm a TV pairing session from an authenticated customer device",
                    "description": "Requires a device-bound Sanctum session. A pairing can be confirmed only once and before expiry. The existing misspelled PHP path is retained for client compatibility.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["session_id"], "properties": { "session_id": { "type": "string", "format": "uuid" } } } } } },
                    "responses": {
                        "200": json_response("TV pairing confirmed.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "404": error_response("Session not found or expired."),
                        "422": error_response("A valid session_id is required."),
                        "503": error_response("The customer write database is not configured.")
                    }
                }
            },
            "/api/tv/check-session": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Poll for TV pairing confirmation and issue a device-bound customer token once",
                    "description": "Public TV polling endpoint. A confirmed pairing UUID is atomically consumed before a Sanctum token and TV device record are created. Pairings expire after five minutes and cannot be consumed twice.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["session_id"], "properties": { "session_id": { "type": "string", "format": "uuid" }, "device_name": { "type": "string", "maxLength": 255 }, "platform": { "type": "string", "maxLength": 64 } } } } } },
                    "responses": {
                        "200": json_response("Authenticated customer profile and device-bound API token.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "404": error_response("The account associated with the pairing could not be found."),
                        "406": error_response("The account has reached its device limit."),
                        "409": error_response("The pairing session has already been consumed."),
                        "410": error_response("The pairing session is unconfirmed or expired."),
                        "422": error_response("A valid session_id and bounded device details are required."),
                        "503": error_response("The customer authentication write database is not configured.")
                    }
                }
            },
            "/api/device-sessions/revoke": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Revoke one customer device session",
                    "description": "Requires a short-lived Sanctum token with the device-sessions:manage ability and DB_WRITE_URL. A token cannot revoke itself; successful revocation consumes the management token and ends playback on the selected device.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["device_id"], "properties": { "device_id": { "type": "integer", "minimum": 1 } } } } } },
                    "responses": {
                        "200": json_response("The selected device session was revoked.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("The device-sessions:manage ability is required."),
                        "404": error_response("Device not found for this customer."),
                        "422": error_response("A management token cannot revoke itself, or device_id is invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/device-sessions/revoke-all": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Revoke all customer device sessions",
                    "description": "Requires a short-lived Sanctum token with the device-sessions:manage ability and DB_WRITE_URL. Ends active playback and revokes all Sanctum tokens and registered devices for the account, including the management token.",
                    "responses": {
                        "200": json_response("All device sessions were revoked.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("The device-sessions:manage ability is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/delete-search": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Delete one or all search history entries from the active profile",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Set id to remove one row, or type=clear_all to clear this profile's history. user_id is derived from the token.",
                    "parameters": [
                        query_parameter("id", "integer", false, "Search history row to remove."),
                        query_parameter("type", "string", false, "Set to clear_all to clear this active profile's history."),
                        query_parameter("profile_id", "integer", false, "If present, must match the active profile bound to the device.")
                    ],
                    "responses": {
                        "200": json_response("Search history was deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("An active profile is required."),
                        "404": error_response("Search history item not found."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/start-date": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "Start the authenticated customer's pay-per-view viewing window",
                    "description": "Matches Flutter's legacy start-date contract. The rental, payment, refund state, and access window are verified and locked for the authenticated user before first_play_date is set.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id", "entertainment_type"], "properties": { "entertainment_id": { "type": "string", "maxLength": 64 }, "entertainment_type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] } } } } } },
                    "responses": { "200": json_response("Whether an eligible rental window was started.", json!({ "type": "object", "properties": { "success": { "type": "boolean" } } })), "401": error_response("A valid customer Sanctum token is required."), "422": error_response("The rental content identifier or type is invalid."), "503": error_response("The scoped customer write database is not configured.") }
                }
            },
            "/api/check-movie-purchase": {
                "get": {
                    "tags": ["Playback"],
                    "summary": "Check the authenticated customer's movie PPV purchase",
                    "description": "Uses the Sanctum customer identity and applies PHP's active rental-window rule to customer-owned PPV records. Actual playback authorization separately verifies payment. Never trusts a caller-supplied user ID.",
                    "parameters": [query_parameter("movie_id", "string", true, "Movie catalog identifier.")],
                    "responses": { "200": json_response("Purchase status and PPV flag.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/check-episode-purchase": {
                "get": {
                    "tags": ["Playback"],
                    "summary": "Check the authenticated customer's episode PPV purchase",
                    "description": "Uses the Sanctum customer identity and applies PHP's active rental-window rule to customer-owned PPV records. Actual playback authorization separately verifies payment. Never trusts a caller-supplied user ID.",
                    "parameters": [query_parameter("episode_id", "string", true, "Episode identifier.")],
                    "responses": { "200": json_response("Purchase status and PPV flag.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/pay-per-view-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List public PPV movies, shows, seasons, episodes, and videos",
                    "description": "Matches the Flutter V3 catalog contract: a merged release-date-ordered list, with up to 20 items per enabled content type and optional page slicing. Customer identity and child-profile filtering are derived from the Sanctum device, never query user_id.",
                    "parameters": [
                        query_parameter("type", "string", false, "all, movie, tvshow, or video (default all)."),
                        query_parameter("page", "integer", false, "Positive page number (default 1)."),
                        query_parameter("per_page", "integer", false, "Positive page size; omit or use zero for all returned items."),
                        query_parameter("is_restricted", "integer", false, "Optional restriction filter; child profiles are always limited to unrestricted items.")
                    ],
                    "responses": { "200": json_response("Merged PPV catalog items in the Flutter poster resource shape.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "422": error_response("Invalid page or per_page value.") }
                }
            },
            "/api/v3/rented-content-list": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List the authenticated customer's active PPV rentals",
                    "description": "Returns the Flutter rental-history catalog groups for movies, TV shows, videos, seasons, and episodes. Records are scoped to the registered customer device and filtered by the PHP playback rental-window rules.",
                    "responses": {
                        "200": json_response("Grouped active PPV rental resources.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required.")
                    }
                }
            },
            "/api/playback/sessions/{session_id}/end": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "End a playback session owned by the authenticated device",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. The session must belong to the authenticated customer and the exact Sanctum device token. A successful first end records the same playback.session_ended diagnostic as PHP; the database revocation trigger still queues CDN token revocation.",
                    "parameters": [{ "name": "session_id", "in": "path", "required": true, "schema": { "type": "string", "format": "uuid" } }],
                    "responses": {
                        "200": json_response("Playback session ended.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "403": error_response("Playback session has expired or was revoked."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/v3/playback/sessions/{session_id}/end": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "End a playback session owned by the authenticated device",
                    "description": "Versioned customer-client route. The Rust handler scopes the session to the authenticated Sanctum token and device.",
                    "parameters": [{ "name": "session_id", "in": "path", "required": true, "schema": { "type": "string", "format": "uuid" } }],
                    "responses": { "200": json_response("Playback session ended.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum token is required."), "403": error_response("Playback session has expired or was revoked.") }
                }
            },
            "/api/v3/playback/sessions/{session_id}/heartbeat": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "Renew an active customer playback session",
                    "description": "Revalidates the registered Sanctum device, active profile, account, published content, licensing window, and current PPV or subscription entitlement before extending the 120-second session. Local media receives a short-lived APP_KEY-signed manifest URL, and configured Bunny assets receive a short-lived signed Bunny manifest route. Territory-restricted playback and commercial DRM remain unavailable unless separately configured.",
                    "parameters": [{ "name": "session_id", "in": "path", "required": true, "schema": { "type": "string", "format": "uuid" } }],
                    "requestBody": { "required": false, "content": { "application/json": { "schema": { "type": "object", "properties": { "format": { "type": "string", "enum": ["hls", "dash"] } } } } } },
                    "responses": { "200": json_response("Playback session expiry and renewed media URL.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum token bound to a device is required."), "403": error_response("The session or current playback entitlement is no longer valid."), "503": error_response("The linked media provider or DRM configuration is unavailable in the Rust service.") }
                }
            },
            "/api/v3/playback/details": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "Authorize and start customer playback",
                    "description": "Enforces account eligibility, the selected device profile, published content, licensing territory and dates, access entitlement, and concurrent stream limits before creating a playback session. Local and configured Bunny media return short-lived signed manifest URLs. Commercial DRM remains unavailable.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["id", "type", "profile_id"], "properties": { "id": { "type": "string", "maxLength": 64 }, "type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] }, "profile_id": { "type": "integer", "minimum": 1 }, "format": { "type": "string", "enum": ["hls", "dash"] } } } } } },
                    "responses": { "200": json_response("Playback session, qualities, and DRM state.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum token bound to a device is required."), "403": error_response("The customer, profile, content, or entitlement cannot be authorized."), "422": error_response("Invalid playback request fields."), "503": error_response("The media asset, provider, or DRM configuration is not ready for protected playback.") }
                }
            },
            "/api/v3/playback/media/{asset_id}/{file}": {
                "get": {
                    "tags": ["Playback"],
                    "summary": "Stream signed private media for a live playback session",
                    "description": "Validates the temporary Laravel APP_KEY signature, playback lease, Sanctum device, active profile, content assignment, entitlement, and quality limit on every request. Local HLS manifests are rewritten so each child rendition or segment receives its own short-lived signature. Supports byte ranges for local media files. S3/R2, DRM, and DASH segment signing are not supported by this route yet.",
                    "parameters": [
                        { "name": "asset_id", "in": "path", "required": true, "schema": { "type": "integer" } },
                        { "name": "file", "in": "path", "required": true, "schema": { "type": "string" } },
                        query_parameter("expires", "integer", true, "Unix timestamp when the signature expires."),
                        query_parameter("sessionId", "string", true, "Active playback session UUID."),
                        query_parameter("signature", "string", true, "Laravel-compatible HMAC signature.")
                    ],
                    "responses": { "200": { "description": "Manifest or media bytes." }, "206": { "description": "Requested byte range." }, "403": error_response("The signature, session, or playback entitlement is invalid."), "404": error_response("The media path does not exist."), "501": error_response("DASH segment signing is not implemented."), "503": error_response("The storage provider is not supported by this Rust route.") }
                }
            },
            "/api/v3/playback/bunny-manifest/{asset_id}": {
                "get": {
                    "tags": ["Playback"],
                    "summary": "Fetch the signed Bunny Stream master playlist",
                    "description": "Validates the short-lived Laravel signature and active playback session, device, profile, account, content assignment, territorial license, rental or subscription entitlement, and Bunny asset QC state. Filters variants to the customer's plan maximum and signs permitted Bunny CDN paths. The Bunny token key is read from Laravel-encrypted integration settings or the configured environment.",
                    "parameters": [
                        { "name": "asset_id", "in": "path", "required": true, "schema": { "type": "integer" } },
                        query_parameter("expires", "integer", true, "Unix timestamp when the signature expires."),
                        query_parameter("sessionId", "string", true, "Active playback session UUID."),
                        query_parameter("signature", "string", true, "Laravel-compatible HMAC signature.")
                    ],
                    "responses": { "200": { "description": "Filtered HLS master playlist." }, "403": error_response("The signature, session, or playback entitlement is invalid."), "404": error_response("The asset or session does not match."), "503": error_response("Bunny credentials, provider readiness, or permitted renditions are unavailable.") }
                }
            },
            "/api/v3/playback/diagnostics": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "Record a diagnostic event for an active playback session",
                    "description": "Requires the Sanctum token that owns the active session and DB_WRITE_URL. Client-supplied user or device identifiers are ignored.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["session_id"], "properties": { "session_id": { "type": "string", "format": "uuid" }, "error_code": { "type": "string", "enum": ["network_error", "decoder_error", "manifest_error", "license_error", "unknown_error"] }, "event_type": { "type": "string", "enum": ["startup_failed", "started", "rebuffered", "quality_changed"] }, "duration_ms": { "type": "integer", "minimum": 0, "maximum": 120000 }, "quality": { "type": "string", "enum": ["auto", "480p", "720p", "1080p", "1440p", "2160p"] } } } } } },
                    "responses": {
                        "202": json_response("Playback diagnostic recorded.", json!({ "type": "object", "properties": { "data": { "type": "object", "properties": { "recorded": { "type": "boolean" } } } } })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "404": error_response("Playback session not found."),
                        "422": error_response("The playback diagnostic fields are invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/user-profile-list": {
                "get": {
                    "tags": ["Account"],
                    "summary": "List profiles belonging to the authenticated customer",
                    "description": "Requires a valid Laravel Sanctum bearer token bound to a registered device. User identity is derived from the token; any user_id query parameter is ignored.",
                    "parameters": [
                        query_parameter("page", "integer", false, "Page number (default 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–50 (default 10).")
                    ],
                    "responses": {
                        "200": json_response("Profiles owned by the authenticated customer.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required.")
                    }
                }
            },
            "/api/delete-userprofile": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Delete a profile owned by the authenticated customer",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. The operation is scoped to the authenticated customer and refuses to remove the final parent profile.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["profile_id"], "properties": { "profile_id": { "type": "integer", "minimum": 1 } } } } } },
                    "responses": {
                        "200": json_response("Profile deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "404": error_response("Profile not found for this customer."),
                        "406": error_response("At least one parent profile is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/save-userprofile": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Create or update an authenticated customer's profile",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Profile ownership and subscription profile limits are enforced server-side. Avatar uploads are validated images limited to 5 MiB and stored in the shared public avatars directory.",
                    "requestBody": { "required": true, "content": { "multipart/form-data": { "schema": { "type": "object", "required": ["name"], "properties": { "id": { "type": "integer", "minimum": 1 }, "name": { "type": "string", "maxLength": 12 }, "is_child_profile": { "oneOf": [{ "type": "boolean" }, { "type": "integer", "enum": [0, 1] }] }, "avatar": { "type": "string", "maxLength": 2048 }, "file_url": { "type": "string", "format": "binary" } } } } } },
                    "responses": {
                        "200": json_response("The customer's profiles and saved profile.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "406": error_response("The profile limit for this plan has been reached or a parent profile is required."),
                        "422": error_response("The profile fields or avatar are invalid."),
                        "503": error_response("The customer write database is not configured.")
                    }
                }
            },
            "/api/select-userprofile/{profile_id}": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Select a customer profile for the current device",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. The selected profile must belong to the authenticated customer. Selecting a parent profile while parental lock is enabled requires the account PIN; legacy plain PIN values are upgraded to bcrypt after successful verification.",
                    "parameters": [{ "name": "profile_id", "in": "path", "required": true, "schema": { "type": "integer", "minimum": 1 } }],
                    "requestBody": { "required": false, "content": { "application/json": { "schema": { "type": "object", "properties": { "pin": { "type": "array", "maxItems": 8, "items": { "type": "string", "pattern": "^[0-9]$" } } } } } } },
                    "responses": {
                        "200": json_response("The selected profile and profile list.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "404": error_response("Profile not found for this customer."),
                        "406": error_response("A valid parental PIN is required."),
                        "503": error_response("The customer write database is not configured.")
                    }
                }
            },
            "/api/get-userprofile/{profile_id}": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Get a profile owned by the authenticated customer",
                    "parameters": [{ "name": "profile_id", "in": "path", "required": true, "schema": { "type": "integer", "minimum": 1 } }],
                    "responses": {
                        "200": json_response("Profile details.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "404": error_response("Profile not found for this customer.")
                    }
                }
            },
            "/api/notification-count": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Get the authenticated customer's unread notification count",
                    "description": "Requires a valid Laravel Sanctum bearer token bound to a registered device. The customer identity is derived from that token.",
                    "responses": {
                        "200": json_response("Unread notification count.", json!({ "type": "object", "required": ["status", "data"], "properties": { "status": { "type": "boolean" }, "data": { "type": "integer", "minimum": 0 } } })),
                        "401": error_response("A valid customer Sanctum token is required.")
                    }
                }
            },
            "/api/notification-list": {
                "get": {
                    "tags": ["Account"],
                    "summary": "List the authenticated customer's latest notifications",
                    "description": "Returns at most 100 notifications owned by the Sanctum customer. type=mark_as_read marks existing unread notifications as read before returning the list.",
                    "parameters": [query_parameter("type", "string", false, "Use mark_as_read to mark all current notifications as read.")],
                    "responses": {
                        "200": json_response("Customer notifications in the legacy mobile response shape.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required.")
                    }
                }
            },
            "/api/notification-mark-all-read": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Mark all of the authenticated customer's notifications as read",
                    "description": "Updates only unread notification rows owned by the authenticated Sanctum customer.",
                    "responses": {
                        "200": json_response("Unread notifications were marked as read.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required.")
                    }
                }
            },
            "/api/notification/{id}/mark-read": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Mark one of the authenticated customer's notifications as read",
                    "parameters": [{ "name": "id", "in": "path", "required": true, "schema": { "type": "string" } }],
                    "responses": {
                        "200": json_response("Notification was marked as read.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "404": error_response("Notification not found for this customer.")
                    }
                }
            },
            "/api/v3/delete-notification": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Delete notifications owned by the authenticated customer",
                    "description": "Accepts id as a comma-separated notification ID list, or type=all. Ownership is verified before any selected notification is deleted.",
                    "parameters": [
                        query_parameter("id", "string", false, "One or more comma-separated notification IDs."),
                        query_parameter("type", "string", false, "Set to all to delete all notifications for the authenticated customer.")
                    ],
                    "responses": {
                        "200": json_response("Notifications were deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("A notification id or type=all is required."),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "404": error_response("A selected notification was not found for this customer.")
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
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 100)."),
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
            "/api/faq-list": {
                "get": {
                    "tags": ["Help"],
                    "summary": "List FAQs for the Flutter client",
                    "parameters": [query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 100).")],
                    "responses": { "200": json_response("Localized public FAQs.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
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
            "/api/page-list": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "List published CMS pages for web and mobile clients",
                    "parameters": [query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")],
                    "responses": { "200": json_response("Published page links.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/onboarding-data-list": {
                "get": {
                    "tags": ["Content & CMS"],
                    "summary": "List active onboarding slides for mobile clients",
                    "parameters": [
                        query_parameter("page", "integer", false, "Page number (default 1)."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": { "200": json_response("Active onboarding slides.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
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
            "/api/coming-soon": {
                "get": {
                    "tags": ["Catalog"],
                    "summary": "List upcoming published releases for legacy Flutter clients",
                    "description": "Compatibility alias for the unversioned endpoint used by current Flutter builds; applies the same publication, release-date, content-type, and restriction filters as the v3 route.",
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
            "/api/save-rating": {
                "post": {
                    "tags": ["Reviews"],
                    "summary": "Create or update the authenticated customer's review",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. The stored user ID always comes from the token; client user IDs are ignored.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id", "rating"], "properties": { "entertainment_id": { "type": "integer", "minimum": 1 }, "rating": { "type": "number", "minimum": 1, "maximum": 5 }, "review": { "type": "string", "maxLength": 1000 } } } } } },
                    "responses": {
                        "200": json_response("The customer's review was saved.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("The review fields are invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/delete-rating": {
                "post": {
                    "tags": ["Reviews"],
                    "summary": "Delete the authenticated customer's review",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. A review owned by another account cannot be deleted.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["id"], "properties": { "id": { "type": "integer", "minimum": 1 } } } } } },
                    "responses": {
                        "200": json_response("The customer's review was deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "404": error_response("Review not found for this customer."),
                        "422": error_response("A valid review ID is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/save-review": {
                "post": {
                    "tags": ["Reviews"],
                    "summary": "Create or update the authenticated customer's review (web alias)",
                    "description": "Uses the same owner-scoped behavior and payload as POST /api/save-rating.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id", "rating"], "properties": { "entertainment_id": { "type": "integer", "minimum": 1 }, "rating": { "type": "number", "minimum": 1, "maximum": 5 }, "review": { "type": "string", "maxLength": 1000 } } } } } },
                    "responses": { "200": json_response("The customer's review was saved.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum token bound to a device is required."), "422": error_response("The review fields are invalid.") }
                }
            },
            "/api/delete-review": {
                "post": {
                    "tags": ["Reviews"],
                    "summary": "Delete the authenticated customer's review (web alias)",
                    "description": "Uses the same owner-scoped behavior and payload as POST /api/delete-rating.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["id"], "properties": { "id": { "type": "integer", "minimum": 1 } } } } } },
                    "responses": { "200": json_response("The customer's review was deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum token bound to a device is required."), "404": error_response("Review not found for this customer.") }
                }
            },
            "/api/save-reminder": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Create or update an upcoming-title reminder",
                    "description": "Requires a registered-device Sanctum session, an active owned profile, and DB_WRITE_URL. Profile identity is resolved from the device; a supplied profile_id must match it.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id", "is_remind"], "properties": { "entertainment_id": { "type": "integer", "minimum": 1 }, "profile_id": { "type": "integer" }, "is_remind": { "type": "integer", "enum": [0, 1] }, "release_date": { "type": "string", "format": "date" } } } } } },
                    "responses": {
                        "200": json_response("The reminder was saved.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "403": error_response("An active owned profile is required."),
                        "422": error_response("The reminder fields are invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/delete-reminder": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Delete upcoming-title reminders",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Deletes are scoped to the authenticated customer and accept one or more entertainment IDs.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["id"], "properties": { "id": { "oneOf": [{ "type": "integer" }, { "type": "string", "description": "Comma-separated entertainment IDs." }, { "type": "array", "items": { "type": "integer" } }] } } } } } },
                    "responses": {
                        "200": json_response("The reminder was deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "400": error_response("No matching reminder was found."),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("At least one reminder content ID is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/save-likes": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Set a like state for customer content",
                    "description": "Requires a registered-device Sanctum session, active owned profile, and DB_WRITE_URL. user_id and profile identity are resolved server-side.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id", "is_like", "type"], "properties": { "entertainment_id": { "type": "integer", "minimum": 1 }, "is_like": { "type": "integer", "enum": [0, 1] }, "type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] }, "profile_id": { "type": "integer" } } } } } },
                    "responses": {
                        "200": json_response("The customer's like state was updated.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "403": error_response("An active owned profile is required."),
                        "404": error_response("Content not found."),
                        "422": error_response("The like fields are invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/save-entertainment-views": {
                "post": {
                    "tags": ["Playback"],
                    "summary": "Record a customer's first content view",
                    "description": "Requires a registered-device Sanctum session, an active owned profile, and DB_WRITE_URL. user_id is always derived from the token.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id"], "properties": { "entertainment_id": { "type": "integer", "minimum": 1 }, "entertainment_type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video"] }, "profile_id": { "type": "integer" } } } } } },
                    "responses": {
                        "200": json_response("The view was recorded or already existed.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "403": error_response("An active owned profile is required."),
                        "422": error_response("The view fields are invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/save-download": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Store customer-owned download metadata",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. This stores download metadata only; it does not grant playback or download entitlement.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["entertainment_id", "entertainment_type"], "properties": { "entertainment_id": { "type": "integer", "minimum": 1 }, "entertainment_type": { "type": "string", "enum": ["movie", "episode", "video"] }, "is_download": { "type": "integer", "enum": [0, 1] }, "type": { "type": "string", "maxLength": 50 }, "quality": { "type": "string", "maxLength": 100 }, "url": { "type": "string", "maxLength": 4096 }, "device_id": { "type": "string", "maxLength": 191 } } } } } },
                    "responses": {
                        "200": json_response("Download metadata was registered.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "422": error_response("The download metadata is invalid."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/delete-download": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Delete the customer's download metadata",
                    "description": "Requires a registered-device Sanctum session and DB_WRITE_URL. Only rows owned by the authenticated customer can be deleted.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["id"], "properties": { "id": { "oneOf": [{ "type": "integer" }, { "type": "string", "description": "Comma-separated download record IDs." }, { "type": "array", "items": { "type": "integer" } }] } } } } } },
                    "responses": {
                        "200": json_response("Download metadata was deleted.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token bound to a device is required."),
                        "404": error_response("No matching download was found for this customer."),
                        "422": error_response("At least one valid download ID is required."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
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
            "/api/tvshows/{tvshow}/plan-level": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Get a TV show's subscription plan level",
                    "parameters": [{ "name": "tvshow", "in": "path", "required": true, "schema": { "type": "string" }, "description": "TV show identifier." }],
                    "responses": { "200": json_response("The plan level, or null when the TV show or assigned plan is unavailable.", json!({ "type": "object", "properties": { "level": { "type": ["integer", "null"] } } })) }
                }
            },
            "/api/v3/channel-list": {
                "get": {
                    "tags": ["Live TV"],
                    "summary": "List public Live TV channels for mobile clients",
                    "parameters": [
                        query_parameter("category_id", "integer", false, "Optional channel category ID filter."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": { "200": json_response("Public Live TV channel metadata without stream origins.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/channel-list": {
                "get": {
                    "tags": ["Live TV"],
                    "summary": "List public Live TV channels for Flutter clients",
                    "parameters": [
                        query_parameter("category_id", "integer", false, "Filter channels by category ID."),
                        query_parameter("per_page", "integer", false, "Results per page; clamped to 1–100 (default 10).")
                    ],
                    "responses": { "200": json_response("Public Live TV channels.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/subscription/plans": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "List active public subscription plans",
                    "parameters": [query_parameter("per_page", "integer", false, "Results per page; clamped to 1–50 (default 50).")],
                    "responses": { "200": json_response("Active BDT subscription plans.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/plan-list": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "List active subscription plans using the Flutter API path",
                    "parameters": [query_parameter("per_page", "integer", false, "Results per page; clamped to 1–50 (default 50).")],
                    "responses": { "200": json_response("Active BDT subscription plans.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/save-subscription-details": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Reject deprecated client-recorded subscription payments",
                    "description": "Requires customer authentication and returns HTTP 410, matching PHP. Subscription purchases must use a verified payment-provider checkout flow.",
                    "responses": { "401": error_response("A valid customer Sanctum bearer token is required."), "410": { "description": "Direct client payment recording is no longer supported.", "content": { "application/json": { "schema": { "type": "object", "properties": { "status": { "type": "boolean", "example": false }, "message": { "type": "string", "example": "Direct client payment recording is no longer supported." } } } } } } }
                }
            },
            "/api/save-payment-pay-per-view": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Reject deprecated client-recorded PPV payments",
                    "description": "This legacy Flutter compatibility endpoint is public like PHP and always returns HTTP 410. PPV purchases must use a verified payment-provider checkout flow.",
                    "responses": { "410": { "description": "Direct client payment recording is no longer supported." } }
                }
            },
            "/api/coupon-list": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "List active customer coupons",
                    "description": "Requires customer authentication. Lists active coupons inside their configured date windows, optionally scoped to a subscription plan and partial coupon code.",
                    "parameters": [
                        query_parameter("plan_id", "integer", false, "Filter to coupons mapped to this existing subscription plan."),
                        query_parameter("coupon_code", "string", false, "Partial case-insensitive database search for a coupon code."),
                        query_parameter("per_page", "integer", false, "Items per page, clamped to 1–100 (default 10)."),
                        query_parameter("page", "integer", false, "Page number (default 1).")
                    ],
                    "responses": { "200": json_response("Active coupon records and pagination metadata.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "422": error_response("The plan_id or per_page query value is invalid.") }
                }
            },
            "/api/v3/coupon/validate": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Validate an active subscription coupon",
                    "description": "Checks the coupon's date window, optional subscription-plan mapping, global redemption limit, and authenticated customer's per-user limit. Does not reserve or redeem the coupon.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["coupon_code"], "properties": { "coupon_code": { "type": "string" }, "plan_id": { "oneOf": [{ "type": "integer", "minimum": 1 }, { "type": "string", "format": "uuid" }] }, "content_id": { "type": "integer" }, "content_type": { "type": "string" } } } } } },
                    "responses": { "200": json_response("Coupon validity and discount details.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "404": error_response("Invalid or expired coupon code."), "422": error_response("The plan is invalid, coupon is not applicable, or the redemption limit was reached.") }
                }
            },
            "/api/v3/subscription/trial-enrollment": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Return the configured response for card-based trial enrollment",
                    "description": "Requires a valid customer Sanctum token. This flow is intentionally disabled for Bangladesh checkout; eligible customers can start no-card trials through the normal subscription checkout flow.",
                    "responses": { "401": error_response("A valid customer Sanctum bearer token is required."), "422": error_response("International SetupIntent trial enrollment is disabled for Bangladesh checkout.") }
                }
            },
            "/api/v3/subscription/cancel": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Schedule cancellation of the authenticated customer's active subscription",
                    "description": "Synchronizes cancellation with Stripe, Razorpay, or Paystack before recording cancel-at-period-end. In-app subscriptions must be cancelled through Apple or Google. Provider credentials are read only from the Rust service environment.",
                    "responses": { "200": json_response("Cancellation was scheduled for period end.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("No active subscription was found."), "422": error_response("Provider credentials are missing or an in-app subscription must be cancelled in its store."), "502": error_response("The payment provider could not confirm cancellation.") }
                }
            },
            "/api/v3/subscription/process-payment": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Start an authenticated subscription checkout",
                    "description": "Recalculates plan pricing and trial eligibility from database state. Activates eligible no-card trials or free subscriptions and otherwise creates an SSLCOMMERZ checkout session. Native Rust payment verification fulfills paid subscriptions; PHP callback and IPN routes remain available for gateway callbacks.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["plan_id"], "properties": { "plan_id": { "oneOf": [{ "type": "integer", "minimum": 1 }, { "type": "string", "format": "uuid" }] }, "payment_method": { "type": "string", "enum": ["sslcommerz", "free"] }, "coupon_code": { "type": "string" }, "coupon_id": { "type": "integer", "minimum": 1 }, "use_trial": { "type": "boolean" }, "enroll_trial_only": { "type": "boolean" }, "cus_phone": { "type": "string" } } } } } },
                    "responses": { "200": json_response("Activated trial/free subscription or SSLCOMMERZ checkout session.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Selected plan is invalid or inactive."), "409": error_response("Coupon reservation is no longer available."), "422": error_response("Checkout method, currency, or customer phone is invalid."), "503": error_response("Customer write database or SSLCOMMERZ credentials are unavailable."), "502": error_response("SSLCOMMERZ could not initialize a checkout session.") }
                }
            },
            "/api/v3/subscription/verify-payment": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Verify an authenticated customer's SSLCOMMERZ subscription payment",
                    "description": "Loads the transaction scoped to the authenticated account, validates provider transaction ID, amount, and currency directly with SSLCOMMERZ, holds risk-flagged payments, and atomically fulfills the subscription, transaction ledger, entitlement period, and coupon redemption. Repeated verification returns the existing subscription resource.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["gateway", "tran_id"], "properties": { "gateway": { "type": "string", "enum": ["sslcommerz"] }, "tran_id": { "type": "string", "maxLength": 191 }, "val_id": { "type": "string", "maxLength": 191 } } } } } },
                    "responses": { "200": json_response("Verified subscription resource.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("SSLCOMMERZ transaction or active subscription plan was not found for this account."), "409": error_response("Payment is held for risk review or its transaction state changed."), "400": error_response("SSLCOMMERZ transaction is pending, failed, or mismatched."), "500": error_response("Payment verification failed; provider or credential verification did not complete.") }
                }
            },
            "/api/v3/user/subscription/sync-in-app-purchase": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Synchronize the authenticated customer's app-store subscription",
                    "description": "Queries RevenueCat server-side for this customer's configured entitlement, maps its product to an active plan, and idempotently records or updates subscription access. The client cannot submit receipts, prices, or plan identifiers.",
                    "security": [{ "sanctumBearer": [] }],
                    "responses": { "200": json_response("Current RevenueCat entitlement and subscription resource, or the remaining non-store subscription if the entitlement is inactive.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("Authentication is required."), "502": error_response("Unable to verify the current store subscription."), "503": error_response("The customer writer database is not configured.") }
                }
            },
            "/api/v3/subscription/trial-eligibility": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Evaluate free-trial eligibility for the authenticated customer",
                    "description": "Requires a Sanctum customer token. Applies the most specific active trial policy, regional restrictions, policy and legacy redemption counts, and the configured eligibility rule. Country headers are trusted only from configured proxy CIDRs.",
                    "parameters": [
                        query_parameter("plan_id", "string", true, "Internal plan ID or public UUID."),
                        query_parameter("country_code", "string", false, "Optional country code, matching the PHP endpoint behavior.")
                    ],
                    "responses": { "200": json_response("Trial eligibility result.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Selected plan is invalid or inactive."), "422": error_response("The plan ID or country code is invalid.") }
                }
            },
            "/api/v3/subscription/calculate-price": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Calculate subscription plan pricing",
                    "description": "Resolves active plan pricing, trusted regional price, plan and coupon discounts, tax breakdown, currency precision, and (when authenticated) trial eligibility from database state.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["plan_id"], "properties": { "plan_id": { "oneOf": [{ "type": "integer", "minimum": 1 }, { "type": "string", "format": "uuid" }] }, "coupon_code": { "type": "string" }, "coupon_id": { "type": "integer", "minimum": 1 } } } } } },
                    "responses": { "200": json_response("Plan price, discounts, taxes, and currency.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "404": error_response("Selected plan is inactive."), "422": error_response("Pricing, coupon, or input validation failed.") }
                }
            },
            "/api/v3/mobile/payment-intent": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Return the disabled mobile card-payment checkout policy",
                    "description": "Requires an authenticated customer. Validates the request shape, then returns HTTP 410 because new customer purchases use the Bangladesh SSLCOMMERZ checkout.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["purchase_type"], "properties": { "purchase_type": { "type": "string", "enum": ["subscription", "pay_per_view"] }, "plan_id": { "type": "integer" }, "movie_id": { "type": "integer" }, "type": { "type": "string", "enum": ["movie", "tvshow", "video", "episode", "season"] }, "coupon_code": { "type": "string" }, "coupon_id": { "type": "integer" } } } } } },
                    "responses": { "410": error_response("Mobile payment checkout is unavailable. Complete purchases through the Bangladesh SSLCOMMERZ checkout."), "401": error_response("A valid customer Sanctum bearer token is required."), "422": error_response("The mobile checkout request fields are invalid.") }
                }
            },
            "/api/v3/mobile/verify-payment-intent": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Return the disabled mobile card-payment verification policy",
                    "description": "Requires an authenticated customer. Validates the PaymentIntent identifier, then returns HTTP 410; use the Bangladesh SSLCOMMERZ checkout for new purchases.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["payment_intent_id"], "properties": { "payment_intent_id": { "type": "string", "maxLength": 191 } } } } } },
                    "responses": { "410": error_response("Mobile payment verification is disabled. Use the Bangladesh SSLCOMMERZ checkout for new purchases."), "401": error_response("A valid customer Sanctum bearer token is required."), "422": error_response("The PaymentIntent identifier is invalid.") }
                }
            },
            "/api/v3/user/subscription": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Get the authenticated customer's active subscription",
                    "description": "Requires a customer Sanctum token. Returns the active subscription, resolved plan and limitations, latest subscription transaction, days remaining, and expiry state for that same authenticated user.",
                    "responses": { "200": json_response("Current subscription snapshot or an explicit no-active-subscription result.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required.") }
                }
            },
            "/api/user-subscription_histroy": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Get the authenticated Flutter customer's subscription history",
                    "description": "Returns all non-deleted subscription records for the authenticated customer, newest first, with dates formatted using the configured default date format.",
                    "responses": { "200": json_response("Flutter-compatible subscription resource list.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required.") }
                }
            },
            "/api/v3/user/billing-history": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Get authenticated subscription and pay-per-view billing history",
                    "description": "Requires a customer Sanctum token. Verified payment, entitlement, refunds, legacy transactions, trial rows, and PPV records are always scoped to the authenticated user.",
                    "responses": { "200": json_response("Subscription and pay-per-view billing history.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required.") }
                }
            },
            "/api/v3/payments/sslcommerz/status/{tran_id}": {
                "get": {
                    "tags": ["Payments"],
                    "summary": "Read the authenticated customer's SSLCOMMERZ transaction state",
                    "description": "The transaction is scoped to the authenticated Sanctum customer. Browser-supplied provider status is ignored; provider verification and fulfillment are handled by server callbacks or explicit verification endpoints.",
                    "parameters": [{"name": "tran_id", "in": "path", "required": true, "schema": {"type": "string", "maxLength": 191}}],
                    "responses": {"200": json_response("Transaction state and purchase details.", json!({"type": "object", "properties": {"data": {"type": "object", "properties": {"tran_id": {"type": "string"}, "purchase_type": {"type": "string"}, "purchase_id": {"type": "integer"}, "amount_minor": {"type": "integer"}, "currency": {"type": "string"}, "fulfilled": {"type": "boolean"}, "fulfilled_at": {"type": ["string", "null"]}, "risk_level": {"type": ["integer", "null"]}, "bank_tran_id": {"type": ["string", "null"]}, "status": {"type": "string"}}}}})), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Transaction not found for this account."), "422": error_response("Transaction identifier is invalid.") }
                }
            },
            "/api/download-invoice/{id}": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Generate or retrieve an invoice for an owned subscription",
                    "description": "Requires customer authentication and verifies subscription ownership before writing a PDF into shared public invoice storage.",
                    "parameters": [{"name": "id", "in": "path", "required": true, "schema": {"type": "integer", "minimum": 1}}],
                    "responses": {"200": json_response("Public invoice URL.", json!({"type": "object", "properties": {"status": {"type": "boolean"}, "invoice_url": {"type": "string", "format": "uri"}}})), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Subscription not found for this account.")}
                }
            },
            "/api/download-payment-invoice/{id}": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Generate or retrieve an invoice for an owned fulfilled subscription payment",
                    "description": "Requires customer authentication and scopes the fulfilled subscription payment to the authenticated customer.",
                    "parameters": [{"name": "id", "in": "path", "required": true, "schema": {"type": "integer", "minimum": 1}}],
                    "responses": {"200": json_response("Public invoice URL.", json!({"type": "object", "properties": {"status": {"type": "boolean"}, "invoice_url": {"type": "string", "format": "uri"}}})), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Subscription payment not found for this account.")}
                }
            },
            "/api/pay-per-view-invoice/{id}": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Generate or retrieve an invoice for an owned pay-per-view rental",
                    "description": "Requires customer authentication and verifies rental ownership before writing a PDF into shared public invoice storage.",
                    "parameters": [{"name": "id", "in": "path", "required": true, "schema": {"type": "integer", "minimum": 1}}],
                    "responses": {"200": json_response("Public invoice URL.", json!({"type": "object", "properties": {"status": {"type": "boolean"}, "invoice_url": {"type": "string", "format": "uri"}}})), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Pay-per-view purchase not found for this account.")}
                }
            },
            "/api/transaction-history": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Get authenticated Flutter customer's pay-per-view rental history",
                    "description": "Requires a registered-device Sanctum session. Returns this account's paginated rental records, related content names, display date fields, and configured pagination metadata.",
                    "parameters": [query_parameter("per_page", "integer", false, "Items per page, clamped to 1–100 (default 10)."), query_parameter("page", "integer", false, "Page number (default 1).")],
                    "responses": { "200": json_response("Customer-owned PPV rental transactions.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A registered customer device token is required."), "422": error_response("The per_page query value is invalid.") }
                }
            },
            "/api/cancle-subscription": {
                "post": {
                    "tags": ["Subscriptions"],
                    "summary": "Cancel the authenticated customer's selected subscription",
                    "description": "Implements Flutter's legacy endpoint. The subscription ID is required and ownership is derived from the authenticated Sanctum customer; a request user_id is never trusted. Cancellation uses the legacy immediate cancel state and requires DB_WRITE_URL.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["id"], "properties": { "id": { "type": "integer", "minimum": 1 } } } } } },
                    "responses": {
                        "200": json_response("Subscription cancelled.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })),
                        "401": error_response("A valid customer Sanctum token is required."),
                        "404": error_response("No owned active subscription matches the identifier."),
                        "503": error_response("The scoped customer write database is not configured.")
                    }
                }
            },
            "/api/me/privacy-requests": {
                "get": {
                    "tags": ["Account"],
                    "summary": "List the authenticated customer's privacy requests",
                    "description": "Returns up to 50 latest privacy requests belonging to the authenticated customer.",
                    "responses": { "200": json_response("Customer-owned privacy request summaries.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required.") }
                },
                "post": {
                    "tags": ["Account"],
                    "summary": "Submit an account access/export or deletion request",
                    "description": "Requires a verified account email. The customer may have only one active privacy request. Creation and its audit event are committed atomically.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["request_type"], "properties": { "request_type": { "type": "string", "enum": ["access_export", "account_deletion"] }, "customer_note": { "type": "string", "maxLength": 2000 } } } } } },
                    "responses": { "201": json_response("Created customer privacy request.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "422": error_response("The type, note, email verification, or active-request check failed.") }
                }
            },
            "/api/me/privacy-requests/{requestId}/export": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Download the authenticated customer's completed privacy export",
                    "description": "Checks request ownership, resolved export state, retention expiry, and a canonical path beneath private storage before returning the JSON archive as an attachment.",
                    "parameters": [{ "name": "requestId", "in": "path", "required": true, "schema": { "type": "string", "format": "uuid" } }],
                    "responses": { "200": { "description": "Customer-owned privacy export JSON archive.", "content": { "application/json": { "schema": { "type": "object" } } } }, "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Privacy request or export archive was not found."), "409": error_response("Export is not completed."), "410": error_response("The export has expired under its retention policy.") }
                }
            },
            "/api/me/marketing-consents": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Get email and push marketing preferences",
                    "description": "Requires customer authentication. Missing channel records are returned as not consented; only the authenticated customer's rows are read.",
                    "responses": { "200": json_response("Email and push consent state.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required.") }
                },
                "put": {
                    "tags": ["Account"],
                    "summary": "Update one marketing preference",
                    "description": "Requires customer authentication. The account-scoped write and consent-history event are atomic; history is recorded only when consent state changes.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["channel", "consented"], "properties": { "channel": { "type": "string", "enum": ["email", "push"] }, "consented": { "type": "boolean" } } } } } },
                    "responses": { "200": json_response("Updated channel consent.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "422": error_response("The channel or consent value is invalid.") }
                }
            },
            "/api/marketing/unsubscribe/{token}": {
                "get": {
                    "tags": ["Account"],
                    "summary": "Display the one-time marketing email unsubscribe confirmation",
                    "parameters": [{ "name": "token", "in": "path", "required": true, "schema": { "type": "string", "pattern": "^[A-Fa-f0-9]{64}$" } }],
                    "responses": { "200": { "description": "HTML unsubscribe confirmation page", "content": { "text/html": { "schema": { "type": "string" } } } }, "404": error_response("The unsubscribe token is invalid or unavailable.") }
                },
                "post": {
                    "tags": ["Account"],
                    "summary": "Unsubscribe from marketing email",
                    "description": "Consumes a one-time hashed delivery token, clears email consent, records the consent event, and invalidates the token atomically.",
                    "parameters": [{ "name": "token", "in": "path", "required": true, "schema": { "type": "string", "pattern": "^[A-Fa-f0-9]{64}$" } }],
                    "responses": { "200": { "description": "HTML confirmation page", "content": { "text/html": { "schema": { "type": "string" } } } }, "404": error_response("The unsubscribe token is invalid or unavailable.") }
                }
            },
            "/api/marketing/open/{token}": {
                "get": {
                    "tags": ["Marketing"],
                    "summary": "Record an email campaign open",
                    "description": "Records the first open for a sent delivery only while its campaign is published and unexpired. Returns the uncached one-pixel GIF used by email clients.",
                    "parameters": [{ "name": "token", "in": "path", "required": true, "schema": { "type": "string", "pattern": "^[A-Fa-f0-9]{64}$" } }],
                    "responses": { "200": { "description": "Tracking pixel", "content": { "image/gif": { "schema": { "type": "string", "format": "binary" } } } }, "404": error_response("Invalid tracking token.") }
                }
            },
            "/api/marketing/click/{token}": {
                "get": {
                    "tags": ["Marketing"],
                    "summary": "Record a campaign click and redirect to its destination",
                    "description": "Tracks only a sent delivery for a published, unexpired campaign. Variant B may use its configured destination; redirects are limited to absolute HTTP(S) URLs.",
                    "parameters": [{ "name": "token", "in": "path", "required": true, "schema": { "type": "string", "pattern": "^[A-Fa-f0-9]{64}$" } }],
                    "responses": { "302": { "description": "Redirect to the validated campaign destination", "headers": { "Location": { "schema": { "type": "string", "format": "uri" } } } }, "404": error_response("Invalid tracking token or destination.") }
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
            "/api/v3/pay-per-view/calculate-price": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Calculate pay-per-view price and active taxes",
                    "description": "Loads the catalog price server-side, applies active tax rules, and returns the default currency. Accepts UUID catalog IDs and legacy numeric video IDs. The legacy coupon_code input is ignored by PHP pricing and remains non-applicable here.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["movie_id", "type"], "properties": { "movie_id": { "oneOf": [{ "type": "integer", "minimum": 1 }, { "type": "string", "format": "uuid" }] }, "type": { "type": "string", "enum": ["movie", "tvshow", "video", "episode", "season"] }, "coupon_code": { "type": "string" } } } } } },
                    "responses": { "200": json_response("Price, taxes, and currency.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "404": error_response("Content not found."), "422": error_response("The content ID or type is invalid.") }
                }
            },
            "/api/v3/pay-per-view/process-payment": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Create a PPV rental or start an SSLCOMMERZ checkout",
                    "description": "Requires an authenticated Sanctum customer. The server recalculates the total from catalog and tax records; client-supplied prices are ignored. A zero-price title is rented directly, otherwise an SSLCOMMERZ payment record and redirect session are created.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["movie_id", "type", "payment_method"], "properties": { "movie_id": { "type": "integer", "minimum": 1 }, "type": { "type": "string", "enum": ["movie", "tvshow", "video", "episode"] }, "payment_method": { "type": "string", "enum": ["sslcommerz", "free"] }, "cus_phone": { "type": "string" } } } } } },
                    "responses": { "200": json_response("Rental confirmation or SSLCOMMERZ checkout redirect details.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("Content not found."), "422": error_response("Invalid checkout method, phone number, content, or free checkout eligibility."), "502": error_response("SSLCOMMERZ could not initialize the checkout session."), "503": error_response("Write database or payment gateway configuration is unavailable.") }
                }
            },
            "/api/v3/pay-per-view/verify-payment": {
                "post": {
                    "tags": ["Commercial"],
                    "summary": "Verify an authenticated customer's SSLCOMMERZ PPV payment",
                    "description": "Loads the transaction scoped to the authenticated account, validates it directly with SSLCOMMERZ, checks provider transaction ID, amount and currency, holds risk-flagged payments, and creates the rental and transaction ledger in one idempotent database transaction.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["gateway", "tran_id"], "properties": { "gateway": { "type": "string", "enum": ["sslcommerz"] }, "tran_id": { "type": "string", "maxLength": 191 }, "val_id": { "type": "string", "maxLength": 191 } } } } } },
                    "responses": { "200": json_response("Verified PPV rental record.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "401": error_response("A valid customer Sanctum bearer token is required."), "404": error_response("SSLCOMMERZ transaction record not found for this account."), "409": error_response("Payment is held for risk review or its transaction state changed."), "400": error_response("SSLCOMMERZ transaction is pending, failed, or mismatched."), "500": error_response("Payment verification failed; provider or credential verification did not complete.") }
                }
            },
            "/api/payment-methods": {
                "get": {
                    "tags": ["Commercial"],
                    "summary": "Get Flutter SSLCOMMERZ payment gateway availability",
                    "description": "Returns only non-secret gateway availability, sandbox flag, BDT currency, Bangladesh country, and configured display timezone.",
                    "responses": { "200": json_response("Public payment method availability.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/app-configuration": {
                "get": {
                    "tags": ["Platform"],
                    "summary": "Get legacy Flutter app configuration",
                    "description": "Returns the mobile configuration payload, including supported public legacy setting keys, currency, taxes, feature availability, and runtime flags. Payment credentials are never included.",
                    "responses": { "200": json_response("Flutter app configuration.", json!({ "type": "object" })) }
                }
            },
            "/api/v3/ads/display": {
                "get": {
                    "tags": ["Marketing"],
                    "summary": "Get eligible display ad campaigns",
                    "description": "Returns active campaigns with 30-minute delivery tokens. Campaign consent, daily budget, frequency caps, and viewer binding are enforced server-side.",
                    "responses": { "200": json_response("Eligible display campaigns.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })) }
                }
            },
            "/api/v3/ads/events": {
                "post": {
                    "tags": ["Marketing"],
                    "summary": "Record a display ad event",
                    "description": "Requires a valid delivery token bound to the issuing viewer or IP. The supplied consent flag is not trusted; consent is read from the account record.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["delivery_id", "campaign_id", "event_type", "consent_verified"], "properties": { "delivery_id": { "type": "string", "format": "uuid" }, "campaign_id": { "type": "string", "format": "uuid" }, "event_type": { "type": "string", "enum": ["impression", "completion", "click"] }, "consent_verified": { "type": "boolean" } } } } } },
                    "responses": { "201": { "description": "Event recorded." }, "200": { "description": "Duplicate event was ignored." }, "403": { "description": "Invalid delivery token or missing consent." }, "429": { "description": "Daily frequency cap reached." } }
                }
            },
            "/api/v3/analytics/anonymous-identity": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Issue or renew an anonymous analytics viewer identity",
                    "description": "Public and rate limited. Returns a signed anon_v2 viewer key compatible with the PHP analytics ingestion service. Existing valid anon_v1/anon_v2 keys are renewed; invalid or expired keys receive a new identity.",
                    "requestBody": { "required": false, "content": { "application/json": { "schema": { "type": "object", "properties": { "current_viewer_key": { "type": "string", "maxLength": 128 } } } } } },
                    "responses": { "201": json_response("Signed anonymous viewer identity and issue/expiry timestamps.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "429": error_response("Too many identity requests."), "503": error_response("APP_KEY is not configured for signing.") }
                }
            },
            "/api/v3/analytics/events": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Record a privacy-minimized visitor analytics event",
                    "description": "Public and rate limited. Event IDs are idempotent. Playback events require a matching server-authorized playback session and supported progress milestones.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["event_id", "visitor_id", "event_name"], "properties": { "event_id": { "type": "string", "format": "uuid" }, "visitor_id": { "type": "string", "format": "uuid" }, "event_name": { "type": "string", "enum": ["page_view", "content_view", "playback_started", "playback_progress", "playback_completed", "registration_completed", "subscription_completed"] }, "path": { "type": "string", "maxLength": 255 }, "content_type": { "type": "string", "enum": ["movie", "tvshow", "episode", "video", "livetv"] }, "content_id": { "type": "string", "maxLength": 64 }, "playback_session_id": { "type": "string", "format": "uuid" }, "progress_percent": { "type": "integer", "minimum": 0, "maximum": 100 } } } } } },
                    "responses": { "202": json_response("Event recorded or duplicate safely ignored.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "422": error_response("Invalid event, unsupported progress, or playback session/content mismatch."), "503": error_response("Event storage is not configured."), "429": error_response("Too many event requests.") }
                }
            },
            "/api/v3/analytics/events/batch": {
                "post": {
                    "tags": ["Account"],
                    "summary": "Ingest a bounded analytics event batch",
                    "description": "Accepts up to 50 client events. Enforces analytics consent, profile ownership, signed anonymous viewer identity, playback session ownership/content/time bounds, event allowlists, content duration bounds, PII redaction, and event ID deduplication.",
                    "requestBody": { "required": true, "content": { "application/json": { "schema": { "type": "object", "required": ["events"], "properties": { "analytics_consent": { "type": "boolean" }, "events": { "type": "array", "minItems": 1, "maxItems": 50, "items": { "type": "object" } } } } } } },
                    "responses": { "202": json_response("Accepted, deduplicated, and rejected event counts.", json!({ "$ref": "#/components/schemas/SuccessEnvelope" })), "422": error_response("The request envelope or an event field is invalid."), "503": error_response("Event storage is not configured."), "429": error_response("Too many batch requests.") }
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
