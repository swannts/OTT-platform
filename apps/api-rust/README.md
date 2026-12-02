# Independent OTT API

This Axum service reads the existing MySQL schema directly. Start it against a migrated development database with a read-only MySQL account.

    DATABASE_URL=mysql://user:password@localhost/ott FRONTEND_URL=http://localhost:3000 cargo run

Use a read-only account for read-only endpoints. Blog detail also attempts an atomic view-count update, which requires UPDATE privileges on the view-count and timestamp columns. Set PUBLIC_API_ORIGIN to the externally visible API origin for pagination links.

The default listener is 127.0.0.1:8010. Override LISTEN_ADDR when needed. Run cargo test for unit tests.

## Implemented scope

| GET route | Behavior |
| --- | --- |
| /api/onboarding-data-list | Published onboarding slides with legacy pagination. Image-storage and translation parity pending. |
| /api/page-list | Paginated published pages using the legacy page resource envelope. |
| /api/v3/pages/{slug} | Published, non-deleted page by slug or numeric ID. Returns the customer website URL. |
| /api/v3/blogs | Published article listing with category, featured, search and tag filters. |
| /api/v3/blogs/{key} | Published article by slug or ID, view counting and related content. |
| /api/v3/blog-categories | Published category counts with English and Bengali grouping. |
| /api/short-drama-config | Feature flags for the repository configuration with the optional add-on absent. |

The service has no PHP upstream and performs no migrations. Domain modules own request handling and queries. The response module owns the shared JSON envelope.

This is a partial implementation. Authenticated routes, writes, entitlement checks, payments, global Laravel middleware (including throttling), and remaining public endpoints still require native implementations and contract tests. Page lookup deliberately requires published status for both slug and ID. Laravel's ungrouped OR can return an unpublished page by slug.

## Route inventory

From the repository root, with Laravel dependencies installed and the app configured:

    (cd apps/api && php artisan route:list --path=api --except-vendor --json) > /tmp/ott-api-routes.json
    python3 apps/api-rust/scripts/route-coverage.py /tmp/ott-api-routes.json

The comparison matches method and path shape, ignoring implicit HEAD on GET routes.
It reads the native registrations in routes.rs. Update the extractor if routes
move to nested routers or use chained method registration.

## Project layout

| Rust path | Responsibility |
| --- | --- |
| src/main.rs | Application bootstrap, database pool, HTTP listener |
| src/config.rs | Environment-backed configuration |
| src/routes.rs | API route registration |
| src/http/response.rs | Laravel-compatible response envelope |
| src/domains/ | Feature handlers and database queries grouped by domain |

Blog and page features use four modules. The controller accepts Axum extractors and formats the HTTP response. The request module normalizes query input according to each Laravel endpoint's defaults. The service handles use cases and produces response data. The repository executes parameterized MySQL queries.

All six registered routes are public in Laravel. Protected routes require a separate authentication boundary for Sanctum credentials and endpoint-specific authorization before their controllers run.
