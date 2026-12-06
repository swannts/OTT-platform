# Rust API migration

This is an opt-in Rust implementation of selected Laravel API routes. The
existing Laravel application remains the source for all routes not listed in
`docs/architecture/rust-api-migration-registry.md`. Do not point production
clients at this service until the migration registry is complete and the owner
has verified behavior, authorization, data, and rollback.

## Local development

The binary reads `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`,
`DB_PASSWORD`, and optional `RUST_API_BIND` (default `127.0.0.1:8080`). It uses
the existing MySQL schema and does not run migrations. `APP_URL`,
`FRONTEND_URL`, `LARAVEL_APP_ROOT`, and `LARAVEL_PUBLIC_PATH` support asset and
page URLs. Do not commit credentials.

Run directly from this directory with `cargo run`, or start the optional
Compose profile with:

```bash
docker compose --profile rust-api up -d rust-api
```

The Compose profile publishes only on the local loopback address and does not
replace the `api` service. The short-drama and SEO endpoints mount the Laravel
application read-only for installed-module and local-file checks.

At implementation checkpoints use:

```bash
cargo fmt --all -- --check
cargo check --workspace --locked
```

Public and authenticated routes need owner-led differential and security
verification against Laravel before any client cutover. The current admin
authentication path accepts Sanctum bearer tokens; Laravel session cookies
and CSRF handling remain in Laravel.
