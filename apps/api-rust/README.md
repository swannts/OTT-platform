# Customer API (Laravel Rust)

This is the API entry point for customer web and mobile endpoints. Native Rust
handlers serve the public read endpoints listed below. Unimplemented customer
routes stream through to PHP, which remains authoritative for authentication,
writes, payments, entitlements, and playback decisions. Admin routes are
blocked from the relay and continue to use PHP.

The service exposes Swagger UI at `/api/docs` and its OpenAPI 3.1 document at
`/api/openapi.json`. The document covers only the Rust service routes that are
currently implemented. Swagger UI loads its assets from jsDelivr, so the docs
page needs an internet connection in the viewing browser.

The service exposes `/up`, `/api/version`, and public read endpoints for
catalog browsing and details, search, genres/cast/reviews, CMS and blogs,
homepage configuration, banners, Live TV metadata/schedules, public plan and
payment-method display, anonymous homepage experiment assignment, and marketing landing pages/collections. These handlers
read the PHP-owned MySQL schema and require a dedicated SELECT-only account
through `CUSTOMER_API_RUST_DATABASE_URL`; no database credential is included
here. Populated PHP/Rust response parity and runtime access using a
least-privilege database account remain required before switching native Rust
read routes into customer traffic.

`GET /api/v3/image-blurhash` is also implemented natively. It accepts only
public-storage image paths, limits the source file to 30 MiB and decoded images
to bounded dimensions/allocations, and caches generated hashes in process
memory. It does not require a database connection.

The customer relay preserves methods, query strings, request bodies, customer
authentication and locale headers, response status, cookies, and streamed
response bodies. Set `PHP_CUSTOMER_API_URL` to the PHP API base ending in
`/api` (Compose defaults to `http://api:8000/api`). Caller-supplied proxy
identity headers are discarded; the relay sets `X-Forwarded-For` from the TCP
peer address.

Customer API route coverage also includes the existing PHP-backed account and
session, viewer profile and parental-control, watch/history/engagement,
playback/telemetry, subscription/payment, notification/consent, and TV-device/
download endpoints. These operations are reachable through the Rust customer
origin, but their business logic remains in PHP and they are not native Rust
implementations. Admin and framework routes remain excluded. Do not route web or
mobile traffic through Rust until the deployment has a verified PHP upstream,
customer authentication and cookie forwarding, and the read-only database
credentials needed by native handlers.

The mobile short-drama configuration route also checks read-only mounts of the
PHP add-on registry and module manifest. `PUBLIC_ASSET_BASE_URL` must point to
the PHP public origin so generated artwork and default-image URLs resolve.

## Local development

The root Compose override exposes this service at `http://localhost:8001`.
Run it with the existing project stack:

```sh
docker compose up -d --build customer-api-rust
```

For local Rust development without Docker:

```sh
cargo run
cargo test
cargo fmt --check
cargo clippy --all-targets -- -D warnings
```

Set `CUSTOMER_API_RUST_DATABASE_URL` in the root Compose environment only after
provisioning an account restricted to `SELECT` on the tables used by the
enabled endpoints. Do not use the PHP API's administrative credentials.

## Compatibility boundary

- Existing PHP routes are unchanged. Native public reads and the customer
  relay are served by the Rust API; PHP still enforces protected operations.
- The Rust service has a separate Compose service and host port.
- Payment, identity, entitlement, playback authorization, publishing, and
  media operations remain PHP-owned.
- Laravel Rust is pinned to `0.3.0` while it is pre-1.0.
