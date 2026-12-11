<?php

namespace App\Services\Analytics;

use App\Contracts\Repositories\EnterpriseAnalyticsRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AnalyticsMetricRegistryService
{
    public function __construct(
        private readonly EnterpriseAnalyticsRepositoryInterface $repository,
    ) {}

    public function listAll(): Collection
    {
        $existing = $this->repository->listMetricDefinitions();
        if ($existing->isEmpty()) {
            $this->syncCanonicalDefinitions();
            $existing = $this->repository->listMetricDefinitions();
        }

        return $existing;
    }

    public function syncCanonicalDefinitions(): void
    {
        $now = now('UTC');
        $effectiveDate = '2026-12-09';
        $defs = [
            ['qualified_view', 'Qualified View', 'content', 'Playback start with >= 30 seconds of active watch time (excluding buffering/paused intervals).', 'COUNT(sessions WHERE watched_seconds >= 30)', 'Qualified playback sessions', '1', 'views', 'analytics_events / analytics_content_daily', 'sum', 'analytics.content.view', 'measured', 'Short previews under 30s are excluded.'],
            ['unique_viewer', 'Unique Viewer', 'audience', 'Distinct pseudonymous viewer_key or authenticated user_id within the selected date window.', 'COUNT(DISTINCT viewer_key)', 'Distinct viewers', '1', 'viewers', 'analytics_daily_viewer_uniques', 'distinct_count', 'analytics.audience.view', 'measured', 'Salted archival pseudonymization preserves day-level uniqueness while cross-boundary windows mixing archived pseudonyms and active identities are marked non_comparable; account deletion uses irreversible per-erasure tokens.', 2],
            ['watch_time', 'Total Watch Hours', 'content', 'Active playback duration excluding paused, seek-skipped, and buffering intervals, proportionally split across exact Asia/Dhaka business days.', 'SUM(watched_seconds) / 3600', 'Active watched seconds', '3600', 'hours', 'analytics_content_daily', 'sum', 'analytics.content.view', 'measured', 'Daily customer sessions_count counts session starts (not duplicated across midnight). Depends on player heartbeat telemetry.', 2],
            ['completion_rate', 'Content Completion Rate', 'content', 'Percentage of playback starts for known-duration non-Live-TV content reaching at least 85% unique content-position coverage and emitting an explicit completion event.', 'completed_sessions / eligible_known_duration_playback_starts * 100', 'Completed eligible sessions', 'Eligible known-duration starts', '%', 'analytics_content_daily', 'ratio', 'analytics.content.view', 'measured', 'Version 2. Excludes unknown-duration assets until an authoritative duration or owner-approved type-specific policy exists; trailer/clip/movie/episode policy is not yet configured.', 2],
            ['audience_retention', 'Audience Retention Curve', 'retention', 'Percentage of starting viewers reaching each 1% or 10-second media bucket.', 'bucket.viewers_reached / max_start_viewers * 100', 'Viewers reaching bucket', 'Starting viewers', '%', 'analytics_content_retention', 'ratio', 'analytics.content.view', 'measured', 'Versioned by media_version when asset duration changes.'],
            ['playback_success_rate', 'Playback Success Rate', 'qoe', 'Percentage of playback requests that start without fatal startup error.', '(starts - fatal_startup_errors) / requests * 100', 'Successful starts', 'Playback requests', '%', 'playback_sessions / playback_diagnostic_events', 'ratio', 'analytics.playback.view', 'measured', 'Client-reported telemetry coverage applies.'],
            ['rebuffering_ratio', 'Rebuffering Ratio', 'qoe', 'Total buffering duration divided by total active playback plus buffering duration.', 'buffer_ms / (watched_ms + buffer_ms) * 100', 'Buffering duration (ms)', 'Total session duration (ms)', '%', 'analytics_events / playback_diagnostic_events', 'ratio', 'analytics.playback.view', 'measured', 'Unavailable if player does not emit buffer_ms.'],
            ['concurrent_viewer', 'Concurrent Viewer', 'streaming', 'Active unexpired playback_sessions leases with recent heartbeat.', 'COUNT(DISTINCT user_id WHERE expires_at > NOW() AND ended_at IS NULL)', 'Active session leases', '1', 'viewers', 'playback_sessions', 'point_in_time', 'analytics.playback.view', 'measured', 'Measures server-authorized active heartbeat leases.'],
            ['active_paid_subscriber', 'Active Paid Subscriber', 'subscriptions', 'Distinct customers with active non-trial, non-complimentary paid subscription at as_of.', 'COUNT(DISTINCT user_id)', 'Active paid subscribers', '1', 'subscribers', 'subscriptions', 'point_in_time', 'analytics.subscriptions.view', 'measured', 'Excludes governed complimentary grants and trials.'],
            ['renewal_rate', 'Prepaid Renewal Rate', 'subscriptions', 'Percentage of expired paid subscriptions in cohort that purchased a subsequent paid period.', 'renewed_count / expired_cohort_count * 100', 'Renewed customers', 'Expired paid cohort', '%', 'subscriptions / verified_payments', 'ratio', 'analytics.subscriptions.view', 'measured', 'Bangladesh prepaid model; no auto-recurring card assumption.'],
            ['subscriber_churn', 'Subscriber Churn Rate', 'subscriptions', 'Percentage of expired paid cohort not renewed within grace window.', 'churned_count / expired_cohort_count * 100', 'Unrenewed expired customers', 'Expired paid cohort', '%', 'subscriptions', 'ratio', 'analytics.subscriptions.view', 'measured', 'Immature cohorts marked incomplete.'],
            ['revenue_churn', 'Revenue Churn Rate', 'subscriptions', 'Percentage of prior-period subscription BDT lost from non-renewals and confirmed refunds.', 'lost_mrr_minor / prior_period_minor * 100', 'Lost subscription BDT (minor)', 'Prior period subscription BDT (minor)', '%', 'verified_payments / refund_requests', 'ratio', 'analytics.revenue.view', 'measured', 'Computed in integer minor BDT units.'],
            ['arpu', 'Average Revenue Per Paying User (ARPU)', 'subscriptions', 'Net collected subscription BDT divided by distinct paying subscribers in period.', 'net_subscription_minor / paying_subscribers', 'Net subscription BDT (minor)', 'Distinct paying subscribers', 'BDT', 'verified_payments', 'ratio', 'analytics.revenue.view', 'measured', 'Excludes complimentary zero-payment grants.'],
            ['cac', 'Customer Acquisition Cost (CAC)', 'executive', 'Paid marketing expense claims divided by first-time paid subscribers in period.', 'marketing_paid_spend_minor / new_paid_subscribers', 'Paid marketing spend (BDT minor)', 'First-time paid subscribers', 'BDT', 'finance_expense_claims / verified_payments', 'ratio', 'analytics.revenue.view', 'estimated', 'Unavailable when marketing spend or new paid subscribers is zero.'],
            ['clv', 'Estimated Customer Lifetime Value (CLV)', 'executive', 'Historical average net subscription revenue per distinct paid subscriber.', 'total_net_subscription_minor / total_paid_subscribers', 'Total net subscription BDT (minor)', 'Distinct paid subscribers', 'BDT', 'verified_payments / refund_requests', 'ratio', 'analytics.revenue.view', 'estimated', 'Labeled insufficient_cohort_horizon when 0 paid subscribers exist.'],
            ['content_profitability', 'Content Contribution Profit', 'profitability', 'Direct + policy-allocated content revenue minus royalties and allocated content costs.', 'eligible_revenue_minor - (royalty_cost_minor + allocated_costs_minor)', 'Content revenue minus costs', '1', 'BDT', 'verified_payments / royalty_statements / analytics_content_cost_allocations', 'sum', 'analytics.revenue.view', 'attributed', 'Missing costs are flagged incomplete rather than assumed zero.'],
            ['content_roi', 'Content Return on Investment (ROI)', 'profitability', 'Contribution profit divided by total recorded content costs.', 'contribution_profit_minor / total_cost_minor * 100', 'Contribution profit (minor)', 'Total recorded cost (minor)', '%', 'royalty_statements / analytics_content_cost_allocations', 'ratio', 'analytics.revenue.view', 'attributed', 'Unavailable when total recorded cost is zero.'],
            ['advertising_cpm', 'Advertising Effective CPM', 'advertising', 'Paid/invoiced advertising revenue per 1,000 server-verified impressions.', '(invoiced_minor / verified_impressions) * 1000', 'Invoiced BDT (minor) * 1000', 'Verified impressions', 'BDT', 'ad_invoices / ad_delivery_events', 'ratio', 'advertising.campaigns.view', 'measured', 'Uses only server-verified, consent-checked impressions.'],
            ['advertising_ctr', 'Advertising Click-Through Rate (CTR)', 'advertising', 'Verified clicks divided by verified impressions.', 'verified_clicks / verified_impressions * 100', 'Verified clicks', 'Verified impressions', '%', 'ad_delivery_events', 'ratio', 'advertising.campaigns.view', 'measured', 'Excludes unverified client events.'],
            ['net_collected_revenue', 'Net Collected Revenue', 'revenue', 'Fulfilled SSLCOMMERZ/historical verified_payments minus succeeded refund_requests.', 'SUM(verified_payments.amount_minor) - SUM(refund_requests.amount_minor)', 'Gross fulfilled minor', 'Confirmed refunds minor', 'BDT', 'verified_payments / refund_requests', 'sum', 'analytics.revenue.view', 'measured', 'Cash-basis collection; distinct from settled and recognized revenue.'],
            ['recognized_revenue', 'Recognized Revenue', 'revenue', 'Posted GL revenue entries (accounts 4000/4100/4200) in finance_gl_entries.', 'SUM(credit_minor - debit_minor) WHERE account_code IN (4000,4100,4200)', 'GL revenue credits minus debits', '1', 'BDT', 'finance_gl_entries', 'sum', 'finance.accounting.view', 'measured', 'Requires accounting postings / period deferral schedule.'],
            ['settled_revenue', 'Settled Revenue (SSLCOMMERZ)', 'revenue', 'Net settlement proceeds posted from reconciled finance_settlement_batches.', 'SUM(total_net_minor)', 'Settled net minor', '1', 'BDT', 'finance_settlement_batches', 'sum', 'finance.accounting.view', 'measured', 'Requires imported SSLCOMMERZ merchant settlement evidence.'],
        ];

        $rows = array_map(static fn (array $d): array => [
            'id' => (string) Str::uuid7(),
            'metric_key' => $d[0],
            'display_name' => $d[1],
            'module' => $d[2],
            'definition' => $d[3],
            'formula' => $d[4],
            'numerator' => $d[5],
            'denominator' => $d[6],
            'unit' => $d[7],
            'data_source' => $d[8],
            'aggregation_method' => $d[9],
            'timezone_semantics' => 'UTC stored / Asia/Dhaka reporting',
            'min_sample_size' => 1,
            'freshness_sla_minutes' => 60,
            'permission_name' => $d[10],
            'classification' => $d[11],
            'version' => (int) ($d[13] ?? 1),
            'effective_date' => $effectiveDate,
            'limitations' => $d[12],
            'created_at' => $now,
            'updated_at' => $now,
        ], $defs);

        $this->repository->upsertMetricDefinitions($rows);
    }
}
