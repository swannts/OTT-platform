# Swann OTT Rust API (`apps/rust-api`)

Additive Rust (Axum 0.8 + SQLx 0.8 MySQL + Tokio) backend replacing the Laravel API surface under `apps/api`.

## Running Locally

Required environment variables (matching `apps/api/.env`):

- `RUST_API_BIND` (default `127.0.0.1:8080`)
- `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `APP_KEY` (for Laravel-compatible HMAC signed playback/media preview URLs)
- Payment / media secrets as configured in `settings` or env (`STRIPE_WEBHOOK_SECRET`, `RAZORPAY_WEBHOOK_SECRET`, `PAYSTACK_SECRET_KEY`, `REVENUECAT_WEBHOOK_SECRET`, `BUNNY_STREAM_API_KEY`, `BUNNY_WEBHOOK_SECRET`)

```bash
cd apps/rust-api
cargo fmt --all
cargo check --workspace --locked
cargo run
```

## Docker Build

```bash
docker build -t ott-rust-api:dev apps/rust-api
docker run --rm -p 8080:8080 --env-file apps/api/.env ott-rust-api:dev
```

## Deferred Testing Checklist (Owner Verification)

1. **Auth & RBAC**: `POST /api/login` (`$2y$` bcrypt parity, device-limit `406` + 5-min `device-management` token), `POST /api/register`, `POST /api/change-password` token rotation, `GET /api/admin/me` + permission matrix.
2. **Profiles & Parental Controls**: `POST /api/save-userprofile` (`profile-limit` + parent invariant), `POST /api/select-userprofile/{id}` PIN enforcement, `POST /api/device-sessions/revoke*`.
3. **Catalog, Live TV & Search**: `GET /api/v3/dashboard-detail`, `GET /api/v3/content-details`, `GET /api/v3/content-list`, `GET /api/v3/livetv-details`, `POST /api/save-watchlist`, `POST /api/save-rating`.
4. **Payments, Coupons & Webhooks**: `POST /api/v3/subscription/calculate-price`, `POST /api/v3/coupon/validate`, `POST /api/v3/subscription/process-payment`, `POST /api/webhooks/stripe|razorpay|paystack|revenuecat` signature verification + idempotency.
5. **Playback & TV Auth**: `POST /api/v3/playback/details`, `heartbeat`, `end`, `GET /api/v3/playback/media/{assetId}/{*file}` signed URL + quality filtering, `GET /api/tv/initiate-session` + `POST /api/tv/confrim-session` + `POST /api/tv/check-session`.
6. **Media & Admin Ops**: `POST /api/admin/media/uploads` chunked flow, `POST /api/webhooks/bunny-stream`, `GET /api/admin/audit-logs/export` CSV formula neutralization, `POST /api/admin/support/customers/{id}/devices/{device}/revoke`.

## Rollback Strategy

- Laravel (`apps/api`) remains intact and untouched.
- Route traffic behind your reverse proxy / load balancer; to roll back any endpoint or the entire API, switch upstream routing back to the Laravel PHP-FPM/Octane service without database schema changes (all SQLx queries target existing Laravel tables).
