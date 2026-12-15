# Customer API (Laravel Rust)

This is the API entry point for customer web and mobile endpoints. Explicit Rust
routes serve the customer operations used by the current web and Flutter clients;
unknown routes return 404 instead of being relayed to PHP. Admin APIs and external
payment-provider callbacks continue to use the PHP application.

The service exposes Swagger UI at `/api/docs` and its OpenAPI 3.1 document at
`/api/openapi.json`. The document covers only the Rust service routes that are
currently implemented. Swagger UI loads its assets from jsDelivr, so the docs
page needs an internet connection in the viewing browser.

The service exposes `/up`, `/api/version`, and public read endpoints for
catalog browsing and details, search, genres/cast/reviews, CMS and blogs,
homepage configuration, banners, Live TV metadata/schedules, public plan and
payment-method display, anonymous homepage experiment assignment, and marketing landing pages/collections. These handlers
read the PHP-owned MySQL schema through a dedicated SELECT-only account at
`CUSTOMER_API_RUST_DATABASE_URL`. Stateful customer operations additionally
require `CUSTOMER_API_RUST_WRITE_DATABASE_URL`, mapped to Laravel Rust's
`DB_WRITE_URL`; keep it separate and grant only the writes needed by enabled
customer operations. Registration also needs writes to the `roles` and
`model_has_roles` tables for the standard customer role assignment.
Do not use PHP's administrative database credentials. No database credential
is included here. Compare PHP/Rust response parity and verify runtime access
with least-privilege accounts before enabling native routes in a deployment.

`GET /api/v3/image-blurhash` is also implemented natively. It accepts only
public-storage image paths, limits the source file to 30 MiB and decoded images
to bounded dimensions/allocations, and caches generated hashes in process
memory. It does not require a database connection. Display-ad delivery and event
tracking are native; delivery tokens bind events to the requesting customer or IP,
and consent, campaign pacing, frequency caps, and duplicate events are enforced
server-side. Anonymous analytics identity issuance is also native and signs
renewable viewer keys with the same `APP_KEY` as PHP. The legacy single visitor
event endpoint and the bounded batch ingestion endpoint are native. Batch
ingestion enforces consent, signed anonymous identities, profile and playback
session ownership, time and content-duration bounds, PII redaction, and event
ID deduplication. The shared application key and anonymous-token TTL/grace
settings must match PHP.

Native watchlist, notification, review, reminder, privacy-request submission/listing,
like/view/download, profile, account-security, account-deletion, completed-watch-history, and continue-watching
mutations return `503` until `DB_WRITE_URL` is configured. Profile and profile-avatar
uploads use the shared public storage directory. The Rust DB layer routes reads to
`DATABASE_URL` and writes to `DB_WRITE_URL`, so a read-only account remains
suitable for catalog browsing.

Native commercial reads include active plans, coupon listing and validation, subscription and
PPV price calculation, trial eligibility, the current subscription snapshot, and
subscription/PPV billing history. Subscription, verified subscription-payment, and
PPV rental invoice routes are also native, authenticate the customer, enforce record
ownership, and generate a PDF in the shared public `invoices` directory. Flutter's subscription history, rental transaction
history, and PPV viewing-window activation are native and scoped to the authenticated
customer. The Flutter rented-content list is also native, returns active purchases
in grouped movie/show/video/season/episode collections, and derives customer and
child-profile identity from the authenticated device. The legacy Flutter PPV
client-recording route is also native and returns the same HTTP 410 payment-safety
response as PHP. Flutter's legacy `cancle-subscription` route is native, requires
`DB_WRITE_URL`, and scopes cancellation to the authenticated customer even when the
legacy client sends a user ID. Web V3 subscription cancellation is native and
synchronizes supported Stripe, Razorpay, and Paystack subscription references before
updating the customer subscription. Set the matching provider credentials in the
Rust service environment for provider-backed cancellations. PPV checkout and
verification are native. Subscription checkout-session creation, payment
verification and fulfillment, and eligible trial/free activation are native;
provider callbacks remain on PHP. The native invoice generator currently produces a
basic English PDF and does not yet match the PHP invoice templates.
Movie and episode PPV purchase-status checks are native and apply PHP's active
rental-window rule to the authenticated customer's records; playback authorization
continues to verify payment separately.
The Flutter V3 PPV catalog list is also native, combines enabled movie, show,
season, episode, and video records, and scopes child filtering and purchase flags
to the Sanctum device identity.
Flutter social sign-in is native and requires a Firebase Web API key in
`FIREBASE_WEB_API_KEY`; Compose maps this from `ADMIN_PUBLIC_FIREBASE_API_KEY`.
Flutter sends Firebase ID tokens for Google, Apple, and phone sign-in. Rust
validates those tokens with Firebase before matching an account or issuing a
customer session. Password reset and parental-control OTP delivery use the Rust
mail transport; `MAIL_MAILER=log` records messages locally instead of delivering
them.
Customer email/push consent preferences, one-time marketing email unsubscribe,
published-campaign open/click tracking, and privacy-request listing/submission are
native; completed privacy-export downloads are customer-owned native reads,
while export generation and administrator decisions remain on PHP.

Native Flutter routes include the legacy TV/web QR scan path, subscription history,
rental transaction history, PPV viewing-window activation, RevenueCat entitlement
synchronization, and SSLCOMMERZ subscription verification and fulfillment. Native account routes
include account settings, profile details and listing, details, creation, update, permanent
account deletion, PIN and OTP verification and changes, parental-lock toggling, TV pairing and token issuance, review, reminder, and engagement mutations,
current-device and selected-device logout, logout-all, and device-session management; profile-scoped watchlists,
continue-watching progress, completed-watch history, and search history; and
device-bound playback session termination and diagnostics. Device-session
revocation endpoints require the same short-lived `device-sessions:manage`
Sanctum ability as PHP and revoke only the targeted customer account's tokens.
The endpoint inventory is source-level verification of the current app callers;
dynamic endpoint variants and live provider/database behavior still require runtime
verification. Local and production Compose route the customer web BFF through Rust.
Production Compose requires dedicated read/write database URLs and shares Laravel's
public storage volume (the private volume is read-only). Flutter release builds must
set `CUSTOMER_API_URL` to the public API gateway path routed to Rust; keep the
existing PHP API available for admin and provider callbacks. Keep Rust's database
accounts least-privileged.

The mobile short-drama configuration route also checks read-only mounts of the
PHP add-on registry and module manifest. `PUBLIC_ASSET_BASE_URL` must point to
the PHP public origin so generated artwork and default-image URLs resolve.

## Local development

The root Compose override exposes this service at `http://localhost:8001`.
The customer website's BFF talks to Rust inside Compose, and its public API
base uses the Rust host port. The admin BFF continues to use the PHP API.
Run it with the existing project stack:

```sh
docker compose up -d --build customer-api-rust
```

For production, build the Rust image with the `customer-api-rust-image` target
in `compose.production-build.yaml`, then deploy `compose.production.yaml`.
Configure `CUSTOMER_API_RUST_DATABASE_URL` and
`CUSTOMER_API_RUST_WRITE_DATABASE_URL` in the protected environment. The public
reverse proxy must send customer API routes to the Rust host port while retaining
PHP routes for the admin portal and provider callbacks.

For local Rust development without Docker:

```sh
cargo run
cargo test
cargo fmt --check
cargo clippy --all-targets -- -D warnings
```

Set `CUSTOMER_API_RUST_DATABASE_URL` in the root Compose environment only after
provisioning an account restricted to `SELECT` on the tables used by the
enabled endpoints. Set `CUSTOMER_API_RUST_WRITE_DATABASE_URL` only after
provisioning a separate account with the minimum `INSERT`, `UPDATE`, and
`DELETE` privileges for enabled customer-owned mutations. Do not use the PHP
API's administrative credentials.

## Compatibility boundary

- Existing PHP routes are unchanged. Customer web and mobile traffic uses explicit
  Rust handlers; the PHP admin portal and provider callbacks continue using PHP.
- The Rust service has a separate Compose service and host port.
- Subscription checkout/fulfillment, identity administration, publishing, and
  media operations remain PHP-owned. Customer playback authorization and PPV
  verification are implemented in Rust against shared account/payment state.
- Laravel Rust is pinned to `0.3.0` while it is pre-1.0.

## Playback deployment and verification

The customer API authorizes playback and renewals. The existing Laravel
license endpoint remains responsible for the device and provider checks.
The web player selects Widevine or PlayReady for HLS and DASH, or
FairPlay for HLS, according to the configured provider. Device support, codec,
encryption scheme and the license provider must match. Flutter uses native
Widevine or Apple FairPlay. Its current player has no PlayReady adapter.

- Set `MEDIA_DRM_PROVIDER` to `widevine`, `playready` or `fairplay`. The
  deployment uses one provider at a time. For FairPlay set
  `MEDIA_DRM_CERTIFICATE_URL` to an HTTPS application certificate accessible
  to the player. The license broker must support binary challenges and replies.
- For encrypted private assets set `drm.protected=true` and the corresponding
  metadata entry `drm.manifest=drm_master.m3u8` or
  `drm.dash_manifest=drm_manifest.mpd` only after packaging. Unsupported
  protected packages fail closed.
- Configure the same private `MEDIA_DRM_SECRET`
  on Rust and Laravel. Configure the provider URL and allowed hosts in Laravel.
  Keep secrets out of client builds. Set the same `MEDIA_DRM_POLICY` on both
  servers. Supported values are `explicit`, `paid_only` and `always`.
- On Rust, set `DRM_PUBLIC_LICENSE_URL` to the HTTPS gateway URL ending in
  `/api/v3/playback/drm-license`. Route that POST to Laravel. On Next.js, set
  the server-only `DRM_LICENSE_API_BASE` to the trusted Laravel API base
  including `/api`. The web proxy sends binary challenges with the session
  cookie converted to a bearer credential. It does not follow license redirects.
- Local DASH supports SegmentList and SegmentTemplate with relative MP4
  initialization and M4S or MP4 media paths. Supported substitutions are
  `$RepresentationID$`, `$Bandwidth$`, `$Number$`, `$Time$` and zero-padded
  number/time formats such as `$Number%05d$`. Use simple alphanumeric IDs
  with hyphens or underscores. Signed URLs expire after 110 seconds. Keep
  session renewal enabled. BaseURL and SegmentBase are unsupported. A capped
  plan requires measured representations within its quality limit.
- Run `node apps/web/tests/verify-customer-stack.mjs` from a full checkout
  with dependencies installed, development SDKs and a dedicated test database.
  The runner reports failures for missing tools and does not deploy anything.
- Playback responses include movie and show subtitles. The session analytics
  metric uses client heartbeat samples. It can be null without telemetry.
  Do not use client reports as proof of royalty entitlement.

Run `node --test apps/web/tests/customer-api.test.mjs` at the repository root,
`cargo test` here and `flutter test test/customer_playback_contract_test.dart`
in apps/mobile. Before enabling protected titles, exercise a real encrypted
fixture through license issuance and renewal with the staging broker.
Verify a refunded SSLCOMMERZ sandbox transaction does not return a successful
purchase on replay. Stripe mobile payment intents remain retired (HTTP 410).
