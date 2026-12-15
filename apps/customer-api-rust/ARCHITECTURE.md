# Customer API architecture

The Rust customer API is a modular monolith built on the pinned `laravel-rust`
0.3.0 framework. It serves the customer web and Flutter clients. The PHP
application remains the owner of database migrations, administration APIs,
provider callbacks, and the shared MySQL schema.

## Module boundaries

Feature code belongs under `src/modules/<domain>/<feature>`. A module may use
`routes.rs`, `handlers.rs`, `requests.rs`, `models.rs`, `resources.rs`,
`services.rs`, and `repositories.rs` where each file marks a real boundary.
Small features should stay small; do not add empty layers or pass-through
wrappers. Keep implementation items private and expose only the route entry
point or cross-module contract that callers require.

Module-owned implementations:

- `authentication` owns login, registration, password reset, social login,
  Sanctum token identity resolution, customer eligibility, ability checks,
  transport requests (`requests.rs`), response resources (`resources.rs`), and
  its route group. Its repository contract and database adapter are separate
  from authentication-service policy. TV pairing calls the shared token/session
  issuer.
- `customer` owns account, profile, security, device-session, and TV pairing
  handlers, with separated `profile_policy.rs`, `profile_repository.rs`,
  `security_service.rs`, and `account_retirement.rs`. Account retirement
  soft-deletes and redacts PII while preserving `users.id`, `verified_payments`,
  `subscriptions`, `pay_per_views`, and audit records.
- `engagement` owns ratings, reminders, likes, viewing history, continue
  watching, viewer lists, and watchlist handlers.
- `search` owns public catalog search and customer search history handlers.
- `homepage` owns dashboard and homepage layout/experiment handlers.
- `live_tv` owns public Live TV dashboard, channel list, details, and schedule
  handlers.
- `notifications` and `advertising` own their customer handlers.
- `analytics::events` parses client data. The audience and content repositories
  load consent, session ownership, profile IDs and durations. The batch handler
  coordinates filtering and insertion.
- `commerce::verification` and `commerce::checkout_service` coordinate payment
  initiation, verification, and typed outcomes. Provider calls stay in
  `sslcommerz` outside database transactions. `payment_policy` runs before the
  provider call and after locking the payment in `fulfillment`. Subscription
  writes, PPV fulfillment (supporting both numeric and UUID `purchase_id`
  identifiers), and coupon consumption share that transaction.
- `playback::access` and `rentals` own entitlement and rental rules. Both
  session start and heartbeat use `delivery` for asset readiness and DRM
  configuration. Account locking, stream counting and session creation stay
  together in `session_repository`. Catalog and playback share
  `catalog::subtitles`.
- `privacy` owns customer privacy request and export handlers, separated into
  `requests.rs`, `repository.rs`, and `resources.rs`.
- `marketing` owns public campaign and customer consent handlers.
- `platform` owns FAQs, pages, blogs, onboarding, branding/configuration,
  blurhash, and short-drama configuration handlers.
- `catalog` owns public movie/TV/video/episode/cast-crew/coming-soon/content-
  details handlers and `catalog::genres` (route, request DTO, row projection,
  query, mapping service, and response resource).
- `billing` owns customer billing history, invoices, and payment status
  handlers.

All 15 domain modules own their route registration, middleware, and handlers;
the legacy `src/http/handlers/` directory has been retired. Keep all legacy
paths, aliases, throttles, auth requirements, response envelopes, SQL/schema
contracts, and status codes intact unless an explicitly approved compatibility
fix changes them.

## Request and business flow

```text
module routes -> HTTP handlers -> application services -> repositories
                       |                 |                    |
                    requests          resources        Laravel Rust DB
```

Routes own HTTP methods, paths, and middleware. Handlers parse framework
extractors, resolve request identity, call application behavior, and serialize
the established response. Request DTOs validate transport input. Services own
business workflows, policy, idempotency, and transaction coordination without
depending on HTTP response types. Repositories own parameterized persistence
queries, row mapping, ownership filters, and locking. Resources map internal
records to stable client-visible JSON; do not serialize sensitive database
records directly.

Use contracts when they separate a meaningful infrastructure or business
boundary, especially for payment providers, identity providers, storage, and
cross-module entitlement decisions. Keep interfaces focused and depend on
those contracts from application services. Compose concrete adapters at the
application boundary using Laravel Rust's supported container facilities when
state, lifecycle, or substitution makes injection valuable. For stateless
functions, direct composition is clearer than a singleton or service locator.

## Security and interoperability

Authentication uses Laravel Sanctum-compatible hashed tokens. General customer
operations require an active, non-banned account and the wildcard customer
ability. Device-management tokens remain restricted to their scoped ability;
device-bound operations must resolve the server-side device and active profile.
Client-supplied customer, profile, price, payment, and entitlement state is not
authoritative.

Laravel PHP owns schema migrations. Use its actual numeric or UUID key types;
do not infer a UUID mapping or generate surrogate identifiers. Rust must share
Laravel's transaction and locking context for financial fulfillment. Preserve
SSLCOMMERZ as the only active provider for new web purchases, and retain the
existing PHP provider callback contract. Use exact integer minor units for
financial calculations and preserve stored currency and time semantics.

The API retains existing Next.js and Flutter paths and response envelopes.
Account retirement is an authenticated POST operation, never GET. New response
fields and route changes require client compatibility review.

## Errors and tests

Map validation, auth, authorization, not-found, conflict, provider, and database
failures at the HTTP boundary using existing API response contracts. Do not
return raw SQL errors, credentials, internal paths, or stack traces. Avoid
`unwrap()` and `expect()` in request paths.

Keep focused unit tests beside pure mapping and policy logic, and API tests in
`tests/` for route methods, middleware, response envelopes, and compatibility.
Use local fakes for external providers. Verify actual database workflows with
disposable local fixtures; never test by performing live payments or destructive
operations against persistent data.

## Verification

From this directory, run `cargo fmt --all -- --check`,
`cargo check --all-targets --locked`, `cargo clippy --all-targets --locked --
-D warnings`, and `cargo test --all-targets --locked`. Run customer web and
Flutter checks for changes to their API callers. A successful Rust build does
not prove configured database, payment-provider, queue, or media-service
connectivity.
