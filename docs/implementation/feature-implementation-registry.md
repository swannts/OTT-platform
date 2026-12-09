# OTT Platform Feature Implementation Registry

**Baseline Branch:** `main` (`d0f64b2ee9aa6845de970ed9fa99198b04e4503d`) -> Working Branch: `feat/admin-management-completion`
**Scope:** Existing OTT platform (`apps/api`, `apps/admin`, `apps/web`, `apps/mobile`, `apps/worker`, `compose*.yaml`, `.github/workflows/`). Rust migration (`apps/rust-api`) is explicitly excluded.  
**Status Legend:**
- `implemented` — Complete in source code for the current architecture.
- `partial` — Core path exists, with specific documented gaps.
- `missing` — Not yet implemented in source code.
- `blocked` — Cannot be completed/verified without external provider accounts, credentials, secrets, hardware, or production infrastructure.
- `testing-deferred` — Implemented in source; comprehensive runtime/E2E/load/device testing deferred to the project owner.

---

## 0. Administration Portal Completion (Current Branch)

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Customer directory filters, account details/editing, status controls, password-reset assistance, profiles, devices, subscriptions, PPV rentals, transactions, support history and internal notes | `api`, `admin` | `testing-deferred` | `/api/admin/customers` supports bounded pagination, account status, UTC registration date ranges, current non-trial/trial/expired/no-current-subscription lifecycle, and active-device presence filters; `/dashboard/customers` exposes the same server-side filters. Customer/account routes remain permission protected; audited updates and access changes, internal notes in additive `admin_customer_notes`, and separate `admin.users.ban` permission remain. Composite indexes support registration, customer-subscription lifecycle and device-presence filters. Focused `AdminCustomerManagementTest` coverage was extended but is unexecuted. |
| Support SLA policies, ticket deadlines, response provenance, and bilingual saved responses | `api`, `admin` | `testing-deferred` | `/api/admin/support/response-templates` provides audited bilingual English/Bangla templates, separately permissioned for support-agent view and manager edits; agents copy matching category templates into their approved external channel, then log a response only after sending it. No message is sent by this workflow. Existing SLA policies snapshot elapsed-time targets; internal notes do not satisfy first response; legacy timestamps without provenance remain unverified. `SupportResponseTemplatesTest` and `SupportOperationsTest` cannot run because `apps/api/vendor/bin/phpunit` is absent. |
| Customer route authorization and staff-account exclusion | `api` | `testing-deferred` | Existing canonical `admin.users.view/update/suspend` permissions plus new `admin.users.ban`; customer endpoints exclude users with administrative roles and revoke tokens/devices/playback sessions on suspension or ban. |
| Executive and subscription overview totals | `api`, `admin` | `testing-deferred` | `/api/admin/dashboard` and `/api/admin/subscriptions/overview` count current non-trial and trial subscribers from active, unexpired subscription records rather than trusting `users.is_subscribe`; series totals accept `tvshow` and `tv_show`. These operational counts do not represent settled paid revenue. Focused `AdminExecutiveDashboardTest` coverage added; runtime verification deferred. |
| Administrative task inbox, bounded bulk actions and overdue escalation | `api`, `admin` | `testing-deferred` | `/api/admin/tasks/bulk` supports one status change or reassignment over at most 50 UUIDv7 task IDs. It locks rows in stable order, rechecks participant/assigner authorization for the entire set, and commits all or none; each changed task retains its own audit/event record and sends internal notices to affected participants. The task inbox supports row/page selection, confirms bulk status updates and provides manager-only reassignment. Overdue delegated-task escalation uses a locked, unique task/assignee/deadline ledger and atomically notifies the still-active creator once; the task activity view displays escalation history. Focused `AdminTaskWorkflowTest` cases cover authorization, deduplication, history, notifications, size limits and inaccessible-task rollback; migration, database and browser verification deferred. |
| Controlled operations automation for support SLA and incident creation | `api`, `admin` | `partial` | Versioned rules support allowlisted staff-only notification or follow-up task actions. Incident creation records idempotent executions in its opening transaction; execution waits for an active, authorized assignee and revalidates the incident/rule before action. Exhausted support and incident runs allow one audited manual retry, for at most six total attempts, after revalidating their active rule and source eligibility. Focused API regression coverage added but unexecuted; remaining trigger categories and runtime/database/scheduler verification are incomplete. |
| Homepage merchandising for catalog rows, Live TV and PPV | `api`, `admin`, `web` | `testing-deferred` | Homepage layout supports automatic or ordered curation for Trending Now, Live Now channels, Top 10, Popular TV Shows, Popular Movies and Pay-Per-View. `HomepagePayPerViewCatalogService` searches eligible movies, series, videos, seasons and episodes; IDs are revalidated for active PPV eligibility at save and public hydration, and mixed item order is preserved using existing entitlement-aware resources. `MarketingOperationsTest` covers channel and mixed PPV search, save and public hydration but is unexecuted; admin/browser runtime verification deferred. |
| Playback operations monitoring and visitor trend | `api`, `admin` | `testing-deferred` | `PlaybackOperationsService` and `/dashboard/operations` report active, unexpired server playback leases, distinct signed-in accounts, a seven-day daily sessions/accounts chart, unambiguous client-reported startup outcomes and latency, rebuffer and client-error counts, plus filtered diagnostic events. Startup success excludes sessions reporting both success and failure; personal viewer/device/session identifiers are omitted. Additive composite indexes support creation-date/viewer and active-lease queries. Session counts reflect server authorization/heartbeat activity, not anonymous visits or verified video display. `TechnicalOperationsTest` coverage added; API/database/browser verification deferred. Device/browser/app, geographic, DRM, and provider telemetry are not collected. |
| Catalog source media selection | `api`, `admin` | `testing-deferred` | Draft movie/TV show, episode and standalone-video editors now expose ready library assets to users with `media.view` and `media.update`; APIs validate asset readiness/category, recheck under transaction lock and separately enforce media permission. Artwork URLs remain supported. |
| Draft movie/TV show genre and cast/crew assignments | `api`, `admin` | `testing-deferred` | Catalog editor now persists UUID-linked genre and talent assignments transactionally. Assignment IDs are included in review snapshots so changing assignments after submission invalidates the pending review. |
| Department navigation and template-route restriction | `admin` | `testing-deferred` | Navigation now separates existing OTT operations by department. Minimals demo routes are replaced with `notFound()` pages; `/dashboard/user/list` now opens the customer directory; the remaining mock-backed `/dashboard/user/account` route is also disabled, and the mock contacts popover is removed from the production admin header. |
| Subscription complimentary access, extensions and historical adjustment reconciliation | `api`, `admin` | `partial` | Existing plan, trial, subscriber detail and cancellation workflows remain. Audited manual entitlement adjustment, complimentary grant, and historical reconciliation workflow are not implemented in this branch. |
| Public general settings workspace | `api`, `admin` | `testing-deferred` | `/dashboard/settings/general` edits an explicit allowlist of public identity/contact values in the existing `settings` table; `settings.general.manage`, validation, change reason, audit log and post-commit `settings.all` cache invalidation are enforced. Credentials and arbitrary setting keys are excluded. |
| Centralized platform settings workspace | `api`, `admin` | `partial` | General public settings have a modern UI/API; bilingual static pages, FAQs and blog articles now have modern permission-gated editorial workflows, while security, integrations, localization keys, artwork and broader settings remain in existing legacy modules or separate workflows. See `admin-enterprise-implementation-registry.md`. |
| Bilingual static page CMS with independent approval | `api`, `admin`, `web` | `testing-deferred` | `/dashboard/cms/pages` edits UUIDv7 page revisions in `admin_cms_page_revisions`; admin page references use slugs while preserving the legacy page primary key internally. `cms.pages.view/manage/approve` separates editor and reviewer. Approval atomically publishes sanitized English/Bangla content. Legacy Laravel page mutation handlers return 410 so they cannot bypass approval. Public lookup excludes inactive pages; missing pages return 404 instead of invented policy text. |
| Next.js CMS for FAQs, blog editing, onboarding and SEO | `api`, `admin`, `web` | `partial` | Static pages and bilingual FAQ/blog drafts now have modern audited, independently reviewed publishing workflows. Article SEO titles and descriptions are revised and approved with the article and consumed by server-rendered detail metadata. FAQ and blog version history is retained in additive revision tables; older FAQ create revisions without linked public IDs cannot be restored. Onboarding CMS and global SEO publication management remain unimplemented; comprehensive API/database/browser verification is deferred. |
| Next.js ad operations for VAST campaigns | `api`, `admin` | `testing-deferred` | `AdminVastCampaignController`, `AdvertisingCampaignsPage.jsx`, `/dashboard/advertising`, additive revision history and UUIDv7 public identifiers provide permission-gated campaign drafts, independent approval, scheduled activation and audited emergency pause through the existing VAST delivery table. Custom/display ads, advertiser accounting, delivery analytics and targeting unsupported by the current player remain incomplete. |
| Transactional notification-template editor and previews | `api`, `admin` | `partial` | New protected editor manages existing channel settings and per-recipient-type English/Bangla template mappings with audit reasons and local preview. It does not send notifications. Existing `CommonNotification` selection currently ignores mapping language, so recipient-locale delivery remains incomplete; consent-aware sends are not exposed. |
| Comprehensive end-to-end verification of the portal | `api`, `admin` | `testing-deferred` | API `vendor/` is absent. Admin `node_modules/` is root-owned/empty; clean npm install is blocked by lockfile mismatch (`hls.js@1.7.4`) and the no-lockfile install hit filesystem `EACCES`. Owner verification remains required. |

---

## 1. Full Content Catalog Management

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Standalone Video Draft CRUD & Artwork Upload | `api`, `admin` | `testing-deferred` | `AdminVideoCatalogController`, `/dashboard/videos` |
| Customer Catalog Browse, Search, Details | `api`, `web`, `mobile` | `testing-deferred` | `EntertainmentsController`, `VideosController`, `apps/web`, `apps/mobile` |
| Admin REST API & UI for Movies & TV Shows | `api`, `admin` | `testing-deferred` | `AdminCatalogController::entertainments*`, `/api/admin/entertainments*`, `/dashboard/catalog` |
| Admin REST API & UI for Seasons & Episodes | `api`, `admin` | `testing-deferred` | `AdminCatalogController::seasons*`, `episodes*`, `/dashboard/catalog` |
| Admin REST API & UI for Genres & Cast/Crew | `api`, `admin` | `testing-deferred` | `AdminCatalogController::genres*`, `castCrew*`, `/dashboard/catalog` |
| Admin REST API & UI for Bulk Import (`Import*Job`) | `api`, `admin` | `testing-deferred` | `AdminCatalogController::bulkImport`, `AdminCatalogImportRunController`, `CatalogImportRunner`, `CatalogImportOutcomeReporter`, `/api/admin/catalog/import`, `/api/admin/catalog/import-runs`, `/dashboard/catalog`; run history reports aggregate total/success/failure row counts after import completion |
| Governed catalog archive and restore | `api`, `admin` | `testing-deferred` | `AdminContentArchiveService`, `AdminContentArchiveController`, `/api/admin/content/archives`, `/dashboard/content/archive`; required reasons, separate archive/restore permissions, transactional audit records, active archive list, targeted cache invalidation, series episode guard, and restore-to-draft behavior. Additive `admin_content_archive_events` table; focused `AdminContentArchiveTest` added; migration rollback intentionally refuses to erase recorded history; migration/API/admin runtime verification deferred. |
| Cross-Catalog Release-Date Calendar | `api`, `admin` | `testing-deferred` | Permission-gated, paginated query over real movie/series, episode and video release dates at `/api/admin/content/release-calendar` and `/dashboard/content/releases`; calendar entries do not independently schedule publication. Focused `AdminContentReleaseCalendarTest` added; runtime verification deferred. |
| Governed published metadata revisions | `api`, `admin` | `testing-deferred` | Additive review fields store typed proposals, integrity hashes and required reasons. `/api/admin/content/{contentType}/{content}/revisions` stages selected bilingual title/description, poster and release-date changes; the live item remains unchanged through independent review and only changes at publication after source/proposal integrity checks. Reviewers search published titles and see current-to-proposed field values. Public detail caches are versioned and invalidated after commit. Focused regression coverage is added but unexecuted; artwork BlurHash dispatch is restricted to configured public-storage URLs. See `AdminContentWorkflowController`, `PublishedContentRevisionData`, `AdminContentPublicationService` and `ContentReviewPage.jsx`. |

## 2. Professional Media Asset Management

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Chunked Upload, Transcoding Worker, Versioning, Tracks | `api`, `admin`, `worker` | `testing-deferred` | `AdminMediaController`, `apps/worker/internal/handlers/media_transcode.go` |
| Asset Library Filters (resolution, provider, category) | `api`, `admin` | `testing-deferred` | `AdminMediaController::index()` resolution filter + `MediaLibrary.jsx` |
| Owner-scoped Media Library Saved Searches | `api`, `admin` | `testing-deferred` | `/api/admin/media/saved-searches` and the Media Library filter bar save/load/delete validated allowlisted filters for the signed-in staff owner. The additive UUIDv7 `admin_media_saved_searches` table enforces owner/name uniqueness and user isolation; filters are re-applied through the existing server-side asset index. Focused `AdminMediaSavedSearchTest` coverage is added; migration, API and admin runtime verification deferred. |
| Centralized Artwork Management | `api`, `admin` | `testing-deferred` | `AdminMediaController::artworkIndex`, `uploadArtwork`, `MediaArtworkPanel` |
| Detailed Rendition Inventory & Per-Tier Storage Accounting | `api`, `admin` | `testing-deferred` | `AdminMediaController::renditions`, `storage()` (`local_source_bytes`, `local_rendition_bytes`, `local_track_bytes`), `MediaAssetDetailsPage.jsx` |
| Processing Queue Priority & Interrupted-Job Recovery | `api`, `admin`, `worker` | `testing-deferred` | `ott.media.processing.v2` (`x-max-priority: 255`) + legacy drain, `EventPublisher` unrouted detection, `RecoverInterruptedMediaJobs` |
| Advanced Admin Media Preview (`hls.js`, quality/subtitles, DASH, token refresh) | `api`, `admin` | `testing-deferred` | `AdminMediaController::preview` / `previewFile` + `MediaAssetDetailsPage.jsx` |
| Asset-Level Review & Audit History | `api`, `admin` | `testing-deferred` | `media_quality_reviews` table, `AdminMediaController::history`, `MediaAssetDetailsPage.jsx` |
| Processing & Storage Analytics | `api`, `admin` | `testing-deferred` | `AdminMediaController::analytics` (DB-aggregated time-series/failure-code/duration metrics), `MediaAnalyticsPanel` |
| Provider-Neutral Worker Transcode Storage (S3/R2) | `worker` | `testing-deferred` | Go worker `internal/storage/s3.go` (AWS SigV4) + `media_transcode.go` download/upload/cleanup for `s3`/`r2`; live S3/R2 verification blocked on credentials |

## 3. Editorial and Quality Approval Workflows

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Maker-Checker Review Queue (`entertainment`, `video`, `episode`) | `api`, `admin` | `testing-deferred` | `AdminContentWorkflowController`, `ContentReviewPage.jsx` |
| Mandatory Media QC Approval Before Publication | `api` | `testing-deferred` | Enforced in `AdminContentPublicationService`, `EntertainmentsController`, `EpisodesController`, `VideosController`, `ModuleTrait`, and `Import*Job` |
| Published-Content Media Replacement Approval | `api`, `admin` | `testing-deferred` | `media_replacement_requests`, `AdminMediaController::proposeReplacement`/`approveReplacement`/`rejectReplacement`, `MediaReplacementApprovals` |
| Scheduled Editorial Publication (`content.schedule`) | `api` | `testing-deferred` | `PublishScheduledContent` (`content:publish-scheduled` in `Kernel.php`) |
| Accessible Rejection Dialog | `admin` | `testing-deferred` | Replaced `window.prompt()` with MUI `Dialog` in `ContentReviewPage.jsx` |

## 4. Content Rights and Licensing Operations

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| UUIDv7 licensor directory, maker-checker acquisition pipeline, idempotent negotiation history, and linked follow-up tasks | `api`, `admin` | `testing-deferred` | `content_acquisition_licensors`, `content_acquisition_opportunities`, `content_acquisition_negotiation_logs`, `AdminContentAcquisitionController`, `AdminTaskService`, `/dashboard/content/acquisition`, `/dashboard/tasks`; reviewer approval authorizes negotiation only, after which staff can record audited contact summaries/follow-up and optionally create a linked self-assigned task in the same transaction. Unique scoped idempotency keys and request hashes prevent duplicate notes/tasks during retries. No signed rights or payment records are created. Focused workflow coverage was extended but remains unexecuted. Structured terms, contract linkage and legal/financial workflow remain incomplete. |
| Playback License Windows & ISO Territories | `api`, `admin` | `testing-deferred` | `AdminContentLicensingController`, `PlaybackEntitlementService` |
| Rights Contracts CRUD, PDF/DOCX Upload, Overlap Check | `api`, `admin` | `testing-deferred` | `AdminContentRightsController`, `ContentLicensingPage.jsx` |
| Contract Deactivate & Replace Workflows | `api`, `admin` | `testing-deferred` | `AdminContentRightsController::deactivate`, `replace`, `ContentLicensingPage.jsx` |
| Automated Rights Expiry Sweep (`content:expire-rights`) | `api` | `testing-deferred` | `ExpireContentRights` scheduled daily in `Kernel.php` |

## 5. Production CDN and Cloud Storage Integration

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Local `private` Disk Signed HLS Delivery | `api` | `testing-deferred` | `PlaybackMediaController`, `PlaybackMediaUrlService` |
| Bunny CDN `bcdn_token` HS256 Signing | `api` | `testing-deferred` | `BunnyStreamProvider::authorizePlayback()` |
| CDN Signed URL Adapter (`cloudfront` / `cloudflare`) | `api`, `infra` | `partial` | `CdnMediaUrlService` and Cloudflare verifier reject inactive/expired keys and avoid legacy key fallback with an authoritative ring. Rotation is source-level only; live edge/key verification remains external. |
| CDN session revocation | `api`, `infra` | `testing-deferred` | `PublishCdnSessionRevocations` now evaluates per-session entitlement (preserving free content and valid verified PPV/rentals, revoking expired/downgraded subscription sessions via batched bulk queries) and `CheckSubscription` uses `subscriptions:check`. Durable `cdn_session_revocations` outbox + Cloudflare KV push remain eventually consistent; live KV propagation & receipt verification remain deferred. |
| Provider-Neutral S3/R2 Storage & Direct Multipart Upload | `api`, `worker` | `testing-deferred` | `AdminMediaStorageController` + `MultipartUploadRecoveryService` + `RecoverInterruptedMultipartUploads` (`media:recover-multipart-uploads` every 5 min) + `CleanExpiredMediaUploads` reconcile `completing`/expired sessions via `headObject`, recover valid objects idempotently without duplicating `MediaProcessingJob`, and safely delete invalid/abandoned objects. Live object storage credentials remain blocked/deferred. |
| Live Cloud Origin Isolation, Proxy CIDRs & Edge Rotation | `infra` | `blocked` | Blocked on cloud bucket, CDN zone, origin keys, and `PLAYBACK_GEO_TRUSTED_PROXY_CIDRS` |

## 6. Commercial DRM Integration Architecture

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| DRM Config & Policy Management (`media.drm.configure`) | `api`, `admin` | `testing-deferred` | `AdminMediaController::drmConfiguration()`, `AdminDrmController::updateConfiguration()` |
| DRM Provider Adapter, License Proxy & Client Wiring | `api`, `web`, `mobile`, `worker` | `testing-deferred` | Go worker `packageCommercialDRM` packages ABR video ladder + external tracks with Shaka Packager (`drm_master.m3u8` / `drm_manifest.mpd`), supports per-asset `DRM_KEY_PROVISION_URL` key provisioning, and persists `metadata.drm` provenance. `PlaybackAuthorizationAction` / `PlaybackSessionController` enforce content-specific `drm_required` / `drm_policy` (`paid_only` / `always` / `explicit`) without falling back to clear playback, and `PlaybackMediaController` supports `.mpd`. Live commercial DRM provider key server, certs & E2E verification remain blocked/deferred. |
| Live Widevine / FairPlay / PlayReady Commercial License Issuance | `api`, `web`, `mobile`, `worker` | `blocked` | Blocked on commercial DRM provider account, CENC/FairPlay packaging keys/certs & test devices |

## 7. Playback Security and Entitlement Enforcement

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Sanctum Device Binding, Concurrency Lock, Signed HLS, Geo/Plan | `api`, `web`, `mobile` | `testing-deferred` | `PlaybackSessionController`, `PlaybackEntitlementService` |
| Bunny Stream Quality Enforcement (`max-video-quality`) | `api` | `testing-deferred` | `BunnyStreamProvider::authorizeFilteredMasterPlaylist()`, `PlaybackMediaController::bunnyManifest` (path-scoped `token_path` per variant; fails closed `503` if unreachable) |

## 8. Subscription Management and Financial Operations

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Plans, Regional Pricing, Coupons, Refunds, Disputes, Webhooks | `api`, `admin` | `testing-deferred` | `AdminSubscriptionController`, `AdminFinanceController` (SSLCOMMERZ merchant config, refund execution & status lookup, BDT ledger), `SslcommerzService` + `SslcommerzCallbackController` (v4 session, validation API, IPN, risk_level guard) |
| Subscriber Search/Filters, Detail Snapshot & Provider-Synced Cancel | `api`, `admin` | `testing-deferred` | `SubscriptionCancellationService`, `AdminSubscriptionController::cancelAtPeriodEnd`, `WebPaymentApiController::cancelSubscription`, `User::subscriptionPackage()` `end_date` check, `subscriptions:check` scheduled (prepaid fixed-duration model) |
| Explicit Trial Policy Controls & Customer Checkout (`trial_policies`) | `api`, `admin`, `web`, `mobile` | `testing-deferred` | No-card free trial enrollment (`TrialEligibilityService`, `requires_payment_method` disabled for BD checkout, paid SSLCOMMERZ fallback for ineligible users); `apps/web` SSLCOMMERZ-only BDT checkout; `apps/mobile` unconditionally consumption-only; mobile Stripe PaymentIntent create/verify and non-SSLCOMMERZ purchase verification return HTTP 410; legacy provider webhook routes are retired. Historical ledger/refund records remain available for finance operations. |
| Finance-Gated Performance Metrics | `api`, `admin` | `testing-deferred` | `AdminSubscriptionController::performance()` gates revenue behind `finance.payments.view` |
| UUIDv7 Supplier Expense Claims with Independent Finance Review | `api`, `admin` | `testing-deferred` | Additive `finance_expense_claims`, idempotent claim submission, supplier invoice duplicate detection, separate `finance.expenses.view/manage/approve` permissions, independent reasoned approval/rejection and `/dashboard/finance/expenses`; claims do not imply payment or accounting posting. Focused `FinanceExpenseClaimsTest` added; runtime verification remains deferred. |
| UUIDv7 Monthly Finance Budgets with Revisioned Maker-Checker | `api`, `admin` | `testing-deferred` | Additive budget scope/version tables, serialized monthly proposals, idempotency, immutable approved revision history, independent approval and `/dashboard/finance/budgets`; claim totals are not presented as paid actuals. Focused `FinanceBudgetWorkflowTest` added; runtime verification remains deferred. |
| Provider-Backed Payment Reconciliation (Single, Batch, Scheduled & RevenueCat) | `api`, `admin` | `testing-deferred` | `PaymentReconciliationService` (`sslcommerz` `queryByTranId`, `unknown` vs `matched`/`mismatch`, Paystack refund pagination, local fulfillment check, exact RevenueCat tx match) |
| Customer Web Downloadable/Printable Invoice & Manual Renewal | `web` | `testing-deferred` | `BillingSection.tsx` (`Asia/Dhaka` display, `Renew / Extend Plan` action) |
| Gateway Sandbox / Live Payment Verification | `api`, `web`, `mobile` | `blocked` | Blocked on SSLCOMMERZ merchant `store_id` / `store_password` sandbox & live credentials |

## 9. Bunny Stream Provider Capabilities

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| TUS Upload, Webhook Verification, Reconciliation, Token Playback | `api`, `admin` | `testing-deferred` | `BunnyStreamProvider`, `BunnyStreamWebhookController`, `ReconcileBunnyMedia` |
| Live Provider Connection Probe (`GET /library/{libraryId}`) | `api`, `admin` | `testing-deferred` | `BunnyStreamProvider::probeConnection()`, `AdminMediaStorageController::probeProvider`, `MediaProviderSettings.jsx` |
| Subtitle Captions, Re-encode & Library Statistics | `api`, `admin` | `testing-deferred` | `BunnyStreamProvider::addCaption`, `deleteCaption`, `reencodeVideo`, `getStatistics` wired into `AdminMediaController` |
| Audio Track Mutation, Processing Cancellation & Commercial DRM | `api`, `admin` | `blocked` | Unsupported by official Bunny Stream API (`capabilities()` reports `false`, returns `501`) |
| Live Bunny API Verification | `api`, `admin` | `blocked` | Blocked on `BUNNY_STREAM_LIBRARY_ID`, API key & CDN hostname |

## 10. Live TV Operations and Monitoring

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Channel EPG CRUD, State Transitions, Takedown/Restore | `api`, `admin` | `testing-deferred` | `AdminLiveTvOperationsController`, `LiveTvOperationsPage.jsx` |
| Admin Live TV Channel CRUD, Allowlisted Stream Probe & History | `api`, `admin` | `testing-deferred` | `AdminLiveTvOperationsController::storeChannel`/`updateChannel`/`destroyChannel`/`probeChannel`/`probeHistory`, channel-scoped sanitized audit history, `LiveTvOperationsPage.jsx`; probe is enabled using `stream_configured` without exposing the raw stream URL |
| Customer Public EPG Endpoint & Now/Next UI | `api`, `web`, `mobile` | `testing-deferred` | `GET /api/v3/live-tv/schedules`, `LiveTvSection.tsx`, `apps/mobile/lib/screens/live_tv/` |

## 11. Customer-Facing Web and Mobile Feature Parity

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Core Browse, Search, Details, Watchlist, Profiles, Checkout | `web`, `mobile` | `testing-deferred` | Existing `apps/web` & `apps/mobile` flows |
| Web Player Audio & Subtitle Track Selection | `web` | `testing-deferred` | `VideoPlayer.tsx`, `VidstackPlayer.tsx`, `PlayerControls.tsx`, `QualityMenu.tsx` |
| Web RTL (`dir="rtl"`) & Arabic (`ar`) Locale | `web` | `testing-deferred` | `apps/web/src/locales/ar.ts`, `LanguageProvider.tsx`, `LanguageSwitcher.tsx` |
| Mobile Audio Track Selection, Playback Diagnostics, Mark-Read, Branding | `mobile` | `testing-deferred` | `PlayerManager`, `VideoSettingsDialog`, `VideoPlayerController`, `NotificationController`, `BrandingConfig` |
| Android TV Leanback & Firebase Build (`com.swann.ott`) | `mobile` | `blocked` | Blocked on Firebase `google-services.json`, AdMob IDs, TV device |

## 12. Analytics, Reporting and Marketing Workflows

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Analytics Dashboard, Scheduled Reports, CSV Download and Verified Cash Flow | `api`, `admin` | `testing-deferred` | `AdminAnalyticsService::verifiedCashSeries` separates legacy paid transaction rows from fulfilled `verified_payments`, subtracts only `refund_requests.status=succeeded` records by refund execution date, and groups daily integer minor-unit flows by source currency, gateway and purchase type. Additive fulfilled-at/user and refund-status/execution indexes support bounded period scans. The admin dashboard labels cash flow as distinct from settlement/accounting and the regression fixture covers partial-refund arithmetic. Migration, PHPUnit and owner runtime verification remain deferred. |
| Marketing Campaigns, Accessible Dialogs | `api`, `admin` | `testing-deferred` | `AdminMarketingController`, `MarketingOperationsPage.jsx` |
| Homepage Draft, Preview & Scheduled Publication | `api`, `admin` | `testing-deferred` | `AdminMarketingController::saveHomepageDraft`/`previewHomepage`/`scheduleHomepage`, `PublishScheduledHomepage` (`marketing:publish-homepage`), `MarketingOperationsPage.jsx` |

## 13. Storage Lifecycle and Asset Retention

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Expired Upload Cleanup & Operations Event Pruning | `api` | `testing-deferred` | `CleanExpiredMediaUploads`, `PruneOperationsEvents` |
| Durable Archived Media Purge (`media:purge-archived` & `deletion_state`) | `api` | `testing-deferred` | `PurgeArchivedMedia` 3-phase lifecycle (`deletion_state` + expiring `purge_lease_expires_at` + bounded `purge_attempts` + `next_purge_at` -> external Bunny/S3/disk delete -> `forceDelete()`), `AdminMediaController` `purging_at`/`deletion_state` & active dependency guards |
| Orphan Media Scanner & Cleanup (`media:clean-orphans`) | `api`, `admin` | `testing-deferred` | `OrphanMediaService`, `CleanOrphanMediaFiles`, `AdminMediaController::orphans`/`cleanOrphans`, `MediaOrphanCleanup` |
| Analytics & Diagnostic Event Pruning (`analytics:prune-events`) | `api` | `testing-deferred` | `PruneAnalyticsEvents` scheduled daily in `Kernel.php` |

## 14. Production Infrastructure, Deployment & CI/CD

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| Dev Compose, Build Compose, Production Runtime Compose, Backup Scripts | `infra`, `worker` | `testing-deferred` | `compose.yaml`, `compose.production-build.yaml`, `compose.production.yaml`, `scripts/production-backup.sh` |
| Automated CI/CD Workflows (`.github/workflows/`) | `infra` | `testing-deferred` | `ci-api.yml`, `ci-web-admin.yml`, `ci-worker.yml`, `ci-mobile.yml`, `cd-images.yml` |
| Live Cloud Hosting, TLS Proxy, Registry, Restore Rehearsal | `infra` | `blocked` | Blocked on external cloud environment, secrets & registry |

## 15. Bangladesh SSLCOMMERZ, PPV Checkout & Streaming Security Corrections

| Feature | Apps | Status | Notes & References |
| --- | --- | --- | --- |
| SSLCOMMERZ Shared Validation, Strict Minor Units & Sandbox Pinning | `api` | `testing-deferred` | `SslcommerzValidationService` now performs bounded provider verification outside transactions, normalizes immutable evidence, then rechecks locked local payment, merchant environment, purchase identity, amount, currency, coupon and risk state before idempotent fulfillment; historical merchant IDs remain environment-scoped. Subscription/PPV verification dispatch remains distinct. Comprehensive owner verification remains pending. |
| Scheduled SSLCOMMERZ Pending Payment Recovery & Admin Risk/Recovery Workflow | `api`, `admin` | `testing-deferred` | Recovery uses `validateAndFulfill`; risk review uses a dedicated evidence-checked fulfillment path. `mark_for_refund` creates a normal pending, maker/checker refund request surfaced in Finance operations. Owner runtime verification remains pending. |
| SSLCOMMERZ Refund Execution Safety, Status Sync & Entitlement Policies | `api`, `admin` | `testing-deferred` | Refund references are uniquely scoped by provider, environment and merchant; status reconciliation verifies refund reference, merchant transaction ID and original bank transaction ID. SSLCOMMERZ's documented status response omits refund amount/currency, so manually supplied references remain unresolved until independent maker-checker approval records external evidence; only locally initiated exact-amount refunds may auto-finalize. Entitlement synchronization shares the refund-status transaction. Comprehensive owner/provider verification remains pending. |
| Prepaid Same-Plan Renewal and Refundable Entitlement Provenance | `api`, `web` | `testing-deferred` | Same-plan paid renewals extend the existing valid expiration under a per-user lock; each payment keeps its own transaction/invoice and `subscription_entitlement_periods` provenance. Refunds remove only the unused portion of that purchase and reflow later paid periods so subsequent refunds use current boundaries. Legacy periods are reconstructed only from a complete matching BDT payment/transaction chain whose computed boundaries match the stored subscription; ambiguous, partial, or previously refunded history requires controlled reconciliation. Activation, cancellation scheduling, legacy activation and RevenueCat state changes bump a customer-scoped cache generation after commit; unrelated caches remain untouched. No new schema changes in this correction. Comprehensive owner verification remains pending. |
| Customer PPV BDT Checkout & Pending Payment Polling | `web` | `implemented` | `apps/web/src/app/rent/[type]/[id]/page.tsx`, `LockedPlayer.tsx`, `VideoPlayer.tsx`, `payment-success/page.tsx` |
| Unified Playback & CDN Revocation Entitlement Evaluation | `api` | `implemented` | `PlaybackEntitlementService::evaluateAccessPolicy`, `isLicenseWindowActive`, `PublishCdnSessionRevocations` |
| Commercial DRM Packaging & Production Key-Provisioning Guard | `worker` | `implemented` | `media_transcode.go` (`a.drm_required`, `DRM_KEY_PROVISION_URL` required in production, `cbcs`/`cenc` scheme, key redaction) |
| Central approval inbox, reviewer routing, history and SLA escalation | `api`, `admin` | `testing-deferred` | Fifteen existing department workflows are permission-scoped; reviewer assignment and history remain auditable, and overdue items notify active staff in the configured role only when those staff also hold the domain approval permission. UUIDv7 escalation records deduplicate notifications by domain/item/deadline, and submitters are excluded. Focused `AdminApprovalInboxTest` coverage added but unexecuted; database, migration, scheduler and browser verification deferred. External email/push escalation remains incomplete. |
| Periodic administrative staff access review cycles | `api`, `admin` | `testing-deferred` | Security managers create UUIDv7 cycles with due dates, select active administrative subjects and independent active approvers, and receive balanced reviewer assignments. Reviewers inspect assigned subjects and submit campaign-bound reasoned decisions; snapshot, audit, item completion and final campaign status commit together. Managers can reassign reviewers or waive pending items with required reasons; UUIDv7 campaign events preserve assignment, completion, reassignment and waiver history and commit with audit records. `AdminAccessReviewTest` covers assignment, completion, reassignment and waiver but is unexecuted; migrations, database and browser verification deferred. Cycles are manually initiated and access remediation remains a separate staff workflow. |
| Security case investigation, disposition history, and searchable queue | `api`, `admin` | `testing-deferred` | Opening a case stores the initial event atomically; internal notes and actor-attributed history use additive UUIDv7 `admin_security_case_events`; row-locked status changes require explanation and enforce `open → investigating → resolved/dismissed`; closed cases reject further notes/transitions. Case queue search, status/type/severity filters, aggregate status counts and bounded pagination run server-side. `AdminSecurityCaseWorkflowTest` covers transitions, closed-case guards, missing cases, filters and pagination but is unexecuted; migration, database and browser verification deferred. |
