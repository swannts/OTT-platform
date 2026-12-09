# OTT Analytics, Business Intelligence & Graphical Monitoring — Implementation Registry

**Repository:** `ott-platform`  
**Working branch:** `feat/admin-management-completion`  
**Target market:** Bangladesh (BDT, `Asia/Dhaka` business reporting, UTC storage, English & Bangla, SSLCOMMERZ-only new purchases)  
**Assessment baseline:** Inspected existing `AdminAnalyticsService`, `AdminAnalyticsOpsService`, `ExecutiveAnalyticsService`, `PlaybackOperationsService`, `VisitorAnalyticsController`, `ScheduledAnalyticsReportRunner`, `apps/admin/src/components/chart` (`apexcharts` + `react-apexcharts`), `apps/admin/src/features/analytics`, `apps/web/src/lib/api.ts`, and `apps/mobile/lib/utils/api_end_points.dart`.

## Status definitions

- `Not implemented`
- `Backend foundation`
- `Backend implemented`
- `Frontend implemented`
- `Partially connected`
- `Runtime connected`
- `Implemented — testing deferred`
- `Requires owner-defined policy`
- `Externally blocked`
- `Deprecated`

## Reusable Existing Infrastructure

- **Event ingestion & telemetry:** `POST /api/v3/analytics/events` (`VisitorAnalyticsController`), `POST /api/v3/playback/diagnostics`, `playback_sessions`, `playback_diagnostic_events`, `visitor_analytics_events`, `ad_delivery_events`, `marketing_consent_events`.
- **Analytics services & reports:** `AdminAnalyticsService`, `AdminAnalyticsOpsService`, `ExecutiveAnalyticsService`, `ScheduledAnalyticsReportRunner`, `PlaybackOperationsService`, `AdminMediaProcessingService::analytics`, `AdminMarketingController::analytics`.
- **Financial & commercial sources:** `verified_payments`, `refund_requests`, `finance_settlement_batches`, `finance_gl_entries`, `finance_ap_ar_documents`, `finance_expense_claims`, `royalty_statements`, `ad_invoices`, `subscriptions`, `governed_entitlement_periods`.
- **Charting & UI:** Minimals MUI + `apexcharts` (`^3.49.1`) / `react-apexcharts` (`^1.4.1`) in `apps/admin/src/components/chart/`, React Hook Form + Zod, `useUrlTabs`, `DashboardContent`.

## Analytics & Monitoring Registry

| Feature ID | Module | Acceptance Criteria | Status | Backend Sources | Frontend Components | Permissions | Notes / Deferred |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `analytics.center.foundation` | M01 Analytics Center & M27 Frontend | Unified navigation, reusable ApexCharts widgets, global date/comparison filters | Partially connected | `AdminAnalyticsController`, `AdminExecutiveController` | `AnalyticsDashboardPage.jsx`, `ExecutiveBiPage.jsx`, `src/components/chart/` | `analytics.*.view` | Extending with unified Analytics Center routes & chart framework |
| `analytics.executive.command` | M02 Executive Command Center | Financial, Customer, Content, Operational KPIs with provenance & freshness | Partially connected | `ExecutiveAnalyticsService`, `AdminAnalyticsService` | `ExecutiveBiPage.jsx` | `analytics.revenue.view`, `admin.dashboard.view` | Needs operational KPIs, content KPIs, and previous-period deltas |
| `analytics.content.intelligence` | M03 Content Intelligence | Per-title metrics, leaderboards, release-cohort comparison | Partially connected | `AdminAnalyticsService::content` | `AnalyticsDashboardPage.jsx` | `analytics.content.view` | Needs per-title workspace, impressions/CTR/watch-time/profitability leaderboards |
| `analytics.video.retention` | M04 Video Audience Retention | Timestamp retention, skip/duplicate/pause/buffer exclusion, preview jump | Backend foundation | `VisitorAnalyticsController` (25/50/75/90% only) | None | `analytics.content.view`, `media.preview` | Needs granular bucketed `analytics_content_retention` & replay heatmap |
| `analytics.series.progression` | M05 Series & Episode | Episode-to-episode cohort funnel, season retention heatmap | Not implemented | None | None | `analytics.content.view` | Needs `analytics_series_progression` & cohort endpoint |
| `analytics.revenue.intelligence` | M06 Revenue Intelligence | Multi-granularity trends, gateway fees, AR/AP aging, budget vs actual | Partially connected | `AdminAnalyticsService::revenue`, `AdminFinanceAccountingService` | `AnalyticsDashboardPage.jsx`, `FinanceAccountingPage.jsx` | `analytics.revenue.view`, `finance.accounting.view` | Needs unified Revenue Intelligence view & aging charts |
| `analytics.content.profitability` | M07 Content Profitability | Direct/allocated revenue vs acquisition/royalty/ops costs, waterfall, ROI | Partially connected | `ExecutiveAnalyticsRepository::contentProfitability` | `ExecutiveBiPage.jsx` | `analytics.revenue.view`, `finance.royalties.view` | Needs configurable watch-time/view/weight attribution policies & cost ledger |
| `analytics.subscription.intelligence` | M08 Subscription Intelligence | Bangladesh prepaid lifecycle, renewals, upgrades/downgrades, coupons, churn | Partially connected | `AdminAnalyticsService::subscriptions`, `ExecutiveAnalyticsService` | `AnalyticsDashboardPage.jsx`, `SubscriptionManagementPage.jsx` | `analytics.subscriptions.view`, `subscriptions.view` | Needs renewal/reactivation/churn/plan-retention breakdown |
| `analytics.cohorts.retention` | M09 Customer Cohorts | Registration, first-paid, plan, device cohorts; immature cohort labeling | Backend foundation | `ExecutiveAnalyticsRepository::subscriberCohorts` | `ExecutiveBiPage.jsx` | `analytics.subscriptions.view`, `analytics.audience.view` | Needs retention matrix & curve endpoints |
| `analytics.audience.behavior` | M10 Audience Intelligence | DAU/WAU/MAU, devices, OS/browser/app versions, Asia/Dhaka heatmaps, BD divisions | Partially connected | `AdminAnalyticsService::audience` | `AnalyticsDashboardPage.jsx` | `analytics.audience.view` | Needs DAU/WAU/MAU, hour×weekday heatmap, BD division geo |
| `analytics.discovery.search` | M11 Discovery & Search | Top searches, zero-result queries, search-to-play/purchase, card CTR | Not implemented | None | None | `analytics.content.view`, `analytics.audience.view` | Needs search & discovery event ingestion + rollup |
| `analytics.streaming.realtime` | M12 Real-Time Streaming | Concurrent sessions, VOD vs Live TV, stream-limit violations, bounded polling | Partially connected | `AdminAnalyticsService::realtime`, `PlaybackOperationsService` | `AnalyticsDashboardPage.jsx`, `TechnicalOperationsPage.jsx` | `analytics.playback.view`, `operations.health.view` | Needs dedicated real-time streaming view & breakdown |
| `analytics.qoe.playback` | M13 Video QoE | Startup latency percentiles, buffering ratio, error breakdown, bitrate/resolution | Partially connected | `PlaybackOperationsService`, `AdminAnalyticsService::playback` | `TechnicalOperationsPage.jsx` | `analytics.playback.view` | Needs percentile/device/CDN QoE endpoints & UI |
| `analytics.livetv.monitoring` | M14 Live TV Monitoring | Channel concurrency, watch hours, probe availability, outage timeline | Partially connected | `AdminLiveTvOperationsController` | `LiveTvOperationsPage.jsx` | `operations.livetv.view` | Needs channel analytics & availability timeline |
| `analytics.media.infrastructure` | M15 Media & Infra Monitoring | Worker jobs, upload/transcode throughput, API/DB/Redis/RabbitMQ/backup health | Partially connected | `AdminMediaProcessingService`, `AdminTechnicalOperationsService` | `TechnicalOperationsPage.jsx`, `MediaManagementPage.jsx` | `operations.health.view`, `media.view` | Needs unified infrastructure & media analytics view |
| `analytics.advertising.bi` | M16 Advertising Intelligence | Campaign pacing, server-verified vs billable events, CPM/CTR/skip, revenue | Partially connected | `AdminAdvertisingOpsService`, `PublicExperienceService` | `AdvertisingCommercialsPage.jsx` | `advertising.campaigns.view`, `analytics.revenue.view` | Needs Advertising Intelligence dashboard & funnels |
| `analytics.marketing.bi` | M17 Marketing Intelligence | Campaign reach/conversion, ROAS, coupons, notifications, experiments | Partially connected | `AdminMarketingController::analytics`, `AdminAdvertisingOpsService` | `MarketingOperationsPage.jsx` | `marketing.campaigns.manage`, `analytics.audience.view` | Needs attribution window & Marketing Intelligence view |
| `analytics.commercial.licensors` | M18 Commercial & Licensors | Licensor revenue/costs/profitability, contract expiry, MG/royalty/dispute tracking | Partially connected | `AdminRoyaltyService`, `AdminContentAcquisitionService` | `RoyaltiesPage.jsx`, `ContentAcquisitionPage.jsx` | `finance.royalties.view`, `licensing.acquisition.view` | Needs Commercial Intelligence dashboard |
| `analytics.custom.dashboards` | M19 Custom Dashboards | Personal/dept dashboards, allowlisted widgets, saved filters, layouts | Not implemented | None | None | `analytics.*.view` | Needs `analytics_dashboard_views` CRUD + renderer |
| `analytics.metric.registry` | M20 Metric Definition Registry | Versioned metric catalog with formula, numerator/denominator, timezone, provenance | Backend foundation | `AdminAnalyticsService::definitions`, `ExecutiveAnalyticsService::metricDefinitions` | `ExecutiveBiPage.jsx` | `analytics.*.view` | Needs DB/shared `analytics_metric_definitions` & dedicated page |
| `analytics.targets.forecasting` | M21 Targets & Forecasting | Multi-domain targets, actual-vs-target, documented trend forecasts | Partially connected | `ExecutiveAnalyticsService::saveTarget`, `revenueForecast` | `ExecutiveBiPage.jsx` | `finance.budgets.manage`, `analytics.revenue.view` | Needs dedicated Targets & Forecasting page |
| `analytics.alerts.anomaly` | M22 Alerts & Anomaly Monitoring | Allowlisted threshold rules, cooldowns, deduplication, ack/resolve/incident | Partially connected | `AdminEnterpriseOpsService::saveAlertThreshold` | `PlatformConfigPage.jsx` | `operations.health.view`, `operations.incidents.manage` | Needs `analytics_alert_rules` / `analytics_alert_events` + Alerts UI |
| `analytics.reports.center` | M23 Reporting Center | On-demand & scheduled reports, CSV/Excel/JSON, formula-injection guard | Partially connected | `AdminAnalyticsOpsService`, `ScheduledAnalyticsReportRunner` | `AnalyticsDashboardPage.jsx` | `analytics.export` | Needs dedicated Reports Center UI & expanded report types |
| `analytics.event.ingestion` | M24 Analytics Event Ingestion | Standardized batch ingestion, deduplication, rate limits, session validation | Partially connected | `VisitorAnalyticsController` | `apps/web/src/lib/api.ts` | Public throttled / authenticated | Needs batch ingestion for content/playback/search/retention events |
| `analytics.data.processing` | M25 Data Processing & Storage | Incremental hourly/daily rollups, checkpoints, Redis caching, MySQL indexes | Backend foundation | `ScheduledAnalyticsReportRunner` | N/A | System / scheduler | Needs `analytics_aggregation_runs` + `analytics:rollup` command |
