# Enterprise OTT Demo Data & Business Simulation Guide

**Project:** NOOR Islamic Cinema (`ott-platform`)  
**Market & Locale:** Bangladesh · BDT (integer minor units in modern tables) · `Asia/Dhaka` business reporting / UTC storage · English & Bangla  
**Payment Gateway:** Synthetic **SSLCOMMERZ** sandbox fixtures only (no live gateway calls)

## 1. Environment & Safety Requirements

- Only runs in `local` or `testing` environments (`DemoContext::assertSafeEnvironment()`).
- Refuses to execute if the active database name contains `prod` or `live`.
- Requires `DEMO_SEED_PASSWORD` (`config('app.demo_seed_password')`) to be configured.
- Production bootstrap (`DatabaseSeeder` in non-local environments -> `ProductionAdminBootstrapSeeder`) is untouched.

## 2. Dataset Profiles

| Profile | Customers | Staff | Movies | Series / Seasons / Episodes | Videos | Live TV | Sessions | History |
| --- | ---: | ---: | ---: | --- | ---: | ---: | ---: | ---: |
| `small` | 100 | 15 | 20 | 5 / 10 / 60 | 20 | 3 | 1,000 | 30 days |
| `standard` | 2,500 | 45 | 150 | 30 / 75 / 600 | 100 | 15 | 60,000 | 365 days |
| `large` | 25,000 | 100 | 500 | 100 / 300 / 3,000 | 500 | 40 | 750,000 | 730 days |

## 3. Commands

```bash
# Dry-run & plan inspection
php artisan demo:seed --profile=small --seed=2026 --as-of=2026-12-09 --dry-run

# Seed small profile + run analytics rollup & alert evaluation + integrity validator
php artisan demo:seed --profile=small --seed=2026 --as-of=2026-12-09

# Verify relational, financial, chronological, and analytics invariants
php artisan demo:verify --dataset=noor-enterprise-demo-v1

# Preview or execute demo-only cleanup (never deletes non-demo records)
php artisan demo:cleanup --dataset=noor-enterprise-demo-v1 --preview
php artisan demo:cleanup --dataset=noor-enterprise-demo-v1 --force
```

## 4. Demo Login Accounts (`DEMO_SEED_PASSWORD`)

### Administrative Staff (Maker-Checker Separated)
- **Content Manager:** `demo.content.manager@example.test`
- **Editorial Reviewer:** `demo.content.reviewer@example.test`
- **Finance Maker:** `demo.finance.maker@example.test`
- **Finance Checker:** `demo.finance.checker@example.test`
- **Support Agent:** `demo.support.agent@example.test`
- **Security Lead:** `demo.security.lead@example.test`
- **Marketing Lead:** `demo.marketing.lead@example.test`
- **Operations Lead:** `demo.ops.lead@example.test`
- **Commercial Lead:** `demo.commercial.lead@example.test`
- **Media Operator:** `demo.media.operator@example.test`

### Customer Scenario Accounts
- **Active Paid Subscriber:** `demo.subscriber@example.test`
- **Active Family Multi-Profile:** `demo.family@example.test`
- **Trial-to-Paid Converted:** `demo.trial.converted@example.test`
- **Active Trial:** `demo.trial.active@example.test`
- **Early Prepaid Renewal:** `demo.renewed@example.test`
- **Expired / Churned:** `demo.churned@example.test`
- **Governed Complimentary (No Payment):** `demo.complimentary@example.test`
- **Refunded Subscription:** `demo.refunded@example.test`
- **PPV Buyer:** `demo.ppv@example.test`
- **Banned Account:** `demo.banned@example.test`

## 5. Architecture & Determinism

- All generated records are tracked in `demo_seed_ownership` (`dataset_id`, `table_name`, `record_id`, `scenario_key`), and each run is logged in `demo_seed_runs`.
- Deterministic UUIDs (`DemoContext::deterministicUuid`) and seeded Faker (`mt_srand($seed)`) guarantee idempotent re-execution with the same `--profile`, `--seed`, `--as-of`, and `--dataset`.
- Analytics aggregates are never fabricated directly; raw `analytics_events` are processed through `AnalyticsRollupService::runIncremental()`, and alert events are evaluated by `AnalyticsAlertService::evaluateAll()`.
