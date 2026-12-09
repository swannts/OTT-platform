<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Services\Analytics\AnalyticsAlertService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DemoFinanceGovernanceOpsSeeder
{
    public function run(DemoContext $ctx, bool $skipAnalytics = false): void
    {
        $now = $ctx->asOfUtc;
        $period = $ctx->asOfDhaka->format('Y-m');
        $prevPeriod = $ctx->asOfDhaka->copy()->subMonth()->format('Y-m');

        $admin = $ctx->entities['admin'];
        $financeMaker = $ctx->entities['staff']['finance_maker'];
        $financeChecker = $ctx->entities['staff']['finance_checker'];
        $commercialLead = $ctx->entities['staff']['commercial_lead'];
        $opsLead = $ctx->entities['staff']['ops_lead'];
        $securityLead = $ctx->entities['staff']['security_lead'];
        $depts = $ctx->entities['departments'] ?? [];

        // 1. Accounting Periods (prior month locked, current month open)
        DB::table('finance_periods')->updateOrInsert(
            ['period' => $prevPeriod],
            [
                'id' => DB::table('finance_periods')->where('period', $prevPeriod)->value('id') ?? $ctx->deterministicUuid("period:{$prevPeriod}"),
                'status' => 'locked',
                'closed_by' => $financeMaker->getKey(),
                'closed_at' => $ctx->asOfDhaka->copy()->startOfMonth()->utc()->toDateTimeString(),
                'locked_by' => $financeChecker->getKey(),
                'locked_at' => $ctx->asOfDhaka->copy()->startOfMonth()->addHour()->utc()->toDateTimeString(),
                'notes' => 'Prior month closed & locked.',
                'created_at' => $now->copy()->subDays(35)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );
        DB::table('finance_periods')->updateOrInsert(
            ['period' => $period],
            [
                'id' => DB::table('finance_periods')->where('period', $period)->value('id') ?? $ctx->deterministicUuid("period:{$period}"),
                'status' => 'open',
                'notes' => 'Current active reporting period.',
                'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );

        // 2. Balanced GL Journal Entries derived from actual seeded Verified Payments & Refunds
        $payments = $ctx->entities['verified_payments'] ?? [];
        $subGross = 0;
        $ppvGross = 0;
        foreach ($payments as $p) {
            if ($p['purchase_type'] === 'subscription') {
                $subGross += (int) $p['amount_minor'];
            } else {
                $ppvGross += (int) $p['amount_minor'];
            }
        }
        $refundTotal = array_sum(array_column($ctx->entities['refunds'] ?? [], 'amount_minor'));
        $entryDate = $ctx->asOfDhaka->toDateString();

        $postBalancedPair = function (string $key, string $debitAcc, string $creditAcc, int $amountMinor, string $sourceType, string $desc) use ($ctx, $period, $entryDate, $financeMaker, $now): void {
            if ($amountMinor <= 0) {
                return;
            }
            $drId = $ctx->deterministicUuid("gl:{$key}:dr");
            $crId = $ctx->deterministicUuid("gl:{$key}:cr");
            DB::table('finance_gl_entries')->updateOrInsert(
                ['id' => $drId],
                [
                    'period' => $period,
                    'entry_date' => $entryDate,
                    'account_code' => $debitAcc,
                    'debit_minor' => $amountMinor,
                    'credit_minor' => 0,
                    'currency' => 'BDT',
                    'source_type' => $sourceType,
                    'source_id' => $key,
                    'description' => $desc,
                    'created_by' => $financeMaker->getKey(),
                    'created_at' => $now->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            DB::table('finance_gl_entries')->updateOrInsert(
                ['id' => $crId],
                [
                    'period' => $period,
                    'entry_date' => $entryDate,
                    'account_code' => $creditAcc,
                    'debit_minor' => 0,
                    'credit_minor' => $amountMinor,
                    'currency' => 'BDT',
                    'source_type' => $sourceType,
                    'source_id' => $key,
                    'description' => $desc,
                    'created_by' => $financeMaker->getKey(),
                    'created_at' => $now->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('finance_gl_entries', $drId, 'finance_gl');
            $ctx->track('finance_gl_entries', $crId, 'finance_gl');
        };

        $postBalancedPair("sub-rev-{$ctx->datasetId}-{$period}", '1000', '4000', $subGross, 'demo_subscription_rollup', 'Subscription collections (SSLCOMMERZ fixture)');
        $postBalancedPair("ppv-rev-{$ctx->datasetId}-{$period}", '1000', '4100', $ppvGross, 'demo_ppv_rollup', 'PPV rental collections (SSLCOMMERZ fixture)');
        $postBalancedPair("refunds-{$ctx->datasetId}-{$period}", '4000', '1000', $refundTotal, 'demo_refund_rollup', 'Executed customer refunds');

        // 3. Approved Attribution Policy (maker != approver)
        $polId = DB::table('analytics_attribution_policies')->where('policy_key', 'subscription_default')->value('id')
            ?: $ctx->deterministicUuid('attr-policy:subscription_default');
        DB::table('analytics_attribution_policies')->updateOrInsert(
            ['policy_key' => 'subscription_default'],
            [
                'id' => $polId,
                'method' => 'qualified_watch_time',
                'is_active' => 1,
                'config' => json_encode(['demo_approved' => true]),
                'version' => 1,
                'updated_by' => $commercialLead->getKey(),
                'approved_by' => $financeChecker->getKey(),
                'approved_at' => $now->copy()->subDays(10)->toDateTimeString(),
                'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );

        // 4. Royalty Statements & Content Cost Allocations (Profitable, Loss-Making, and Incomplete-Cost Titles)
        $rules = $ctx->entities['royalty_rules'] ?? [];
        foreach ($rules as $idx => $rule) {
            $movie = $rule['movie'];
            $eligibleMinor = $movie['is_ppv'] ? 149000 : 250000;
            $calcMinor = match ($rule['model']) {
                'fixed_fee' => 5000000,
                'minimum_guarantee' => max(3000000, (int) round($eligibleMinor * 0.25)),
                default => (int) round($eligibleMinor * 0.25),
            };
            $stmtId = $ctx->deterministicUuid("royalty-stmt:{$rule['id']}:{$period}");
            $status = $idx < 4 ? 'settled' : ($idx < 8 ? 'approved' : 'draft');

            DB::table('royalty_statements')->updateOrInsert(
                ['id' => $stmtId],
                [
                    'partner_id' => $rule['partner_id'],
                    'rule_id' => $rule['id'],
                    'rule_version' => 1,
                    'content_scope_key' => "movie:{$movie['id']}",
                    'period' => $period,
                    'currency' => 'BDT',
                    'eligible_revenue_minor' => $eligibleMinor,
                    'deductions_minor' => 0,
                    'calculated_royalty_minor' => $calcMinor,
                    'adjustments_minor' => 0,
                    'net_payable_minor' => $calcMinor,
                    'calculation_inputs' => json_encode(['movie_id' => $movie['id'], 'model' => $rule['model']]),
                    'inputs_hash' => hash('sha256', "{$stmtId}:{$eligibleMinor}:{$calcMinor}"),
                    'status' => $status,
                    'generated_by' => $financeMaker->getKey(),
                    'approved_by' => $status !== 'draft' ? $financeChecker->getKey() : null,
                    'approved_at' => $status !== 'draft' ? $now->copy()->subDays(2)->toDateTimeString() : null,
                    'settled_at' => $status === 'settled' ? $now->copy()->subDay()->toDateTimeString() : null,
                    'settlement_reference' => $status === 'settled' ? "ROY-STL-{$idx}" : null,
                    'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('royalty_statements', $stmtId, 'royalty');

            // Leave idx >= 8 without cost allocations so incomplete_costs is demonstrably preserved
            if ($idx < 8) {
                $costId = $ctx->deterministicUuid("cost:{$movie['id']}:{$period}");
                $costMinor = ($idx % 3 === 1) ? 9500000 : 120000; // loss-making vs profitable
                DB::table('analytics_content_cost_allocations')->updateOrInsert(
                    ['id' => $costId],
                    [
                        'period' => $period,
                        'content_type' => 'movie',
                        'content_id' => $movie['id'],
                        'cost_category' => $idx % 2 === 0 ? 'licensing' : 'cdn_delivery',
                        'amount_minor' => $costMinor,
                        'currency' => 'BDT',
                        'source_ref' => "DEMO-COST-{$idx}",
                        'notes' => 'Synthetic content cost allocation.',
                        'created_by' => $financeMaker->getKey(),
                        'created_at' => $now->copy()->subDays(3)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
                $ctx->track('analytics_content_cost_allocations', $costId, 'profitability');
            }
        }

        // 5. Business Targets, Custom Dashboards, Alert Rules, Incidents & Tasks
        $targets = [
            ['revenue_net_bdt', 'finance', max(100000, $subGross + $ppvGross + 500000)],
            ['active_paid_subscribers', 'marketing', max(20, count($ctx->entities['subscriptions'] ?? []))],
            ['watch_hours', 'content', 100],
        ];
        foreach ($targets as [$mKey, $dept, $tVal]) {
            $tId = $ctx->deterministicUuid("target:{$period}:{$mKey}");
            DB::table('executive_business_targets')->updateOrInsert(
                ['id' => $tId],
                [
                    'period' => $period,
                    'department' => $dept,
                    'metric_key' => $mKey,
                    'target_value' => $tVal,
                    'currency' => str_contains($mKey, 'bdt') ? 'BDT' : 'COUNT',
                    'created_by' => $admin->getKey(),
                    'created_at' => $now->copy()->subDays(10)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        }

        // Custom Dashboards (personal + department)
        $dashId = $ctx->deterministicUuid('custom-dash:exec-default');
        DB::table('analytics_dashboard_views')->updateOrInsert(
            ['id' => $dashId],
            [
                'name' => 'Bangladesh Executive Pulse (Demo)',
                'scope' => 'personal',
                'owner_id' => $admin->getKey(),
                'widgets' => json_encode([
                    ['metric_key' => 'net_collected_revenue', 'chart_type' => 'area', 'size' => 'md'],
                    ['metric_key' => 'unique_viewer', 'chart_type' => 'kpi', 'size' => 'sm'],
                    ['metric_key' => 'watch_time', 'chart_type' => 'bar', 'size' => 'md'],
                ]),
                'is_default' => 1,
                'created_at' => $now->copy()->subDays(5)->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]
        );
        $ctx->track('analytics_dashboard_views', $dashId, 'analytics');

        // Alert Rules (Playback Error Rate, Queue Backlog, Stale Analytics)
        $alertRules = [
            ['High Playback Error Rate (Demo)', 'playback_error_rate_pct', '>=', 5, 15, 'warning', $depts['streaming'] ?? null],
            ['Transcoding Queue Backlog (Demo)', 'queue_backlog_depth', '>=', 1, 10, 'warning', $depts['media'] ?? null],
            ['Analytics Rollup Freshness (Demo)', 'stale_analytics_minutes', '>=', 30, 120, 'critical', $depts['streaming'] ?? null],
        ];
        foreach ($alertRules as [$rName, $rMetric, $op, $warn, $crit, $sev, $deptId]) {
            $rId = $ctx->deterministicUuid("alert-rule:{$rMetric}");
            DB::table('analytics_alert_rules')->updateOrInsert(
                ['id' => $rId],
                [
                    'name' => $rName,
                    'metric_key' => $rMetric,
                    'operator' => $op,
                    'warning_threshold' => $warn,
                    'critical_threshold' => $crit,
                    'window_minutes' => 1440,
                    'min_sample_size' => 1,
                    'cooldown_minutes' => 60,
                    'department_id' => $deptId,
                    'severity' => $sev,
                    'is_active' => 1,
                    'created_by' => $opsLead->getKey(),
                    'created_at' => $now->copy()->subDays(5)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('analytics_alert_rules', $rId, 'alerts');
        }

        // Security Case & Privacy Request Fixtures
        if (Schema::hasTable('security_cases')) {
            $caseId = $ctx->deterministicUuid('sec-case:concurrent-abuse');
            DB::table('security_cases')->updateOrInsert(
                ['id' => $caseId],
                [
                    'title' => 'Synthetic Concurrent Stream Limit Investigation',
                    'category' => 'account_sharing',
                    'severity' => 'medium',
                    'status' => 'investigating',
                    'assigned_to' => $securityLead->getKey(),
                    'created_by' => $opsLead->getKey(),
                    'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
            $ctx->track('security_cases', $caseId, 'security');
        }

        if (! $skipAnalytics) {
            app(AnalyticsAlertService::class)->evaluateAll();
        }
    }
}
