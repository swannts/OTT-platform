# Relational Demo Data Coverage Registry

**Dataset ID:** `noor-enterprise-demo-v1`  
**Orchestrator:** `Database\Seeders\Demo\EnterpriseDemoDataSeeder` (`php artisan demo:seed`)  
**Validator:** `Database\Seeders\Demo\DemoIntegrityValidator` (`php artisan demo:verify`)  
**Cleanup:** `App\Console\Commands\DemoCleanupCommand` (`php artisan demo:cleanup`)

## Domain & Admin Page Coverage Matrix

| Domain | Admin / Web Route | Seeder Class | Tables Populated | Key Relational Invariants |
| --- | --- | --- | --- | --- |
| Reference & Localization | `/dashboard/settings`, `/dashboard/analytics/metric-definitions` | `DemoReferenceDataSeeder` | `finance_gl_accounts`, `finance_tax_rules`, `media_transcode_profiles`, `planlimitation`, `genres`, `cast_crew`, `analytics_metric_definitions` | Bilingual `name`/`name_bn`; 22 canonical metric definitions |
| Organization & RBAC | `/dashboard/rbac`, `/dashboard/security` | `DemoOrganizationSeeder` | `admin_departments`, `users`, `admin_department_staff`, `admin_temporary_permissions`, `admin_approval_delegations`, `admin_access_review_campaigns`, `admin_access_review_campaign_items` | 12 departments; maker-checker staff pairs; active/expired/revoked grants |
| Catalog, Media & Editorial | `/dashboard/catalog`, `/dashboard/media`, `/dashboard/approvals` | `DemoCatalogAndMediaSeeder` | `media_assets`, `media_processing_jobs`, `entertainments`, `seasons`, `episodes`, `videos`, `admin_content_review_submissions` | Sequential episodes match `season.entertainment_id`; published titles link `ready` assets; `submitted_by != reviewed_by` |
| Commercial & Rights | `/dashboard/commercial`, `/dashboard/royalties` | `DemoCommercialAndRightsSeeder` | `content_acquisition_licensors`, `content_rights_contracts`, `content_license_windows`, `content_license_territories`, `royalty_rules` | Active/expiring/expired BD windows; fixed/percentage/MG royalty rules |
| Customers & Subscriptions | `/dashboard/customers`, `/dashboard/subscriptions` | `DemoCustomerAndSubscriptionSeeder` | `plan`, `planlimitation_mapping`, `users`, `user_multi_profiles`, `marketing_consents`, `subscriptions`, `governed_entitlement_periods` | Paid vs trial vs governed complimentary (`is_manual=1`, zero payment) |
| SSLCOMMERZ Payments & PPV | `/dashboard/finance`, `/dashboard/analytics/revenue` | `DemoPaymentAndPpvSeeder` | `verified_payments`, `payment_provider_events`, `pay_per_views`, `refund_requests`, `finance_settlement_batches`, `finance_settlement_lines` | `gateway='sslcommerz'`; subscription `purchase_id = plan.id`; `requested_by != reviewed_by` |
| Playback & Analytics | `/dashboard/analytics/*` | `DemoPlaybackAndAnalyticsSeeder` | `playback_sessions`, `analytics_events`, `reviews`, `analytics_content_daily`, `analytics_content_retention`, `analytics_content_retention_daily`, `analytics_session_rollups` | Monotonic `sequence_number`; cross-midnight Dhaka; rolled up via `AnalyticsRollupService` |
| Live TV, Ads, Marketing & Support | `/dashboard/livetv`, `/dashboard/advertising`, `/dashboard/marketing`, `/dashboard/support` | `DemoLiveTvAdMarketingSupportSeeder` | `live_tv_category`, `live_tv_channel`, `live_tv_stream_content_mapping`, `live_tv_program_schedules`, `ad_agencies`, `ad_advertisers`, `ad_display_campaigns`, `ad_delivery_tokens`, `ad_delivery_events`, `ad_invoices`, `coupons`, `subscription_coupon_reservations`, `support_tickets` | Unique invoice allocation (`ad_invoice_id`); support tickets tied to real errors/refunds |
| Finance GL, Royalties & Alerts | `/dashboard/finance/accounting`, `/dashboard/analytics/alerts` | `DemoFinanceGovernanceOpsSeeder` | `finance_periods`, `finance_gl_entries`, `analytics_attribution_policies`, `royalty_statements`, `analytics_content_cost_allocations`, `executive_business_targets`, `analytics_dashboard_views`, `analytics_alert_rules`, `security_cases` | `SUM(debit_minor) == SUM(credit_minor)`; incomplete-cost titles preserved; alerts evaluated via `AnalyticsAlertService` |
