<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminExecutiveController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'analytics.revenue.view') || ExplicitPermission::allows($request->user(), 'admin.dashboard.view'), 403);

        $filters = $request->validate([
            'period' => ['sometimes', 'string', 'regex:/^\\d{4}-(0[1-9]|1[0-2])$/'],
        ]);
        $period = $filters['period'] ?? now('UTC')->format('Y-m');
        $periodStart = Carbon::createFromFormat('!Y-m', $period, 'UTC');
        $periodEnd = $periodStart->copy()->addMonth();
        $asOf = now('UTC');
        $collectedMinor = (int) DB::table('verified_payments')
            ->where('currency', 'BDT')
            ->whereNotNull('fulfilled_at')
            ->whereRaw("DATE_FORMAT(fulfilled_at, '%Y-%m') = ?", [$period])
            ->sum('amount_minor');

        $refundedMinor = (int) DB::table('refund_requests')
            ->where('currency', 'BDT')
            ->where('status', 'succeeded')
            ->whereRaw("DATE_FORMAT(executed_at, '%Y-%m') = ?", [$period])
            ->sum('amount_minor');

        $settledMinor = (int) DB::table('finance_settlement_batches')
            ->where('currency', 'BDT')
            ->where('period', $period)
            ->sum('total_net_minor');

        $marketingSpendMinor = (int) DB::table('finance_expense_claims')
            ->where('currency', 'BDT')
            ->where('category', 'marketing')
            ->where('status', 'approved')
            ->whereNotNull('paid_at')
            ->whereRaw("DATE_FORMAT(incurred_on, '%Y-%m') = ?", [$period])
            ->sum('amount_minor');

        $newPaidSubscribers = (int) DB::table('subscriptions_transactions as current_tx')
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

        $customers = DB::table('users')->where('user_type', 'user')->whereNull('deleted_at');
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
        $activePaidSubscribers = (clone $effectiveSubscriptions)
            ->where(fn ($query) => $query->where('s.is_trial', false)->orWhereNull('s.is_trial'))
            ->distinct()->count('s.user_id');
        $trialSubscribers = (clone $effectiveSubscriptions)->where('s.is_trial', true)->distinct()->count('s.user_id');
        $expiredPaidSubscribers = (int) DB::table('subscriptions as expired')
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
            ->distinct()->count('expired.user_id');

        $cacMinor = ($marketingSpendMinor > 0 && $newPaidSubscribers > 0)
            ? (int) intdiv($marketingSpendMinor, $newPaidSubscribers)
            : null;

        $cohorts = DB::table('subscriptions')
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as cohort_month, COUNT(DISTINCT user_id) as subscribers, SUM(CASE WHEN status = 'active' AND end_date > NOW() THEN 1 ELSE 0 END) as retained_active")
            ->groupBy('cohort_month')
            ->orderByDesc('cohort_month')
            ->limit(12)
            ->get();

        return response()->json([
            'data' => [
                'period' => $period,
                'customer_metrics' => [
                    'registered_customers' => (int) $customers->count(),
                    'new_customers_in_period' => (int) (clone $customers)->where('created_at', '>=', $periodStart)->where('created_at', '<', $periodEnd)->count(),
                    'active_paid_subscribers' => $activePaidSubscribers,
                    'trial_subscribers' => $trialSubscribers,
                    'expired_paid_subscribers' => $expiredPaidSubscribers,
                    'as_of' => $asOf->toIso8601String(),
                ],
                'revenue_distinction' => [
                    'collected_gross_minor' => $collectedMinor,
                    'confirmed_refunds_minor' => $refundedMinor,
                    'net_collected_minor' => max(0, $collectedMinor - $refundedMinor),
                    'settled_net_minor' => $settledMinor,
                    'recognized_revenue_status' => 'requires_accounting_schedule',
                    'currency' => 'BDT',
                ],
                'unit_economics' => [
                    'marketing_paid_spend_minor' => $marketingSpendMinor,
                    'new_paid_subscribers' => $newPaidSubscribers,
                    'cac_estimate_minor' => $cacMinor,
                    'clv_estimate_status' => 'insufficient_cohort_horizon',
                ],
                'cohorts' => $cohorts,
                'targets' => DB::table('executive_business_targets')->where('period', $period)->orderBy('department')->get(),
                'metric_registry' => $this->metricDefinitions(),
            ],
        ]);
    }

    public function saveTarget(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.budgets.manage'), 403);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'department' => ['required', 'string', 'max:64'],
            'metric_key' => ['required', 'string', 'max:64'],
            'target_value' => ['required', 'integer'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
        ]);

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
                'currency' => $data['currency'] ? strtoupper($data['currency']) : null,
                'created_by' => $request->user()->getKey(),
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
        $audit->record($request->user(), 'executive.target.saved', 'executive_business_target', $data['period'].':'.$data['department'].':'.$data['metric_key'], null, $data);

        return response()->json(['message' => 'Business target saved.']);
    }

    /** @return list<array<string,string>> */
    private function metricDefinitions(): array
    {
        return [
            ['key' => 'collected_gross_minor', 'classification' => 'actual_collected', 'source' => 'verified_payments (fulfilled_at not null)'],
            ['key' => 'settled_net_minor', 'classification' => 'settled_revenue', 'source' => 'finance_settlement_batches (total_net_minor)'],
            ['key' => 'recognized_revenue', 'classification' => 'accounting_recognized', 'source' => 'Requires period deferral schedule over subscription_entitlement_periods'],
            ['key' => 'new_paid_subscribers', 'classification' => 'actual_paid_customers', 'source' => 'Distinct customers with a first paid subscription transaction in the selected month; excludes free grants and renewals'],
            ['key' => 'cac_estimate_minor', 'classification' => 'estimate', 'source' => 'Paid marketing expense claims divided by first-time paid subscription customers'],
        ];
    }
}
