# Admin Graph View Coverage Registry

Last updated: 2026-12-09 (`feat/admin-management-completion`)

This registry tracks visible, API-backed ApexCharts visualizations integrated directly into the Next.js administration portal (`apps/admin`).

## 1. Main Command Center & Analytics Intelligence Pages

| Page Route | Graphs Integrated | API Endpoint(s) | Chart Component(s) | Required Permission(s) | Status |
| --- | --- | --- | --- | --- | --- |
| `/dashboard/` | Executive KPI cards with sparklines & deltas; Revenue by Purchase Type (BDT); Collections vs Refunds vs Settled Net; Daily Qualified Views & Watch Hours; Daily Active Viewers (DAU); Daily Subscription Starts; Top Performing Content; Device Class Distribution; Playback QoE Diagnostics; Media Worker Jobs | `/api/admin/dashboard`, `/api/admin/analytics/hub/{revenue,content,subscribers,audience,streaming}`, `/api/admin/executive/overview` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `admin.dashboard.view` + domain analytics permissions | Implemented (ESLint clean; HTTP 200 verified) |
| `/dashboard/analytics/executive/` | Revenue Distinction & Cash Position (BDT); Subscriber Lifecycle Mix; Subscription Cohort Retention; Content Profitability Breakdown (BDT) | `/api/admin/executive/overview` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.revenue.view` or `admin.dashboard.view` | Implemented (ESLint clean; API query verified) |
| `/dashboard/analytics/revenue/` | Gross Collections by Purchase Type (BDT); Net Cash, Refunds & Settled Revenue Trend (BDT); Revenue by Subscription Plan (BDT); Payment Fulfillment Status (BDT); Approved & Paid Expenses by Category (BDT); Open AP / AR Aging (BDT) | `/api/admin/analytics/hub/revenue` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.revenue.view` | Implemented (ESLint clean; API query verified) |
| `/dashboard/analytics/subscribers/` | Daily Subscription Starts (Paid vs Governed vs Trial); Active Subscription Plan Distribution; Monthly Subscription ARPU Trend (BDT); Subscription Status Breakdown | `/api/admin/analytics/hub/subscribers` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.subscriptions.view` | Implemented (ESLint clean; API query verified) |
| `/dashboard/analytics/content/` | Daily Qualified Views & Watch Hours; Content Leaderboard; Retention Curve & Comparison; Series Episode Progression; URL-driven `?content_type=&content_id=` pre-selection | `/api/admin/analytics/hub/content`, `/retention`, `/series/{id}/progression`, `/profitability` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.content.view` | Implemented (ESLint clean; API query verified) |
| `/dashboard/analytics/audience/` | Daily Active Viewers (DAU); Device Class Distribution; Regional Audience (Bangladesh Divisions & Countries); Top Search Queries vs Zero-Result Demand; Browser Distribution; App Version Distribution; Bangladesh Weekday × Hour Heatmap | `/api/admin/analytics/hub/audience` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.audience.view` | Implemented (ESLint clean; API query verified) |
| `/dashboard/analytics/streaming/` | Playback Sessions History by Content Type; Playback Diagnostic Error Trend; Playback Diagnostic QoE Events; Media Worker Jobs; Video Resolution Mix; Live TV Channel Status; Active Sessions by Content Type | `/api/admin/analytics/hub/streaming` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.playback.view` or `operations.health.view` | Implemented (ESLint clean; API query verified) |
| `/dashboard/analytics/commercial/` | Royalty Obligations by Period (BDT); Ad Campaign Budgets (BDT); Content Acquisition Pipeline; Ad Delivery Events (Consent-Verified vs Unverified) | `/api/admin/analytics/hub/commercial` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `finance.royalties.view` or `advertising.campaigns.view` | Implemented (ESLint clean; fixed `content_rights_contracts` & `commercial_partners` column queries) |
| `/dashboard/analytics/custom-dashboards/` | Multi-widget responsive 12-column Grid builder (KPI, Area, Line, Bar) with `sm`/`md`/`lg` sizing, duplication, and canonical metric resolution | `/api/admin/analytics/hub/custom-dashboards`, `/metric-widget` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.*` | Implemented (ESLint clean) |

## 2. Embedded Management Section Graph Panels (`SectionAnalyticsSummary`)

| Section Route | Domain | Embedded Graphs |
| --- | --- | --- |
| `/dashboard/catalog/` | `catalog` | Daily Qualified Views + Top Titles by Views + per-row `Analytics` links on movies, series, and episodes |
| `/dashboard/media/` | `media` | Media Processing Jobs + Playback Diagnostic QoE Events |
| `/dashboard/live-tv/` | `livetv` | Live TV Channel Status + Playback Diagnostic QoE Events |
| `/dashboard/customers/` | `customers` | Daily Active Viewers (DAU) + Device Distribution |
| `/dashboard/subscriptions/` | `subscriptions` | Daily Subscription Starts + Active Plan Distribution |
| `/dashboard/ppv/` | `ppv` | BDT Collections by Purchase Type + Approved & Paid Expenses |
| `/dashboard/finance/` & `/dashboard/finance/accounting/` | `finance` | BDT Collections by Purchase Type + Approved & Paid Expenses |
| `/dashboard/finance/expenses/` | `expenses` | BDT Collections by Purchase Type + Approved & Paid Expenses |
| `/dashboard/finance/royalties/` | `royalties` | Royalty Net Payable by Period + Ad Campaign Budgets |
| `/dashboard/advertising/` | `advertising` | Royalty Net Payable by Period + Ad Campaign Budgets |
| `/dashboard/operations/` | `operations` | Media Processing Jobs + Playback Diagnostic QoE Events |

## 3. Verification Notes
- **Verified**: `php -l` on `EnterpriseAnalyticsHubService.php`; live `tinker` execution of `revenueIntelligence`, `subscriptionIntelligence`, `audienceIntelligence`, `streamingAndInfraIntelligence`, and `commercialAndAdvertisingIntelligence` against `swann`; ESLint zero errors on `dashboard-view.jsx`, `AnalyticsWidgets.jsx`, `SectionAnalyticsSummary.jsx`, and all 8 analytics pages.
- **Browser / Runtime**: Interactive Chrome DevTools verification could not run because Chrome remote debugging (`DevToolsActivePort`) was unavailable on the host; HTTP route compilation check (`task-4824`) verified `/dashboard/` HTTP 200 and remaining routes compiling on demand.
