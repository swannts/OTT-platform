# Admin Graph View Coverage Registry

Last updated: 2026-12-11 (`feat/admin-management-completion`)

This registry tracks visible, API-backed ApexCharts visualizations integrated directly into the Next.js administration portal (`apps/admin`).

## 1. Main Command Center & Analytics Intelligence Pages

| Page Route | Graphs Integrated | API Endpoint(s) | Chart Component(s) | Required Permission(s) | Status |
| --- | --- | --- | --- | --- | --- |
| `/dashboard/` | Permission-gated Executive KPIs (`gross_growth_pct`, `net_growth_pct`, `recognized_revenue_minor`, `paid_expenses_minor`, `total_concurrent_viewers`, `total_watch_seconds`/`watch_seconds`); Daily/Weekly/Monthly granularity; Revenue by Purchase Type; Collections vs Refunds vs Settled Net; Qualified Views & Watch Hours; DAU; Subscription Starts; Top Content; Device Distribution; Playback QoE Diagnostics; Media Worker & Ads Donut | `/api/admin/dashboard`, `/api/admin/analytics/hub/{revenue,content,subscribers,audience,streaming}`, `/api/admin/executive/overview` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `admin.dashboard.view` + per-domain `PERMISSIONS.*` checks | Implemented (ESLint clean; API contract normalized) |
| `/dashboard/analytics/executive/` | Revenue Distinction & Cash Position (BDT); Subscriber Lifecycle Mix; Month-by-Month Cohort Retention Matrix Heatmap & Table; Content Profitability Breakdown (BDT); Revenue Forecast; Business Targets | `/api/admin/executive/overview` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.revenue.view` or `admin.dashboard.view` | Implemented (ESLint clean; Cohort matrix verified) |
| `/dashboard/analytics/revenue/` | Gross/Net/Settled/Recognized (GL) & Paid vs Unpaid Expenses KPIs (Asia/Dhaka default); Gross Collections by Purchase Type (BDT); Net Cash, Refunds & Settled Revenue Trend; Revenue by Plan; Payment Fulfillment Status; Expenses by Category; Open AP / AR Aging; Separate non-BDT table | `/api/admin/analytics/hub/revenue` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.revenue.view` | Implemented (ESLint clean) |
| `/dashboard/analytics/subscribers/` | Renewal & Churn Rate KPI; Refund-Adjusted ARPU KPI & Trend; Monthly Subscriber Cohort Retention Matrix Heatmap & Immature-Month Table; Daily Subscription Starts; Active Plan Distribution; Status Breakdown | `/api/admin/analytics/hub/subscribers` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.subscriptions.view` | Implemented (ESLint clean; PHPUnit cohort test passed) |
| `/dashboard/analytics/content/` | Daily Qualified Views & Watch Hours (`total_watch_seconds`/`watch_seconds`); Content Leaderboard; Retention Curve & Comparison; Series Episode Progression; URL-driven `?content_type=&content_id=` pre-selection | `/api/admin/analytics/hub/content`, `/retention`, `/series/{id}/progression`, `/profitability` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.content.view` | Implemented (ESLint clean; PHPUnit parity test passed) |
| `/dashboard/analytics/audience/` | Daily Active Viewers (DAU); Device Class Distribution; Regional Audience (`<5` small-cohort suppressed); Top Search Queries vs Zero-Result Demand; Browser Distribution; App Version Distribution; Bangladesh Weekday × Hour `distinct_viewers` Heatmap | `/api/admin/analytics/hub/audience` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.audience.view` | Implemented (ESLint clean) |
| `/dashboard/analytics/streaming/` | Concurrent Playback Activity (True Interval Overlap: `peak_sessions`, `avg_sessions`, `concurrent_viewers`, `livetv_viewers`) separate from Hourly Session Starts; Confirmed Active vs Authorized Leases; Matched-Session Startup Success vs Mid-Stream Failures; Startup Latency p95; Content QoE Table; Device Concurrency; Error Trend & Resolution Mix | `/api/admin/analytics/hub/streaming` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.playback.view` or `operations.health.view` | Implemented (ESLint clean; PHPUnit matched-session test passed) |
| `/dashboard/analytics/commercial/` | Currency-safe Royalty Net Payable (`currency` column + formatter) & Partner Commission Terms; Ad Invoices Billed (BDT); Acquisition Pipeline; Ad Delivery Events; Expiring Rights Contracts | `/api/admin/analytics/hub/commercial` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `finance.royalties.view` or `advertising.campaigns.view` | Implemented (ESLint clean; Asia/Dhaka defaults) |
| `/dashboard/analytics/custom-dashboards/` | Multi-widget responsive 12-column Grid builder with Edit (`PUT`), Duplicate, Widget Reorder (`↑`/`↓`) & Width (`sm`/`md`/`lg`), Saved Filters, CSV Export, Chart-type Compatibility Filtering (`supported_charts`), and Canonical Metric Query Resolution | `/api/admin/analytics/hub/custom-dashboards`, `/custom-dashboards/{id}`, `/metric-widget` | `AnalyticsKpiCard`, `AnalyticsSeriesChart` | `analytics.*` | Implemented (ESLint clean) |

## 2. Embedded Management Section Graph Panels (`SectionAnalyticsSummary` via `/api/admin/analytics/hub/domain-summary`)

| Section Route | Domain | Embedded Graphs & KPIs |
| --- | --- | --- |
| `/dashboard/catalog/` | `catalog` | Published counts + Daily Qualified Views + Top Titles + `EntityAnalyticsDrawer` (`movie`, `tvshow`, `season`, `episode`) |
| `/dashboard/videos/` | `catalog` | `EntityAnalyticsDrawer` (`video`) per row |
| `/dashboard/media/` | `media` | Concurrent viewers/ops KPIs + Media Processing Jobs + Playback Diagnostic QoE Events |
| `/dashboard/live-tv/` | `livetv` | Live TV Channel Status + QoE Events + `EntityAnalyticsDrawer` (`livetv`) per channel |
| `/dashboard/customers/` | `customers` | DAU + Device Distribution + `EntityAnalyticsDrawer` (`customer`, `analytics_customer_daily` Asia/Dhaka daily watch-time split) per account |
| `/dashboard/subscriptions/` | `subscriptions` | Daily Subscription Starts + Active Plan Distribution + `EntityAnalyticsDrawer` (`plan`) per plan |
| `/dashboard/ppv/` | `ppv` | Daily PPV Revenue (BDT) + Rental Lifecycle Distribution |
| `/dashboard/finance/` | `finance` | Collections vs Refunds + Settled Proceeds Trend (BDT) |
| `/dashboard/finance/accounting/` | `accounting` | Posted GL Debits/Credits by Date + Open/Locked Periods + GL Volume by Source Type |
| `/dashboard/finance/expenses/` & `/dashboard/finance/budgets/` | `expenses` | Expense Claims by Category (Paid vs Unpaid) + Expense Status Mix |
| `/dashboard/finance/royalties/` | `royalties` | Royalty Net Payable by Period + `EntityAnalyticsDrawer` (`partner`) per statement |
| `/dashboard/advertising/` & `/dashboard/advertising/commercials/` | `advertising` | Ad Campaign Budgets + `EntityAnalyticsDrawer` (`advertiser`, `advertising_campaign` w/ `period_scope`) |
| `/dashboard/content/acquisition/` | `acquisition` | Acquisition Pipeline Stages + `EntityAnalyticsDrawer` (`licensor`) |
| `/dashboard/marketing/` | `marketing` | Marketing Campaign Delivery & Coupon Redemptions + `EntityAnalyticsDrawer` (`marketing_campaign` w/ delivery/conversion funnel) |
| `/dashboard/support/` | `support` | Ticket Volume by Status & Priority + SLA Breaches |
| `/dashboard/governance/security/` | `security` | Security Cases by Status + Privileged Grants Summary |
| `/dashboard/approvals/` | `approvals` | Pending Approval Queues + Content Submission Decisions |
| `/dashboard/tasks/` | `tasks` | Tasks by Priority + Tasks by Status + Overdue Active Tasks |
| `/dashboard/partners/` | `partners` | Partners by Type & Onboarding Status + `EntityAnalyticsDrawer` (`partner`) |
| `/dashboard/operations/` | `operations` | Media Processing Jobs + Playback Diagnostic QoE Events |

## 3. Verification Notes
- **Verified**: `php -l` on all backend analytics PHP files; `php artisan route:list --path=api/admin/analytics/hub`; `php artisan analytics:prune-events --preview`; `vendor/bin/phpunit tests/Feature/AnalyticsFinalIntegrityTest.php tests/Feature/AnalyticsOperationsTest.php tests/Feature/AdminExecutiveDashboardTest.php tests/Unit/EnterpriseDemoSeederTest.php` (**24 / 24 tests**, 173 assertions passing, 1 PHPUnit deprecation); `POST /api/v3/analytics/anonymous-identity` HTTP 201 (`anon_v2.`); ESLint on `AnalyticsWidgets.jsx`, `SectionAnalyticsSummary.jsx`, `EntityAnalyticsDrawer.jsx`, `StreamingIntelligencePage.jsx`, `AudienceIntelligencePage.jsx`, `MarketingOperationsPage.jsx`, `AdvertisingCommercialsPage.jsx`, and all BI pages (0 errors).
- **Pre-existing Lint / UI / Browser Notes**: 9 legacy `react-hooks/set-state-in-effect` ESLint errors exist on untouched `useEffect` lines in older management pages (`CustomerManagementPage`, `BudgetsPage`, `AdminTasksPage`, etc.); interactive headless Chrome DevTools verification could not connect (`DevToolsActivePort` missing on host, although `/usr/bin/chromium` exists).
