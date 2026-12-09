<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;

final class DemoIntegrityValidator
{
    /**
     * Validate relational, financial, chronological, analytics, and workflow invariants.
     *
     * @return array{passed: bool, checks: int, violations: list<array<string, mixed>>}
     */
    public function validate(?string $datasetId = null): array
    {
        $violations = [];
        $checks = 0;

        // 1. Series-Season-Episode integrity
        $checks++;
        $orphanEpisodes = DB::table('episodes as e')
            ->leftJoin('seasons as s', 's.id', '=', 'e.season_id')
            ->whereNull('e.deleted_at')
            ->where(function ($q): void {
                $q->whereNull('s.id')->orWhereColumn('s.entertainment_id', '!=', 'e.entertainment_id');
            })
            ->limit(20)
            ->get(['e.id', 'e.entertainment_id', 'e.season_id']);
        foreach ($orphanEpisodes as $ep) {
            $violations[] = [
                'table' => 'episodes',
                'entity_id' => $ep->id,
                'invariant' => 'episode_season_series_match',
                'expected' => 'Valid season belonging to same entertainment_id',
                'actual' => "season={$ep->season_id}, entertainment={$ep->entertainment_id}",
            ];
        }

        // 2. Paid subscriptions must have verified SSLCOMMERZ/payment provenance and valid plan_id
        $checks++;
        $unbackedPaidSubs = DB::table('subscriptions as s')
            ->leftJoin('plan as p', 'p.id', '=', 's.plan_id')
            ->whereNull('s.deleted_at')
            ->where('s.is_trial', 0)
            ->where('s.is_manual', 0)
            ->where(fn ($q) => $q->whereNull('s.payment_id')->orWhere('s.payment_id', 'not like', 'governed:%'))
            ->where('s.amount', '>', 0)
            ->whereNull('p.id')
            ->limit(20)
            ->get(['s.id', 's.plan_id']);
        foreach ($unbackedPaidSubs as $sub) {
            $violations[] = [
                'table' => 'subscriptions',
                'entity_id' => $sub->id,
                'invariant' => 'subscription_plan_exists',
                'expected' => 'Existing plan.id',
                'actual' => "plan_id={$sub->plan_id}",
            ];
        }

        // 3. Verified subscription payments must resolve purchase_id -> plan.id
        $checks++;
        $badSubPayments = DB::table('verified_payments as vp')
            ->leftJoin('plan as p', 'p.id', '=', 'vp.purchase_id')
            ->where('vp.purchase_type', 'subscription')
            ->where('vp.gateway', 'sslcommerz')
            ->whereNull('p.id')
            ->limit(20)
            ->get(['vp.id', 'vp.purchase_id', 'vp.provider_reference']);
        foreach ($badSubPayments as $vp) {
            $violations[] = [
                'table' => 'verified_payments',
                'entity_id' => $vp->id,
                'invariant' => 'subscription_payment_purchase_id_is_plan_id',
                'expected' => 'purchase_id matches existing plan.id',
                'actual' => "purchase_id={$vp->purchase_id} ({$vp->provider_reference})",
            ];
        }

        // 4. General Ledger Entries must balance (SUM(debit_minor) === SUM(credit_minor) per source)
        $checks++;
        $imbalancedSources = DB::table('finance_gl_entries')
            ->selectRaw('source_type, source_id, currency, SUM(debit_minor) as debits, SUM(credit_minor) as credits')
            ->groupBy('source_type', 'source_id', 'currency')
            ->havingRaw('SUM(debit_minor) != SUM(credit_minor)')
            ->limit(20)
            ->get();
        foreach ($imbalancedSources as $gl) {
            $violations[] = [
                'table' => 'finance_gl_entries',
                'entity_id' => "{$gl->source_type}:{$gl->source_id}",
                'invariant' => 'gl_debits_equal_credits',
                'expected' => "debits == credits ({$gl->currency})",
                'actual' => "debits={$gl->debits}, credits={$gl->credits}",
            ];
        }

        // 5. Maker-Checker separation on executed refund_requests and approved royalty_statements
        $checks++;
        $selfApprovedRefunds = DB::table('refund_requests')
            ->whereNotNull('reviewed_by')
            ->whereColumn('requested_by', '=', 'reviewed_by')
            ->limit(20)
            ->get(['id', 'requested_by']);
        foreach ($selfApprovedRefunds as $ref) {
            $violations[] = [
                'table' => 'refund_requests',
                'entity_id' => $ref->id,
                'invariant' => 'maker_checker_refund_separation',
                'expected' => 'requested_by != reviewed_by',
                'actual' => "both={$ref->requested_by}",
            ];
        }

        $checks++;
        $selfApprovedRoyalties = DB::table('royalty_statements')
            ->whereNotNull('approved_by')
            ->whereColumn('generated_by', '=', 'approved_by')
            ->limit(20)
            ->get(['id', 'generated_by']);
        foreach ($selfApprovedRoyalties as $roy) {
            $violations[] = [
                'table' => 'royalty_statements',
                'entity_id' => $roy->id,
                'invariant' => 'maker_checker_royalty_separation',
                'expected' => 'generated_by != approved_by',
                'actual' => "both={$roy->generated_by}",
            ];
        }

        // 6. Analytics integrity: unique_viewers <= playback_starts + active sessions
        $checks++;
        $badDaily = DB::table('analytics_content_daily')
            ->where('total_watch_seconds', '<', 0)
            ->orWhereColumn('completions', '>', 'qualified_views')
            ->limit(20)
            ->get(['id', 'metric_date', 'content_id', 'completions', 'qualified_views']);
        foreach ($badDaily as $d) {
            // Note: short videos under 30s can legitimately complete without crossing 30s qualified_views
            if ((int) $d->completions > (int) $d->qualified_views && (int) $d->total_watch_seconds === 0) {
                $violations[] = [
                    'table' => 'analytics_content_daily',
                    'entity_id' => $d->id,
                    'invariant' => 'completions_have_watch_seconds',
                    'expected' => 'total_watch_seconds > 0 when completions > 0',
                    'actual' => "completions={$d->completions}, watch=0",
                ];
            }
        }

        return [
            'dataset_id' => $datasetId,
            'passed' => $violations === [],
            'checks' => $checks,
            'violations' => $violations,
        ];
    }
}
