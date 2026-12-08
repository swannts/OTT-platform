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
}
