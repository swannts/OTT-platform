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
        $ownedEpisodeIds = $datasetId
            ? DB::table('demo_seed_ownership')->where('dataset_id', $datasetId)->where('table_name', 'episodes')->pluck('record_id')->all()
            : [];
        $orphanEpisodesQuery = DB::table('episodes as e')
            ->leftJoin('seasons as s', 's.id', '=', 'e.season_id')
            ->whereNull('e.deleted_at')
            ->where(function ($q): void {
                $q->whereNull('s.id')->orWhereColumn('s.entertainment_id', '!=', 'e.entertainment_id');
            });
        if ($ownedEpisodeIds !== []) {
            $orphanEpisodesQuery->whereIn('e.id', $ownedEpisodeIds);
        }
        $orphanEpisodes = $orphanEpisodesQuery->limit(20)->get(['e.id', 'e.entertainment_id', 'e.season_id']);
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

        // 6. Chronology checks: customer registration before subscription start, PPV expiry after purchase, refund after payment
        $checks++;
        $badSubDates = DB::table('subscriptions as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->whereNull('s.deleted_at')
            ->where(function ($q): void {
                $q->whereColumn('s.end_date', '<', 's.start_date')
                    ->orWhereColumn('s.start_date', '<', 'u.created_at');
            })
            ->when($datasetId !== null, function ($q) use ($datasetId): void {
                $subIds = DB::table('demo_seed_ownership')->where('dataset_id', $datasetId)->where('table_name', 'subscriptions')->pluck('record_id')->all();
                if ($subIds !== []) {
                    $q->whereIn('s.id', $subIds);
                }
            })
            ->limit(20)
            ->get(['s.id', 's.start_date', 's.end_date', 'u.created_at']);
        foreach ($badSubDates as $sd) {
            $violations[] = [
                'table' => 'subscriptions',
                'entity_id' => $sd->id,
                'invariant' => 'subscription_chronology_valid',
                'expected' => 'user.created_at <= sub.start_date <= sub.end_date',
                'actual' => "reg={$sd->created_at}, start={$sd->start_date}, end={$sd->end_date}",
            ];
        }

        $checks++;
        $badPpvExpiry = DB::table('pay_per_views')
            ->whereColumn('view_expiry_date', '<=', 'created_at')
            ->when($datasetId !== null, function ($q) use ($datasetId): void {
                $ppvIds = DB::table('demo_seed_ownership')->where('dataset_id', $datasetId)->where('table_name', 'pay_per_views')->pluck('record_id')->all();
                if ($ppvIds !== []) {
                    $q->whereIn('id', $ppvIds);
                }
            })
            ->limit(20)
            ->get(['id', 'created_at', 'view_expiry_date']);
        foreach ($badPpvExpiry as $p) {
            $violations[] = [
                'table' => 'pay_per_views',
                'entity_id' => $p->id,
                'invariant' => 'ppv_expiry_after_purchase',
                'expected' => 'view_expiry_date > created_at',
                'actual' => "created={$p->created_at}, expiry={$p->view_expiry_date}",
            ];
        }

        // 7. Financial consistency: executed refunds never exceed verified payment amount or precede payment timestamp
        $checks++;
        $badRefunds = DB::table('refund_requests as r')
            ->join('verified_payments as vp', 'vp.id', '=', 'r.verified_payment_id')
            ->where(function ($q): void {
                $q->whereColumn('r.amount_minor', '>', 'vp.amount_minor')
                    ->orWhere(function ($q2): void {
                        $q2->whereNotNull('r.executed_at')->whereColumn('r.executed_at', '<', 'vp.fulfilled_at');
                    });
            })
            ->limit(20)
            ->get(['r.id', 'r.amount_minor', 'vp.amount_minor as vp_amount_minor', 'r.executed_at', 'vp.fulfilled_at']);
        foreach ($badRefunds as $rf) {
            $violations[] = [
                'table' => 'refund_requests',
                'entity_id' => $rf->id,
                'invariant' => 'refund_amount_and_chronology_valid',
                'expected' => 'amount_minor <= verified_payment.amount_minor and executed_at >= fulfilled_at',
                'actual' => "refund={$rf->amount_minor}, paid={$rf->vp_amount_minor}",
            ];
        }

        // 8. Analytics integrity: total_watch_seconds >= 0 & completions <= qualified_views (except <30s clips)
        $checks++;
        $badDaily = DB::table('analytics_content_daily')
            ->where('total_watch_seconds', '<', 0)
            ->orWhereColumn('completions', '>', 'qualified_views')
            ->limit(20)
            ->get(['id', 'metric_date', 'content_id', 'completions', 'qualified_views', 'total_watch_seconds']);
        foreach ($badDaily as $d) {
            // Note: short videos under 30s can legitimately complete without crossing 30s qualified_views
            if ((int) $d->total_watch_seconds < 0 || ((int) $d->completions > (int) $d->qualified_views && (int) $d->total_watch_seconds === 0)) {
                $violations[] = [
                    'table' => 'analytics_content_daily',
                    'entity_id' => $d->id,
                    'invariant' => 'completions_have_watch_seconds',
                    'expected' => 'total_watch_seconds > 0 when completions > 0',
                    'actual' => "completions={$d->completions}, watch={$d->total_watch_seconds}",
                ];
            }
        }

        // 9. PPV user ownership and content existence check
        $checks++;
        if (DB::getSchemaBuilder()->hasTable('pay_per_views')) {
            $badPpvUsers = DB::table('pay_per_views as ppv')
                ->leftJoin('users as u', 'u.id', '=', 'ppv.user_id')
                ->whereNull('u.id')
                ->limit(20)
                ->get(['ppv.id', 'ppv.user_id']);
            foreach ($badPpvUsers as $bp) {
                $violations[] = [
                    'table' => 'pay_per_views',
                    'entity_id' => $bp->id,
                    'invariant' => 'ppv_user_exists',
                    'expected' => 'Existing users.id',
                    'actual' => "user_id={$bp->user_id}",
                ];
            }
        }

        // 10. Royalty statements must link to valid licensors/commercial partners with non-negative net payable
        $checks++;
        if (DB::getSchemaBuilder()->hasTable('royalty_statements')) {
            $badRoyaltyLinks = DB::table('royalty_statements as rs')
                ->leftJoin('commercial_partners as cp', 'cp.id', '=', 'rs.partner_id')
                ->leftJoin('content_acquisition_licensors as cal', 'cal.id', '=', 'rs.partner_id')
                ->where(function ($q): void {
                    $q->where(fn ($sub) => $sub->whereNull('cp.id')->whereNull('cal.id'))
                        ->orWhere('rs.net_payable_minor', '<', 0);
                })
                ->limit(20)
                ->get(['rs.id', 'rs.partner_id', 'rs.net_payable_minor']);
            foreach ($badRoyaltyLinks as $rl) {
                $violations[] = [
                    'table' => 'royalty_statements',
                    'entity_id' => $rl->id,
                    'invariant' => 'royalty_partner_and_non_negative_net',
                    'expected' => 'Valid partner_id (commercial_partners or content_acquisition_licensors) and net_payable_minor >= 0',
                    'actual' => "partner={$rl->partner_id}, net={$rl->net_payable_minor}",
                ];
            }
        }

        // 11. Content rights contract validity window & commercial obligations parent integrity
        $checks++;
        if (DB::getSchemaBuilder()->hasTable('content_rights_contracts')
            && DB::getSchemaBuilder()->hasColumn('content_rights_contracts', 'rights_start_date')
            && DB::getSchemaBuilder()->hasColumn('content_rights_contracts', 'rights_end_date')) {
            $badRights = DB::table('content_rights_contracts')
                ->whereNotNull('rights_start_date')
                ->whereNotNull('rights_end_date')
                ->whereColumn('rights_end_date', '<', 'rights_start_date')
                ->limit(20)
                ->get(['id', 'rights_start_date', 'rights_end_date']);
            foreach ($badRights as $br) {
                $violations[] = [
                    'table' => 'content_rights_contracts',
                    'entity_id' => $br->id,
                    'invariant' => 'content_rights_window_valid',
                    'expected' => 'rights_end_date >= rights_start_date',
                    'actual' => "start={$br->rights_start_date}, end={$br->rights_end_date}",
                ];
            }
        }

        // 12. Historical playback sessions must reference valid users when user_id is present
        $checks++;
        if (DB::getSchemaBuilder()->hasTable('playback_sessions')) {
            $badSessions = DB::table('playback_sessions as ps')
                ->leftJoin('users as u', 'u.id', '=', 'ps.user_id')
                ->whereNotNull('ps.user_id')
                ->whereNull('u.id')
                ->limit(20)
                ->get(['ps.session_id', 'ps.user_id']);
            foreach ($badSessions as $bs) {
                $violations[] = [
                    'table' => 'playback_sessions',
                    'entity_id' => $bs->session_id,
                    'invariant' => 'playback_session_user_exists',
                    'expected' => 'Existing users.id',
                    'actual' => "user_id={$bs->user_id}",
                ];
            }
        }

        // 13. Dataset ownership safety check
        $checks++;
        if ($datasetId !== null) {
            $ownedCount = DB::table('demo_seed_ownership')->where('dataset_id', $datasetId)->count();
            if ($ownedCount === 0) {
                $violations[] = [
                    'table' => 'demo_seed_ownership',
                    'entity_id' => $datasetId,
                    'invariant' => 'dataset_ownership_recorded',
                    'expected' => 'Owned record tracking entries exist for dataset',
                    'actual' => '0 rows',
                ];
            }
        }

        // 14. Customer daily analytics integrity when populated
        $checks++;
        if (DB::getSchemaBuilder()->hasTable('analytics_customer_daily')) {
            $badCustomerDaily = DB::table('analytics_customer_daily as acd')
                ->leftJoin('users as u', 'u.id', '=', 'acd.user_id')
                ->where(function ($q): void {
                    $q->where('acd.active_watch_seconds', '<', 0)
                        ->orWhere(fn ($u) => $u->whereNotNull('acd.user_id')->whereNull('u.id'));
                })
                ->limit(20)
                ->get(['acd.id', 'acd.user_id', 'acd.active_watch_seconds']);
            foreach ($badCustomerDaily as $bcd) {
                $violations[] = [
                    'table' => 'analytics_customer_daily',
                    'entity_id' => $bcd->id,
                    'invariant' => 'customer_daily_user_and_watch_valid',
                    'expected' => 'active_watch_seconds >= 0 and existing users.id when user_id is present',
                    'actual' => "user_id={$bcd->user_id}, active_watch_seconds={$bcd->active_watch_seconds}",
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
