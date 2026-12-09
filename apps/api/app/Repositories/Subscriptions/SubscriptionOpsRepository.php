<?php

namespace App\Repositories\Subscriptions;

use App\Contracts\Repositories\SubscriptionOpsRepositoryInterface;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;

final class SubscriptionOpsRepository implements SubscriptionOpsRepositoryInterface
{
    public function paginateAdjustments(?string $status, int $perPage = 25): LengthAwarePaginator
    {
        $query = DB::table('subscription_adjustments as sa')
            ->leftJoin('users as u', 'u.id', '=', 'sa.user_id')
            ->select('sa.*', 'u.email as user_email');

        if ($status !== null && $status !== '') {
            $query->where('sa.status', $status);
        }

        return $query->orderByDesc('sa.created_at')->paginate($perPage);
    }

    public function ownsActiveSubscription(int $subscriptionId, int $userId): bool
    {
        return Subscription::query()
            ->whereKey($subscriptionId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();
    }

    public function findAdjustmentByIdempotencyKey(string $idempotencyKey): ?object
    {
        return DB::table('subscription_adjustments')->where('idempotency_key', $idempotencyKey)->first();
    }

    public function insertAdjustment(array $attributes): void
    {
        DB::table('subscription_adjustments')->insert($attributes);
    }

    public function findAdjustmentById(string $adjustmentId, bool $lock = false): ?object
    {
        $query = DB::table('subscription_adjustments')->where('id', $adjustmentId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateAdjustment(string $adjustmentId, array $attributes): void
    {
        DB::table('subscription_adjustments')->where('id', $adjustmentId)->update($attributes);
    }

    public function lockUser(int $userId): User
    {
        return User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
    }

    public function findPlanOrFail(int $planId): Plan
    {
        return Plan::query()->findOrFail($planId);
    }

    public function findOwnedSubscriptionForUpdate(int $subscriptionId, int $userId): Subscription
    {
        return Subscription::query()
            ->whereKey($subscriptionId)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function findLatestActiveOrScheduledSubscriptionForUpdate(int $userId, Carbon $now): ?Subscription
    {
        return Subscription::query()
            ->where('user_id', $userId)
            ->whereIn('status', ['active', 'scheduled'])
            ->where('end_date', '>', $now)
            ->lockForUpdate()
            ->orderByDesc('end_date')
            ->first();
    }

    public function createSubscription(array $attributes): Subscription
    {
        return Subscription::query()->create($attributes);
    }

    public function insertGovernedEntitlementPeriod(array $attributes): void
    {
        if (Schema::hasTable('governed_entitlement_periods')) {
            DB::table('governed_entitlement_periods')->insert($attributes);
        }
    }

    public function markUserSubscribed(int $userId): void
    {
        User::query()->whereKey($userId)->update(['is_subscribe' => 1]);
    }

    public function findPpvForUpdate(int $ppvId): PayPerView
    {
        return PayPerView::query()->lockForUpdate()->findOrFail($ppvId);
    }

    public function isPpvRevoked(int $ppvId): bool
    {
        return DB::table('payperviewstransactions as pt')
            ->join('verified_payments as vp', function ($join): void {
                $join->on('vp.gateway', '=', 'pt.payment_type')
                    ->on('vp.provider_reference', '=', 'pt.transaction_id')
                    ->on('vp.user_id', '=', 'pt.user_id');
            })
            ->where('pt.pay_per_view_id', $ppvId)
            ->where('vp.purchase_type', 'pay_per_view')
            ->where(function ($q): void {
                $q->where('vp.gateway_metadata->status', 'refunded')
                    ->orWhereNotNull('vp.gateway_metadata->entitlement_revoked_at');
            })
            ->exists();
    }

    public function paginatePpvRevenue(int $perPage = 25): LengthAwarePaginator
    {
        return DB::table('verified_payments as vp')
            ->where('vp.purchase_type', 'pay_per_view')
            ->whereNotNull('vp.fulfilled_at')
            ->groupBy('vp.purchase_id', 'vp.currency')
            ->selectRaw('vp.purchase_id, vp.currency, COUNT(*) as verified_purchases, SUM(vp.amount_minor) as gross_collected_minor')
            ->orderByDesc('gross_collected_minor')
            ->paginate($perPage);
    }

    public function findCustomerTicket(int $ticketId, int|string $customerId): ?object
    {
        return DB::table('support_tickets')
            ->where('id', $ticketId)
            ->where('customer_id', $customerId)
            ->first();
    }

    public function upsertSupportSurvey(int $ticketId, array $values): void
    {
        DB::table('support_ticket_surveys')->updateOrInsert(['ticket_id' => $ticketId], $values);
    }
}
