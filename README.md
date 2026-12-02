# OTT Platform

The current customer-facing streaming brand is **NOOR Islamic Cinema**; the
repository and infrastructure use brand-independent OTT Platform naming.

An over-the-top (OTT) video streaming platform featuring a decoupled architecture:
1. **Customer website** (`apps/web/`) — Next.js streaming website with server rendering and HLS playback.
2. **API and platform backend** (`apps/api/`) — Laravel modular monolith, REST APIs, media, subscriptions, payments, and administrative APIs.
3. **Admin portal** (`apps/admin/`) — Next.js administrative portal with API BFF and role-based access controls.
4. **Mobile and TV client** (`apps/mobile/`) — Flutter applications for iOS, Android, and Smart TVs.
5. **Background worker** (`apps/worker/`) — Go worker for media and asynchronous jobs.

---

## Projects Structure

- [`apps/web/`](apps/web/README.md) — Next.js customer website.
- [`apps/api/`](apps/api/README.md) — Laravel backend API and modular monolith.
- [`apps/admin/`](apps/admin/README.md) — Next.js admin portal.
- [`apps/mobile/`](apps/mobile/README.md) — Flutter mobile and TV application.
- [`apps/worker/go.mod`](apps/worker/go.mod) — Go background worker module.

---

Next.js is the only end-user web frontend. Laravel's public Blade page routes are disabled; Laravel continues to provide its API and admin CMS, and its root URL has no customer-facing page or redirect. `FRONTEND_URL` is used by Laravel payment flows when returning customers to Next.js.

## Next.js End-User Web Routes

| Next.js Route | Description |
| :--- | :--- |
| `/` | Home page: hero banner, content carousels, and live TV |
| `/movies`, `/movies/[id]` | Movie catalog and details |
| `/tv-shows`, `/tv-shows/[id]` | TV series, seasons, and episodes |
| `/watch/[type]/[id]` | Adaptive video player and access checks |
| `/live-tv` | Live channel catalog and playback |
| `/pricing`, `/checkout/[planId]`, `/payment-success` | Subscription plans, checkout, and order status |
| `/search`, `/watchlist`, `/videos`, `/cast/[id]` | Discovery and saved content |
| `/account`, `/account/billing`, `/account/security`, `/profiles`, `/notifications` | Viewer account and profile management |
| `/login`, `/register` | Viewer authentication |
| `/pages/[slug]` | CMS pages and policies |

---

## Quick Start with Docker (Development Mode)

The root Compose file runs the local development stack: the admin portal, customer website, Laravel API, MySQL, Redis, RabbitMQ, and Meilisearch. The Go worker and Flutter app are not included.

Copy `.env.example` to the repository-root `.env` if it does not exist and
configure the local stack there. `compose.yaml` uses that file for service
ports and settings; Laravel receives the full file while browser-facing apps
receive only their explicitly configured values. See the [Docker environment
guide](docs/development/docker-environment.md). Do not put production secrets
in this local file; use `.env.production.example` as the production template.

### 1. Launch All Services
```bash
./scripts/dev.sh
```

The script uses the repository-root `.env`, creates it from `.env.example` if
needed, validates the Compose configuration, and starts the stack with
`docker compose up -d`.

### 2. Service Access & Endpoints
| Service | URL | Notes |
| :--- | :--- | :--- |
| **Customer website** | [http://localhost:3000](http://localhost:3000) | Fast Refresh / Turbopack |
| **Admin portal** | [http://localhost:3032](http://localhost:3032) | Fast Refresh |
| **Laravel API & CMS** | [http://localhost:8000](http://localhost:8000) | REST API v3 + Admin CMS |
| **MySQL Database** | `localhost:3306` | Host port, database, username, and password are configured in the root `.env` |
| **phpMyAdmin** | [http://localhost:8081](http://localhost:8081) | Connects to the Compose MySQL service; sign in with the configured MySQL credentials |
| **Redis Cache** | `localhost:6379` | Cache & session storage |
| **RabbitMQ Management** | [http://localhost:15672](http://localhost:15672) | Port and credentials are configured in the root `.env` |
| **Meilisearch** | [http://localhost:7700](http://localhost:7700) | Full-text search engine |

### 3. Common Docker Commands
```bash
# View live logs
docker compose logs -f

# View frontend logs only
docker compose logs -f web

# View backend logs only
docker compose logs -f api

# Run database migrations inside the backend container
docker compose exec api php artisan migrate

# Safely seed local RBAC and the optional local administrator
docker compose exec api php artisan db:seed

# Stop all services
docker compose down
```

This repository uses the root `compose.yaml` for local development.

## Production images

The repository currently does not include a production runtime Compose file.
The build-only definition can build application images without starting
services:

```bash
docker compose --env-file .env.production.example \
  -f compose.production-build.yaml build
```

Before building the customer website, set `NEXT_PUBLIC_API_URL` in the
production environment file to the public HTTPS API base URL. Next.js embeds
this value into the web image at build time. Set `API_BUILD_IMAGE`,
`ADMIN_BUILD_IMAGE` and `WEB_BUILD_IMAGE` to your desired registry tags. The
build-only file does not start containers or read
application secrets. Create a deployment-specific runtime definition before
running those images in production.

## Architecture and compatibility

The platform is a modular Laravel backend with separate customer web, admin,
mobile/TV, and worker applications. Existing API routes, persisted database
schemas, the 12 canonical admin roles, playback entitlements, payment
integrations, RabbitMQ contracts, and mobile application identifiers are
compatibility boundaries. Start with the [architecture overview](docs/architecture/overview.md)
and [migration plan](docs/architecture/repository-migration-plan.md) before
cross-application changes. The [migration report](docs/architecture/migration-report.md)
records final verification and remaining work.

Key references:

- [Monorepo structure](docs/architecture/monorepo-structure.md)
- [Backend architecture](docs/architecture/backend-architecture.md)
- [Frontend architecture](docs/architecture/frontend-architecture.md)
- [Worker architecture](docs/architecture/worker-architecture.md)
- [Mobile architecture](docs/architecture/mobile-architecture.md)
- [API, database, and RBAC compatibility](docs/architecture/api-database-rbac-compatibility.md)
- [Branding configuration](docs/architecture/branding-configuration.md)
- [Naming conventions](docs/architecture/naming-conventions.md)

## Validation commands

Run checks from the relevant application directory:

```bash
# Customer web
(cd apps/web && npm run lint && npx tsc --noEmit && npm run build)
(cd apps/web && npm run cypress:run -- --browser chromium)

# Admin portal
(cd apps/admin && npm run lint && npm run test:bff && npm run build)

# Laravel API (requires its test database)
(cd apps/api && composer validate --no-check-publish && vendor/bin/phpunit)

# Go worker
(cd apps/worker && go vet ./... && go test ./...)

# Flutter mobile/TV (requires a compatible Flutter SDK)
(cd apps/mobile && flutter analyze && flutter test)
```

Run the checks above locally before merging changes. This repository does not
currently configure automated CI workflows. Local checks do not prove
production readiness or validate external payment, Firebase, or media provider
accounts.

---

## Running Without Docker (Manual Mode)

### 1. Start Laravel Backend (Port 8000)
```bash
cd apps/api
php artisan serve --port=8000
```

### 2. Start Next.js Web App (Port 3000)
```bash
cd apps/web
npm run dev
```
Open [http://localhost:3000](http://localhost:3000) in your browser.
