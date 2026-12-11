# NOOR Islamic Cinema — Post-Release Backlog

**Frozen Baseline:** Branch `feat/admin-management-completion` (implementation closure, 2026-12-11)  
**Purpose:** Track deferred noncritical improvements, scalability benchmarks, optional UI/BI enhancements, external provider integrations, and host verification items outside the release-closure blocker bar. None of these items block owner-led acceptance testing.

---

## 1. Scalability & Database Optimization

- High-volume soak benchmarks for 8-table staged historical backfills (`AnalyticsRollupService::runBackfill()`) and `AnalyticsProcessingLease` under multi-worker contention.
- Queue backpressure, worker autoscaling, and Redis/Horizon tuning for peak concurrency events.
- External BI data warehouse synchronization pipeline (if required post-launch).
- Historical raw event archival storage offloading beyond the configurable `analytics_raw_event_retention_days` window.

## 2. Rare Historical Edge Cases & Owner-Defined Policies

- Owner approval and provenance configuration for type-specific content completion thresholds (`trailer`, `clip`, `movie`, `episode`), beyond the current canonical v2 85% known-duration rule (and withheld unknown-duration classification).
- Owner accounting deferral policy / automated recognition schedules for multi-month prepaid subscription revenue recognition beyond cash collection / settlement batches.
- Owner-defined legal retention durations (`privacy_export_retention_days`, `analytics_raw_event_retention_days`), HR staff offboarding policy, commercial minimum guarantees, and maximum complimentary grant-day caps.

## 3. Optional Analytics, BI & Administration UI Enhancements

- Additional advanced chart types, interactive drag-and-drop widget layout rearrangement, and arbitrary chart annotation overlays on `CustomDashboardsPage.jsx`.
- Multi-factor ML/seasonal revenue forecasting beyond trailing 3-month source-backed estimates (`ExecutiveAnalyticsService::revenueForecast()`).
- Side-by-side poster comparison tool on catalog review queues and generic condition/action rule builder on automation workflows.
- PPV-specific standalone promotion engine and dedicated PPV purchase/refund reconciliation drawer (beyond catalog PPV terms & finance operations).

## 4. External Provider Dependencies & Infrastructure Monitoring

- Live / sandbox SSLCOMMERZ merchant credentials (`SSLCOMMERZ_STORE_ID`, `SSLCOMMERZ_STORE_PASS`) and imported bank settlement statement files.
- Live Bunny Stream / S3 / R2 storage credentials, commercial DRM license provider keys, CDN cache/key revocation verification, and scheduled automatic Live TV stream probes.
- External email, SMS, and mobile push notification delivery provider credentials (in-app notifications are operational).
- External Prometheus / Grafana telemetry exporters and verified offsite backup/restore automation.

## 5. Noncritical Frontend Tech Debt & Host Verification Tooling

- Clean up pre-existing unrelated TypeScript diagnostics in `apps/web` (`e2e/customer.spec.ts`, `playwright.config.ts`, `account/page.tsx`, `checkout/[planId]/page.tsx`, `rent/[type]/[id]/page.tsx`, `BillingSection.tsx`, `useAccountData.ts`, `VidstackPlayer.tsx`, `watch/[type]/[id]/page.tsx:128`).
- Clean up 9 legacy `react-hooks/set-state-in-effect` ESLint errors on older `apps/admin` CRUD pages (`CustomerManagementPage`, `BudgetsPage`, `AdminTasksPage`, etc.).
- Upgrade Flutter host Dart SDK from `3.11.3` to `>=3.12.0` (for `flutter_custom_tabs ^2.6.0`), regenerate `pubspec.lock`, and remove remaining unused legacy payment plugin dependencies while keeping mobile/TV consumption-only.
- Verify `apps/worker` (`go vet ./...`, `go test ./...`) in an environment with Go installed / running worker container.
- Execute owner-led full-stack E2E browser, mobile device, and TV QA once Chrome DevTools / target devices are attached.
