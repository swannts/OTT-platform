<?php

namespace App\Repositories\Subscriptions;

use App\Contracts\Repositories\SubscriptionRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Coupon\Models\Coupon;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;

final class SubscriptionRepository implements SubscriptionRepositoryInterface
{
    public function paginatePlans(array $filters): LengthAwarePaginator
    {
        $query = Plan::query()->with(['planLimitation.limitation_data', 'regionalPrices'])->withCount('subscriptions');
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$search}%")
                ->orWhere('identifier', 'like', "%{$search}%"));
        }
        if (($filters['status'] ?? null) === 'active') {
            $query->where('status', 1);
        }
        if (($filters['status'] ?? null) === 'archived') {
            $query->where('status', 0);
        }

        return $query->orderByDesc('updated_at')->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));
    }

    public function createPlan(array $attributes): Plan
    {
        return Plan::query()->create($attributes);
    }

    public function findPlanForUpdate(int $planId): Plan
    {
        return Plan::query()->lockForUpdate()->findOrFail($planId);
    }

    public function getCountriesForPricing(): Collection
    {
        return DB::table('countries')
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereNotNull('code')
            ->orderBy('name')
            ->get(['code', 'name']);
    }

    public function getCurrenciesForPricing(): Collection
    {
        return DB::table('currencies')
            ->whereNull('deleted_at')
            ->whereIn('no_of_decimal', [0, 2])
            ->orderBy('currency_code')
            ->get(['currency_code', 'currency_name', 'no_of_decimal']);
    }

    public function paginateSubscribers(array $filters): LengthAwarePaginator
    {
        $columns = ['id', 'user_id', 'plan_id', 'name', 'identifier', 'status', 'start_date', 'end_date', 'amount', 'level', 'created_at'];
        if (Schema::hasColumn('subscriptions', 'cancel_at_period_end')) {
            $columns[] = 'cancel_at_period_end';
        }

        $query = Subscription::query()
            ->with(['plan:id,name,identifier', 'user:id,email,first_name,last_name'])
            ->select($columns)
            ->latest('id');

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['lifecycle'])) {
            $now = now();
            $lifecycle = (string) $filters['lifecycle'];
            if ($lifecycle === 'expired') {
                $query->where(function ($builder) use ($now): void {
                    $builder->where('status', 'expired')->orWhere(function ($expired) use ($now): void {
                        $expired->whereNotNull('end_date')->where('end_date', '<=', $now);
                    });
                });
            } elseif ($lifecycle === 'trial') {
                if (Schema::hasColumn('subscriptions', 'is_trial')) {
                    $query->where('is_trial', true)->whereIn('status', ['active', 'trialing'])
                        ->whereNotNull('end_date')->where('end_date', '>', $now);
                } else {
                    $query->whereRaw('1 = 0');
                }
            } else {
                $query->where('status', 'active')->whereNotNull('end_date');
                if (Schema::hasColumn('subscriptions', 'is_trial')) {
                    $query->where('is_trial', false);
                }
                if ($lifecycle === 'expiring_7_days') {
                    $query->whereBetween('end_date', [$now, $now->copy()->addDays(7)]);
                } else {
                    $query->where('end_date', '>', $now);
                }
            }
        }
        if (! empty($filters['plan_id'])) {
            $query->where('plan_id', (int) $filters['plan_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $needle = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($builder) use ($search, $needle): void {
                if (ctype_digit($search)) {
                    $builder->where('user_id', (int) $search);
                } else {
                    $builder->whereRaw('1 = 0');
                }
                $builder->orWhereHas('user', fn ($userQuery) => $userQuery->where('email', 'like', $needle));
            });
        }

        return $query->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));
    }

    public function findSubscriberDetailOrFail(int $subscriptionId): Subscription
    {
        return Subscription::query()
            ->with(['user:id,email,first_name,last_name', 'plan.planLimitation.limitation_data'])
            ->findOrFail($subscriptionId);
    }

    public function listTrialPolicies(): Collection
    {
        if (! Schema::hasTable('trial_policies')) {
            return collect();
        }

        return DB::table('trial_policies')->orderByDesc('id')->get();
    }

    public function insertTrialPolicy(array $attributes): int
    {
        return DB::table('trial_policies')->insertGetId($attributes);
    }

    public function findTrialPolicyById(int $id, bool $lock = false): ?object
    {
        $query = DB::table('trial_policies')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateTrialPolicy(int $id, array $attributes): void
    {
        DB::table('trial_policies')->where('id', $id)->update($attributes);
    }

    public function findSubscriptionOrFail(int $subscriptionId, bool $lock = false): Subscription
    {
        $query = Subscription::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($subscriptionId);
    }

    public function listPlansWithActiveCount(): EloquentCollection
    {
        return Plan::query()->withCount([
            'subscriptions as active_subscribers_count' => fn ($query) => $query->where('status', 'active'),
        ])->orderBy('level')->get(['id', 'name', 'identifier', 'price', 'duration', 'duration_value', 'level', 'status']);
    }

    public function getPaidRevenueByPlan(): Collection
    {
        if (! Schema::hasTable('subscriptions_transactions')) {
            return collect();
        }

        return DB::table('subscriptions_transactions as transactions')
            ->join('subscriptions', 'subscriptions.id', '=', 'transactions.subscriptions_id')
            ->where('transactions.payment_status', 'paid')
            ->whereNull('transactions.deleted_at')
            ->whereNull('subscriptions.deleted_at')
            ->select('subscriptions.plan_id', 'transactions.currency_code', DB::raw('COUNT(transactions.id) as paid_transactions'), DB::raw('SUM(transactions.amount) as gross_revenue'))
            ->groupBy('subscriptions.plan_id', 'transactions.currency_code')
            ->get()
            ->groupBy('plan_id');
    }

    public function findPlanWithLimitationsOrFail(int $planId): Plan
    {
        return Plan::query()->with('planLimitation.limitation_data')->findOrFail($planId);
    }

    public function paginateCoupons(array $filters): LengthAwarePaginator
    {
        $query = Coupon::query()->with('subscriptionPlans:id,name,identifier')->latest('id')
            ->addSelect(['redemptions_count' => DB::table('user_coupon_redeem')->selectRaw('COUNT(*)')->whereColumn('coupon_id', 'coupons.id')])
            ->addSelect(['pending_reservations_count' => DB::table('subscription_coupon_reservations')->selectRaw('COUNT(*)')->whereColumn('coupon_id', 'coupons.id')->where('status', 'pending')->where('expires_at', '>', now())]);

        if (! empty($filters['search'])) {
            $query->where('code', 'like', '%'.trim((string) $filters['search']).'%');
        }
        if (($filters['status'] ?? null) === 'active') {
            $query->where('status', 1);
        }
        if (($filters['status'] ?? null) === 'archived') {
            $query->where('status', 0);
        }

        return $query->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));
    }

    public function createCoupon(array $attributes): Coupon
    {
        return Coupon::query()->create($attributes);
    }

    public function findCouponForUpdate(int $couponId): Coupon
    {
        return Coupon::query()->lockForUpdate()->findOrFail($couponId);
    }

    public function getCurrencyDecimalPlaces(string $currencyCode): ?int
    {
        $currency = DB::table('currencies')
            ->whereRaw('UPPER(currency_code) = ?', [strtoupper($currencyCode)])
            ->whereNull('deleted_at')
            ->first();

        return $currency !== null ? (int) $currency->no_of_decimal : null;
    }

    public function getPlanLimitationBySlug(string $slug): ?object
    {
        return DB::table('planlimitation')->where('slug', $slug)->whereNull('deleted_at')->first();
    }

    public function upsertPlanLimitationMapping(int $planId, int $limitationId, array $values): void
    {
        DB::table('planlimitation_mapping')->updateOrInsert(
            ['plan_id' => $planId, 'planlimitation_id' => $limitationId],
            $values
        );
    }
}
