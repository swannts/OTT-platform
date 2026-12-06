# Rust API migration registry

This registry tracks the additive Rust replacement under `apps/rust-api`.
Laravel remains unchanged and serves production traffic. The registry records
source-level implementation and compilation separately from runtime parity.

Status meanings: **DISCOVERED** is inventoried only; **IN_PROGRESS** is being
implemented; **IMPLEMENTED** has source code; **COMPILE_VERIFIED** passed
`cargo check --workspace --locked`; **BLOCKED** needs an unavailable
dependency; **TESTING_DEFERRED** has not completed owner verification;
**VERIFIED** requires behavioral and security parity evidence.

| Module | Laravel source | Rust source and migrated routes | Status | Remaining routes and dependencies | Deferred verification |
| --- | --- | --- | --- | --- | --- |
| Public branding | `app/Http/Controllers/Backend/API/SettingController::branding` | `branding.rs`: `GET /api/v3/branding` | COMPILE_VERIFIED, TESTING_DEFERRED | Other settings APIs; shared request-ID middleware | Settings fallback, sanitized text, missing-row behavior, request ID on errors |
| SEO | `Modules/SEO/Http/Controllers/SEOController` | `seo.rs`: `GET /api/v3/seo-settings` | COMPILE_VERIFIED, TESTING_DEFERRED | SEO writes and nonlocal storage checks | Default-row creation, local/Bunny/Spaces image URLs, concurrent first requests |
| Blogs | `app/Http/Controllers/API/BlogApiController` | `blogs.rs`: list, detail, categories under `/api/v3` | COMPILE_VERIFIED, TESTING_DEFERRED | Blog admin writes; exact Laravel paginator URLs and timestamp serialization | Localized filters, soft deletes, pagination, category counts, related articles, view count |
| Genres | `Modules/Genres/Http/Controllers/Api/GenersController` | `genres.rs`: `GET /api/genre-list` | COMPILE_VERIFIED, TESTING_DEFERRED | Genre CRUD, session locale and local image existence | JSON/AJAX HTML, search, ordering, pagination, artwork URLs |
| Pages and FAQ | `Modules/Page/Http/Controllers/API/PagesController`, `app/Http/Controllers/API/PageApiController` | `pages.rs`: `/api/page-list`, `/api/faq-list`, `/api/v3/pages/{slug}` | COMPILE_VERIFIED, TESTING_DEFERRED | CMS writes; nonpublic media disks | Active/soft-deleted visibility, page URL, FAQ media URLs, missing page |
| Short Drama config | `app/Http/Controllers/API/ShortDramaConfigController` | `short_drama.rs`: `GET /api/short-drama-config` | COMPILE_VERIFIED, TESTING_DEFERRED | Short Drama module routes if installed | Installed/disabled module, setting truthiness, storage URLs |
| Admin bearer identity and permission catalog | `app/Http/Controllers/API/AdminApiController`, `AdminPermissionController`, `ExplicitPermission`, `RbacRegistry` | `admin_auth.rs`: `GET /api/admin/me`, `POST /api/admin/logout`, `GET /api/admin/dashboard`, `GET /api/admin/permissions` | COMPILE_VERIFIED, TESTING_DEFERRED | Login, cookie sessions, other admin APIs; refresh generated permission catalog on registry changes | Token hash/expiry, direct and inherited grants, disabled roles/users, permission filters, logout revocation, dashboard counts |
| Marketing public reads | `app/Http/Controllers/API/AdminMarketingController` | `marketing.rs`: featured collections and campaign landing | COMPILE_VERIFIED, TESTING_DEFERRED | Homepage config and all marketing writes/admin APIs | Publication windows, coupon eligibility, timezone boundaries |
| Cast and crew | `Modules/CastCrew/Http/Controllers/API/CastCrewController` | `castcrew.rs`: `GET /api/castcrew-list` | COMPILE_VERIFIED, TESTING_DEFERRED | Detail and admin writes | Search, talent mapping, date format, artwork and AJAX HTML |
| Live TV categories | `Modules/LiveTV/Http/Controllers/API/LiveTVsController` | `live_categories.rs`: `GET /api/livetv-category-list` | COMPILE_VERIFIED, TESTING_DEFERRED | Dashboard, channels, details, schedule and stream APIs | Search, pagination, localization, nested channel and image data |
| Movie catalog list | `Modules/Entertainment` and `CommonContentResourceV3` | `catalog_movies.rs`: unregistered candidate query only | IN_PROGRESS, COMPILE_VERIFIED | Response transformation, profile/entitlement context, AJAX mode; route intentionally unavailable | Access, device, language and artwork parity before registration |
| Catalog, Live TV, playback | `Modules/Entertainment`, `Season`, `Episode`, `Video`, `LiveTV`, and API controllers | — | DISCOVERED | All remaining routes; licensing, media, entitlement and DRM dependencies | Rights checks, publishing state, device and territory access |
| Payments and subscriptions | `Modules/Subscriptions`, `Coupon`, `app/Http/Controllers/API/WebPaymentApiController` | — | DISCOVERED | All payment, webhook, checkout, billing and coupon routes | Idempotency, signatures, money precision, callbacks, reconciliation |
| Media, worker and storage | `app/Http/Controllers/API/AdminMediaController`, media jobs | — | DISCOVERED | Upload sessions, processing, Bunny, queue and storage contracts | Resumable upload, retries, authorization, worker handoff |
| Other administration | `apps/api/routes/api.php` admin group | — | DISCOVERED | Staff, RBAC, audit, analytics, support, finance, notifications, operations | Permission matrix, mutations, audit trails, cross-user isolation |

The current Laravel route inventory could not be generated with `php artisan
route:list --json --path=api` because `apps/api/vendor/autoload.php` is absent
in this checkout. Route source files remain available; a route-by-route
inventory and differential verification must follow when the PHP dependencies
are installed. Compilation does not establish database-schema or runtime
compatibility.
