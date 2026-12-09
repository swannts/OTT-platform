<?php

namespace App\Repositories\Executive;

use App\Contracts\Repositories\ExecutiveAnalyticsRepositoryInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExecutiveAnalyticsRepository implements ExecutiveAnalyticsRepositoryInterface
{
    public function collectedGrossMinor(string $period): int
    {
        return (int) DB::table('verified_payments')
            ->where('currency', 'BDT')
            ->whereNotNull('fulfilled_at')
            ->whereRaw("DATE_FORMAT(fulfilled_at, '%Y-%m') = ?", [$period])
            ->sum('amount_minor');
    }

    public function confirmedRefundsMinor(string $period): int
    {
        return (int) DB::table('refund_requests')
            ->where('currency', 'BDT')
            ->where('status', 'succeeded')
            ->whereRaw("DATE_FORMAT(executed_at, '%Y-%m') = ?", [$period])
            ->sum('amount_minor');
    }

    public function settledNetMinor(string $period): int
    {
        return (int) DB::table('finance_settlement_batches')
            ->where('currency', 'BDT')
            ->where('period', $period)
            ->sum('total_net_minor');
    }

    public function marketingSpendMinor(string $period): int
    {
        return (int) DB::table('finance_expense_claims')
            ->where('currency', 'BDT')
            ->where('category', 'marketing')
            ->where('status', 'approved')
            ->whereNotNull('paid_at')
            ->whereRaw("DATE_FORMAT(incurred_on, '%Y-%m') = ?", [$period])
            ->sum('amount_minor');
    }

    public function newPaidSubscribersCount(Carbon $periodStart, Carbon $periodEnd): int
    {
        return (int) DB::table('subscriptions_transactions as current_tx')
            ->where('current_tx.payment_status', 'paid')
            ->where('current_tx.created_at', '>=', $periodStart)
            ->where('current_tx.created_at', '<', $periodEnd)
            ->whereNotExists(function ($query) use ($periodStart): void {
                $query->selectRaw('1')
                    ->from('subscriptions_transactions as prior_tx')
                    ->whereColumn('prior_tx.user_id', 'current_tx.user_id')
                    ->where('prior_tx.payment_status', 'paid')
                    ->where('prior_tx.created_at', '<', $periodStart);
            })
            ->distinct()
            ->count('current_tx.user_id');
    }

    public function customerCounts(Carbon $periodStart, Carbon $periodEnd): array
    {
        $customers = DB::table('users')->where('user_type', 'user')->whereNull('deleted_at');

        return [
            'registered' => (int) $customers->count(),
            'new_in_period' => (int) (clone $customers)->where('created_at', '>=', $periodStart)->where('created_at', '<', $periodEnd)->count(),
        ];
    }

    public function subscriptionLifecycleCounts(Carbon $asOf): array
    {
        $effectiveSubscriptions = DB::table('subscriptions as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->whereIn('s.status', ['active', 'scheduled'])
            ->whereNull('s.deleted_at')
            ->whereNull('u.deleted_at')
            ->where('u.user_type', 'user')
            ->where('u.status', 1)
            ->where('u.is_banned', false)
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('s.start_date')->orWhere('s.start_date', '<=', $asOf);
            })
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('s.end_date')->orWhere('s.end_date', '>', $asOf);
            });

        $activePaid = (clone $effectiveSubscriptions)
            ->where(fn ($query) => $query->where('s.is_trial', false)->orWhereNull('s.is_trial'))
            ->distinct()
            ->count('s.user_id');

        $trial = (clone $effectiveSubscriptions)->where('s.is_trial', true)->distinct()->count('s.user_id');

        $expiredPaid = (int) DB::table('subscriptions as expired')
            ->join('users as u', 'u.id', '=', 'expired.user_id')
            ->whereNull('expired.deleted_at')
            ->whereNull('u.deleted_at')
            ->where('u.user_type', 'user')
            ->where('u.status', 1)
            ->where('u.is_banned', false)
            ->where(fn ($query) => $query->where('expired.is_trial', false)->orWhereNull('expired.is_trial'))
            ->where(function ($query) use ($asOf): void {
                $query->where('expired.status', 'expired')
                    ->orWhere(fn ($ended) => $ended->whereNotNull('expired.end_date')->where('expired.end_date', '<=', $asOf));
            })
            ->whereNotExists(function ($query) use ($asOf): void {
                $query->selectRaw('1')
                    ->from('subscriptions as current')
                    ->whereColumn('current.user_id', 'expired.user_id')
                    ->whereIn('current.status', ['active', 'scheduled'])
                    ->whereNull('current.deleted_at')
                    ->where(fn ($eligible) => $eligible->whereNull('current.start_date')->orWhere('current.start_date', '<=', $asOf))
                    ->where(fn ($eligible) => $eligible->whereNull('current.end_date')->orWhere('current.end_date', '>', $asOf))
                    ->where(fn ($paid) => $paid->where('current.is_trial', false)->orWhereNull('current.is_trial'));
            })
            ->distinct()
            ->count('expired.user_id');

        return [
            'active_paid' => $activePaid,
            'trial' => $trial,
            'expired_paid' => $expiredPaid,
        ];
    }

    public function subscriberCohorts(int $limit = 12): Collection
    {
        return DB::table('subscriptions')
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as cohort_month, COUNT(DISTINCT user_id) as subscribers, SUM(CASE WHEN status = 'active' AND end_date > NOW() THEN 1 ELSE 0 END) as retained_active")
            ->groupBy('cohort_month')
            ->orderByDesc('cohort_month')
            ->limit($limit)
            ->get();
    }

    public function targetsForPeriod(string $period): Collection
    {
        return DB::table('executive_business_targets')->where('period', $period)->orderBy('department')->get();
    }

    public function upsertTarget(array $data, int|string $actorId): void
    {
        $now = now('UTC');
        DB::table('executive_business_targets')->updateOrInsert(
            [
                'period' => $data['period'],
                'department' => trim($data['department']),
                'metric_key' => trim($data['metric_key']),
            ],
            [
                'id' => (string) Str::uuid7(),
                'target_value' => (int) $data['target_value'],
                'currency' => ! empty($data['currency']) ? strtoupper($data['currency']) : null,
                'created_by' => $actorId,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
    }

    public function contentProfitability(string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $period, 'UTC')->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $royalties = DB::table('royalty_statements as s')
            ->join('royalty_rules as r', 'r.id', '=', 's.rule_id')
            ->where('s.period', $period)
            ->whereIn('s.status', ['approved', 'settled'])
            ->selectRaw('r.content_type, r.content_id, COALESCE(SUM(s.eligible_revenue_minor), 0) as revenue_minor, COALESCE(SUM(s.net_payable_minor), 0) as royalty_cost_minor')
            ->groupBy('r.content_type', 'r.content_id')
            ->orderByDesc('revenue_minor')
            ->limit(25)
            ->get();

        return $royalties->map(fn (object $row): array => [
            'content_type' => $row->content_type,
            'content_id' => $row->content_id ? (int) $row->content_id : null,
            'eligible_revenue_minor' => (int) $row->revenue_minor,
            'royalty_cost_minor' => (int) $row->royalty_cost_minor,
            'gross_margin_minor' => (int) $row->revenue_minor - (int) $row->royalty_cost_minor,
            'period_window' => [$start->toDateString(), $end->toDateString()],
        ])->all();
    }

    public function advertisingRevenueSummary(string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $period, 'UTC')->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $issuedMinor = (int) DB::table('ad_invoices')
            ->whereBetween('created_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->sum('amount_minor');

        $paidMinor = (int) DB::table('ad_invoices')
            ->where('status', 'paid')
            ->whereBetween('updated_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->sum('amount_minor');

        $events = DB::table('ad_delivery_events')
            ->where('consent_verified', true)
            ->whereBetween('occurred_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->selectRaw('event_type, COUNT(*) as total')
            ->groupBy('event_type')
            ->pluck('total', 'event_type');

        return [
            'issued_minor' => $issuedMinor,
            'paid_minor' => $paidMinor,
            'verified_impressions' => (int) ($events['impression'] ?? 0),
            'verified_clicks' => (int) ($events['click'] ?? 0),
            'verified_completions' => (int) ($events['completion'] ?? 0),
            'currency' => 'BDT',
        ];
    }

    public function clvEstimate(): array
    {
        $paidSubscribers = (int) DB::table('verified_payments')
            ->where('purchase_type', 'subscription')
            ->whereNotNull('fulfilled_at')
            ->distinct()
            ->count('user_id');

        if ($paidSubscribers === 0) {
            return [
                'clv_estimate_minor' => null,
                'paid_subscriber_count' => 0,
                'total_subscription_net_minor' => 0,
                'status' => 'insufficient_cohort_horizon',
            ];
        }

        $gross = (int) DB::table('verified_payments')
            ->where('purchase_type', 'subscription')
            ->whereNotNull('fulfilled_at')
            ->sum('amount_minor');

        $refunded = (int) DB::table('refund_requests as rr')
            ->join('verified_payments as vp', 'vp.id', '=', 'rr.verified_payment_id')
            ->where('vp.purchase_type', 'subscription')
            ->where('rr.status', 'succeeded')
            ->sum('rr.amount_minor');

        $net = max(0, $gross - $refunded);

        return [
            'clv_estimate_minor' => (int) intdiv($net, $paidSubscribers),
            'paid_subscriber_count' => $paidSubscribers,
            'total_subscription_net_minor' => $net,
            'status' => 'historical_average_estimate',
        ];
    }

    public function revenueForecast(string $period): array
    {
        $anchor = Carbon::createFromFormat('!Y-m', $period, 'UTC')->startOfMonth();
        $monthlyNets = [];
        for ($i = 1; $i <= 3; $i++) {
            $m = $anchor->copy()->subMonths($i)->format('Y-m');
            $net = max(0, $this->collectedGrossMinor($m) - $this->confirmedRefundsMinor($m));
            if ($net > 0) {
                $monthlyNets[] = $net;
            }
        }

        if (count($monthlyNets) < 2) {
            return [
                'next_period_estimate_minor' => null,
                'historical_months' => count($monthlyNets),
                'status' => 'insufficient_history',
            ];
        }

        return [
            'next_period_estimate_minor' => (int) intdiv(array_sum($monthlyNets), count($monthlyNets)),
            'historical_months' => count($monthlyNets),
            'status' => 'trailing_average_estimate',
        ];
    }
}
