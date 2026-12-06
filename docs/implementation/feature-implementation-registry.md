# OTT Platform Feature Implementation Registry

**Baseline Branch:** `main` (`bf9110a`) -> Working Branch: `feat/ott-platform-completion`  
**Scope:** Existing OTT platform (`apps/api`, `apps/admin`, `apps/web`, `apps/mobile`, `apps/worker`, `compose*.yaml`). Rust migration (`apps/rust-api`) is explicitly excluded.  
**Status Legend:**
- `implemented` — Complete in source code for the current architecture.
- `partial` — Core path exists, with specific documented gaps.
- `missing` — Not yet implemented in source code.
- `blocked` — Cannot be completed/verified without external provider accounts, credentials, secrets, hardware, or production infrastructure.
- `testing-deferred` — Implemented in source; comprehensive runtime/E2E/load/device testing deferred to the project owner.

---

## 1. Full Content Catalog Management

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Standalone Video Draft CRUD & Artwork Upload | `api`, `admin` | `testing-deferred` | `AdminVideoCatalogController`, `/dashboard/videos` |
| Customer Catalog Browse, Search, Details | `api`, `web`, `mobile` | `testing-deferred` | `EntertainmentsController`, `VideosController`, `apps/web`, `apps/mobile` |
| Admin REST API & UI for Movies & TV Shows | `api`, `admin` | `testing-deferred` | `AdminCatalogController::entertainments*`, `/api/admin/entertainments*`, `/dashboard/catalog` |
| Admin REST API & UI for Seasons & Episodes | `api`, `admin` | `testing-deferred` | `AdminCatalogController::seasons*`, `episodes*`, `/dashboard/catalog` |
| Admin REST API & UI for Genres & Cast/Crew | `api`, `admin` | `testing-deferred` | `AdminCatalogController::genres*`, `castCrew*`, `/dashboard/catalog` |
| Admin REST API & UI for Bulk Import (`Import*Job`) | `api`, `admin` | `testing-deferred` | `AdminCatalogController::bulkImport`, `/api/admin/catalog/import`, `/dashboard/catalog` |

## 2. Professional Media Asset Management

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Chunked Upload, Transcoding Worker, Versioning, Tracks | `api`, `admin`, `worker` | `testing-deferred` | `AdminMediaController`, `apps/worker/internal/handlers/media_transcode.go` |
| Asset Library Filters (resolution, provider, category) | `api`, `admin` | `testing-deferred` | `AdminMediaController::index()` resolution filter + `MediaLibrary.jsx` |
| Local Disk Storage Byte Accounting | `api`, `admin` | `testing-deferred` | `AdminMediaController::storage()` scans `private` disk `local_disk_bytes` alongside `estimated_source_bytes`; external provider usage honestly reported unavailable |
| Provider-Neutral Worker Storage (S3/R2) | `api`, `worker` | `blocked` | Blocked on S3/R2 bucket, credentials & worker storage adapter |

## 3. Editorial and Quality Approval Workflows

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Maker-Checker Review Queue (`entertainment`, `video`) | `api`, `admin` | `testing-deferred` | `AdminContentWorkflowController`, `ContentReviewPage.jsx` |
| Media Quality Control Review (`media.quality.review`) | `api`, `admin` | `testing-deferred` | `AdminMediaController::reviewQuality()`, `MediaQualityQueue` |
| Episode Editorial Review Support | `api`, `admin` | `testing-deferred` | `AdminContentWorkflowController`, `AdminContentPublicationService`, `AdminContentSnapshot::forEpisode()`, `ContentReviewPage.jsx` |
| Scheduled Editorial Publication (`content.schedule`) | `api` | `testing-deferred` | `PublishScheduledContent` (`content:publish-scheduled` in `Kernel.php`) |
| Accessible Rejection Dialog | `admin` | `testing-deferred` | Replaced `window.prompt()` with MUI `Dialog` in `ContentReviewPage.jsx` |

## 4. Content Rights and Licensing Operations

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Playback License Windows & ISO Territories | `api`, `admin` | `testing-deferred` | `AdminContentLicensingController`, `PlaybackEntitlementService` |
| Rights Contracts CRUD, PDF/DOCX Upload, Overlap Check | `api`, `admin` | `testing-deferred` | `AdminContentRightsController`, `ContentLicensingPage.jsx` |
| Contract Deactivate & Replace Workflows | `api`, `admin` | `testing-deferred` | `AdminContentRightsController::deactivate`, `replace`, `ContentLicensingPage.jsx` |
| Automated Rights Expiry Sweep (`content:expire-rights`) | `api` | `testing-deferred` | `ExpireContentRights` scheduled daily in `Kernel.php` |

## 5. Production CDN and Cloud Storage Integration

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Local `private` Disk Signed HLS Delivery | `api` | `testing-deferred` | `PlaybackMediaController`, `PlaybackMediaUrlService` |
| Bunny CDN `bcdn_token` HS256 Signing | `api` | `testing-deferred` | `BunnyStreamProvider::authorizePlayback()` |
| Cloud Origin / CDN / S3-R2 Direct Upload & Edge Rotation | `api`, `worker`, `infra` | `blocked` | Blocked on cloud bucket, CDN zone, origin keys, and `PLAYBACK_GEO_TRUSTED_PROXY_CIDRS` |

## 6. Commercial DRM Integration Architecture

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| DRM Config Presence Flags (`media.drm.configure`) | `api`, `admin` | `testing-deferred` | `AdminMediaController::drmConfiguration()` |
| DRM License Hook & Capability Contract | `api`, `admin` | `testing-deferred` | `DrmLicenseService` + `PlaybackAuthorizationAction` (`drm` metadata; returns `enabled: false` honestly when unconfigured) |
| Live Widevine / FairPlay / PlayReady License Issuance | `api`, `web`, `mobile` | `blocked` | Blocked on commercial DRM provider account, certs & test devices |

## 7. Playback Security and Entitlement Enforcement

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Sanctum Device Binding, Concurrency Lock, Signed HLS, Geo/Plan | `api`, `web`, `mobile` | `testing-deferred` | `PlaybackSessionController`, `PlaybackEntitlementService` |
| Bunny Stream + `max-video-quality` Plan Ceiling | `api` | `blocked` | Fail-closed HTTP 503 (Bunny CDN path token architectural limit) |

## 8. Subscription Management and Financial Operations

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Plans, Regional Pricing, Coupons, Refunds, Disputes, Webhooks | `api`, `admin` | `testing-deferred` | `AdminSubscriptionController`, `AdminFinanceController`, `ProviderWebhookService` |
| Scheduled Payment Reconciliation Command | `api` | `testing-deferred` | `ReconcilePayments` (`finance:reconcile-payments` hourly in `Kernel.php`) |
| Customer Web Downloadable/Printable Invoice Action | `web` | `testing-deferred` | `BillingSection.tsx`, `accountApi.getSubscriptionInvoice` / `getPayPerViewInvoice` |
| Gateway Sandbox / Live Payment Verification | `api`, `web`, `mobile` | `blocked` | Blocked on live/sandbox gateway credentials & IAP stores |

## 9. Bunny Stream Provider Capabilities

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| TUS Upload, Webhook Verification, Reconciliation, Token Playback | `api`, `admin` | `testing-deferred` | `BunnyStreamProvider`, `BunnyStreamWebhookController`, `ReconcileBunnyMedia` |
| Track Mutation, Job Retry/Cancel, Storage Analytics, Probe, DRM | `api`, `admin` | `blocked` | Unsupported by Bunny Stream API / fail-closed `501` |
| Live Bunny API Verification | `api`, `admin` | `blocked` | Blocked on `BUNNY_STREAM_LIBRARY_ID`, API key & CDN hostname |

## 10. Live TV Operations and Monitoring

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Channel EPG CRUD, State Transitions, Takedown/Restore | `api`, `admin` | `testing-deferred` | `AdminLiveTvOperationsController`, `LiveTvOperationsPage.jsx` |
| Admin Live TV Channel CRUD (`/api/admin/live-tv/operations/channels*`) | `api`, `admin` | `testing-deferred` | `AdminLiveTvOperationsController::categories`, `storeChannel`, `updateChannel`, `destroyChannel`, `LiveTvOperationsPage.jsx` |
| Allowlisted Live TV Stream Transport Health Probe | `api`, `admin` | `testing-deferred` | `AdminLiveTvOperationsController::probeChannel` (SSRF-safe HTTP/HLS probe) + `LiveTvOperationsPage.jsx` |
| Customer Public EPG Endpoint & Now/Next UI | `api`, `web`, `mobile` | `testing-deferred` | `GET /api/v3/live-tv/schedules`, `LiveTvSection.tsx`, `apps/mobile/lib/screens/live_tv/` |
| Accessible Takedown/Cancel Dialogs | `admin` | `testing-deferred` | Replaced `window.prompt()`/`confirm()` with MUI `Dialog`s in `LiveTvOperationsPage.jsx` |

## 11. Customer-Facing Web and Mobile Feature Parity

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Core Browse, Search, Details, Watchlist, Profiles, Checkout | `web`, `mobile` | `testing-deferred` | Existing `apps/web` & `apps/mobile` flows |
| Web Player Audio & Subtitle Track Selection | `web` | `testing-deferred` | `VideoPlayer.tsx`, `VidstackPlayer.tsx`, `PlayerControls.tsx`, `QualityMenu.tsx` |
| Web RTL (`dir="rtl"`) & Arabic (`ar`) Locale | `web` | `testing-deferred` | `apps/web/src/locales/ar.ts`, `LanguageProvider.tsx`, `LanguageSwitcher.tsx` |
| Mobile Audio Track Selection & Playback Diagnostics | `mobile` | `testing-deferred` | `PlayerManager`, `VideoSettingsDialog`, `VideoPlayerController` (`v3/playback/diagnostics`) |
| Mobile Notification Mark-Read & Dynamic Branding | `mobile` | `testing-deferred` | `NotificationController`, `NotificationScreen`, `CoreServiceApis::getBrandingConfig()` |
| Android TV Leanback & Firebase Build (`com.swann.ott`) | `mobile` | `blocked` | Blocked on Firebase `google-services.json`, AdMob IDs, TV device |

## 12. Analytics, Reporting and Marketing Workflows

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Analytics Dashboard, Scheduled Reports, Marketing Campaigns, Homepage | `api`, `admin` | `testing-deferred` | `AdminAnalyticsController`, `AdminMarketingController`, `AnalyticsDashboardPage.jsx`, `MarketingOperationsPage.jsx` |
| Scheduled Analytics Report CSV Download | `api`, `admin` | `testing-deferred` | `AdminAnalyticsController::downloadReportRun`, `AnalyticsDashboardPage.jsx` |
| Accessible Campaign Schedule/Reject Dialogs | `admin` | `testing-deferred` | Replaced `window.prompt()` with MUI `Dialog`s in `MarketingOperationsPage.jsx` |

## 13. Storage Lifecycle and Asset Retention

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Expired Upload Cleanup & Operations Event Pruning | `api` | `testing-deferred` | `CleanExpiredMediaUploads`, `PruneOperationsEvents` |
| Archived Media Asset Purge Command (`media:purge-archived`) | `api` | `testing-deferred` | `PurgeArchivedMedia` scheduled daily in `Kernel.php` |
| Analytics & Diagnostic Event Pruning (`analytics:prune-events`) | `api` | `testing-deferred` | `PruneAnalyticsEvents` scheduled daily in `Kernel.php` |

## 14. Production Infrastructure and Deployment Configuration

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Dev Compose, Build Compose, Backup/Verify Scripts, Worker Dockerfile | `infra`, `worker` | `testing-deferred` | `compose.yaml`, `scripts/production-backup.sh`, `apps/worker/docker/Dockerfile.prod` |
| Production Worker Image in `compose.production-build.yaml` & `.env.production.example` | `infra` | `testing-deferred` | `worker-image` service & `WORKER_IMAGE` / `MEDIA_ARCHIVE_RETENTION_DAYS` |
| Production Runtime Compose (`compose.production.yaml`) | `infra` | `testing-deferred` | Validated with `docker compose config -q` |
| Live Cloud Hosting, TLS Proxy, Registry, Restore Rehearsal | `infra` | `blocked` | Blocked on external cloud environment, secrets & registry |
