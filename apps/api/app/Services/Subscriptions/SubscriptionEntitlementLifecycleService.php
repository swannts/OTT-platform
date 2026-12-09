<?php

namespace App\Services\Subscriptions;

use App\Models\User;
use App\Services\Cache\SubscriptionEntitlementCache;
use App\Support\Rbac\AdminAuditLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Subscriptions\Models\Subscription;

class SubscriptionEntitlementLifecycleService
{
    public function __construct(
        private readonly AdminAuditLogger $audit,
    ) {
    }

    /**
     * Shift unrevoked governed grants starting at or after $anchorBoundary forward by $shiftSeconds.
     */
    public function shiftGovernedGrantsForward(int $userId, Carbon $anchorBoundary, int $shiftSeconds, Carbon $now): void
    {
        if ($shiftSeconds <= 0 || ! Schema::hasTable('governed_entitlement_periods')) {
            return;
        }

        $futureGrants = DB::table('governed_entitlement_periods')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->where('period_start_at', '>=', $anchorBoundary->toDateTimeString())
            ->orderBy('period_start_at')
            ->lockForUpdate()
            ->get();

        foreach ($futureGrants as $grant) {
            $grantStart = Carbon::parse((string) $grant->period_start_at, 'UTC')->utc()->addSeconds($shiftSeconds);
            $grantEnd = Carbon::parse((string) $grant->period_end_at, 'UTC')->utc()->addSeconds($shiftSeconds);
            $this->updateGovernedGrantAndSubscription($userId, $grant, $grantStart, $grantEnd, 'scheduled', $now);
        }
    }

    /**
     * Preserve active or future governed grants when a new paid subscription (upgrade/downgrade) is activated.
     */
    public function preserveGovernedGrantsOnPaidActivation(int $userId, Carbon $paidEnd, Carbon $now): void
    {
        if (! Schema::hasTable('governed_entitlement_periods')) {
            return;
        }

        $grants = DB::table('governed_entitlement_periods')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->where('period_end_at', '>', $now->toDateTimeString())
            ->orderBy('period_start_at')
            ->lockForUpdate()
            ->get();

        if ($grants->isEmpty()) {
            return;
        }

        $cursor = $paidEnd->copy();
        foreach ($grants as $grant) {
            $grantStart = Carbon::parse((string) $grant->period_start_at, 'UTC')->utc();
            $grantEnd = Carbon::parse((string) $grant->period_end_at, 'UTC')->utc();

            if ($grantStart->lt($paidEnd)) {
                $effectiveStart = $grantStart->gt($now) ? $grantStart : $now;
                $remainingSeconds = max(0, $grantEnd->getTimestamp() - $effectiveStart->getTimestamp());
                if ($remainingSeconds <= 0) {
                    continue;
                }
                $newStart = $cursor->copy();
                $newEnd = $newStart->copy()->addSeconds($remainingSeconds);
                $this->updateGovernedGrantAndSubscription($userId, $grant, $newStart, $newEnd, 'scheduled', $now);
                $cursor = $newEnd;
            } elseif ($grantStart->lt($cursor)) {
                $durationSeconds = max(0, $grantEnd->getTimestamp() - $grantStart->getTimestamp());
                $newStart = $cursor->copy();
                $newEnd = $newStart->copy()->addSeconds($durationSeconds);
                $this->updateGovernedGrantAndSubscription($userId, $grant, $newStart, $newEnd, 'scheduled', $now);
                $cursor = $newEnd;
            } else {
                $cursor = $grantEnd->copy();
            }
        }
    }

    /**
     * Reschedule future governed grants backward after a paid period refund removes $removedSeconds.
     */
    public function rescheduleGovernedGrantsBackward(int $userId, Carbon $anchorBoundary, int $removedSeconds, Carbon $now): void
    {
        if ($removedSeconds <= 0 || ! Schema::hasTable('governed_entitlement_periods')) {
            return;
        }

        $futureGrants = DB::table('governed_entitlement_periods')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->where('period_start_at', '>=', $anchorBoundary->toDateTimeString())
            ->orderBy('period_start_at')
            ->lockForUpdate()
            ->get();

        if ($futureGrants->isEmpty()) {
            return;
        }

        $cursor = null;
        foreach ($futureGrants as $grant) {
            $grantStart = Carbon::parse((string) $grant->period_start_at, 'UTC')->utc();
            $grantEnd = Carbon::parse((string) $grant->period_end_at, 'UTC')->utc();
            $durationSeconds = max(0, $grantEnd->getTimestamp() - $grantStart->getTimestamp());

            $shiftedStart = $grantStart->copy()->subSeconds($removedSeconds);
            if ($shiftedStart->lt($now)) {
                $shiftedStart = $now->copy();
            }
            if ($cursor !== null && $shiftedStart->lt($cursor)) {
                $shiftedStart = $cursor->copy();
            }
            $shiftedEnd = $shiftedStart->copy()->addSeconds($durationSeconds);
            $status = $shiftedStart->lte($now) && $shiftedEnd->gt($now) ? 'active' : 'scheduled';

            $this->updateGovernedGrantAndSubscription($userId, $grant, $shiftedStart, $shiftedEnd, $status, $now);
            $cursor = $shiftedEnd->copy();
        }
    }

    /**
     * Revoke an applied governed complimentary/extension grant and reflow subsequent grants.
     */
    public function revokeGovernedGrant(User $actor, string $adjustmentId, string $reason): object
    {
        abort_unless(Schema::hasTable('governed_entitlement_periods'), 503, 'Governed entitlement storage is unavailable.');

        return DB::transaction(function () use ($actor, $adjustmentId, $reason): object {
            $adjustment = DB::table('subscription_adjustments')->where('id', $adjustmentId)->lockForUpdate()->first();
            abort_unless((bool) $adjustment, 404, 'Subscription adjustment not found.');
            abort_unless($adjustment->status === 'applied', 409, 'Only applied adjustments can be revoked.');

            $userId = (int) $adjustment->user_id;
            DB::table('users')->where('id', $userId)->lockForUpdate()->first();

            $grant = DB::table('governed_entitlement_periods')
                ->where('adjustment_id', $adjustmentId)
                ->lockForUpdate()
                ->first();
            abort_unless((bool) $grant, 404, 'Governed entitlement period not found.');
            abort_if($grant->revoked_at !== null, 409, 'This governed grant has already been revoked.');

            $now = now('UTC');
            $grantStart = Carbon::parse((string) $grant->period_start_at, 'UTC')->utc();
            $grantEnd = Carbon::parse((string) $grant->period_end_at, 'UTC')->utc();
            $remainingSeconds = max(0, $grantEnd->getTimestamp() - max($now->getTimestamp(), $grantStart->getTimestamp()));

            DB::table('governed_entitlement_periods')->where('id', $grant->id)->update([
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);

            if ($grant->subscription_id !== null) {
                $sub = Subscription::query()->whereKey($grant->subscription_id)->where('user_id', $userId)->lockForUpdate()->first();
                if ($sub) {
                    $sub->forceFill([
                        'status' => 'inactive',
                        'end_date' => $grantEnd->gt($now) ? $now->toDateTimeString() : $sub->end_date,
                    ])->save();
                }
            }

            if ($remainingSeconds > 0) {
                $this->rescheduleGovernedGrantsBackward($userId, $grantEnd, $remainingSeconds, $now);
            }

            $this->syncUserSubscriptionState($userId, $now);

            DB::table('subscription_adjustments')->where('id', $adjustmentId)->update([
                'status' => 'revoked',
                'review_note' => trim($reason),
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'subscriptions.adjustment.revoked', 'subscription_adjustment', $adjustmentId, [
                'status' => 'applied',
                'remaining_seconds' => $remainingSeconds,
            ], [
                'status' => 'revoked',
                'reason' => trim($reason),
            ]);

            DB::afterCommit(static fn () => SubscriptionEntitlementCache::invalidateFor($userId));

            return DB::table('subscription_adjustments')->where('id', $adjustmentId)->first();
        }, 3);
    }

    /**
     * Transactionally activate due scheduled subscriptions, expire past-due subscriptions, and sync user flag.
     *
     * @return array<string, mixed>
     */
    public function reconcileUserEntitlements(int $userId, ?User $actor = null): array
    {
        return DB::transaction(function () use ($userId, $actor): array {
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $now = now('UTC');
            $activeStatus = config('constant.SUBSCRIPTION_STATUS.ACTIVE', 'active');
            $inactiveStatus = config('constant.SUBSCRIPTION_STATUS.INACTIVE', 'inactive');

            $dueScheduled = Subscription::query()
                ->where('user_id', $userId)
                ->where('status', 'scheduled')
                ->whereNotNull('start_date')
                ->where('start_date', '<=', $now)
                ->where(function ($query) use ($now): void {
                    $query->whereNull('end_date')->orWhere('end_date', '>', $now);
                })
                ->lockForUpdate()
                ->get();

            foreach ($dueScheduled as $sub) {
                $sub->forceFill(['status' => $activeStatus])->save();
            }

            $expiredSubscriptions = Subscription::query()
                ->where('user_id', $userId)
                ->whereIn('status', [$activeStatus, 'scheduled'])
                ->whereNotNull('end_date')
                ->where('end_date', '<=', $now)
                ->lockForUpdate()
                ->get();

            foreach ($expiredSubscriptions as $sub) {
                $sub->forceFill(['status' => $inactiveStatus])->save();
            }

            if (Schema::hasTable('governed_entitlement_periods')) {
                $latestPaidEnd = Subscription::query()
                    ->where('user_id', $userId)
                    ->whereIn('status', [$activeStatus, 'scheduled'])
                    ->where(function ($query): void {
                        $query->whereNull('payment_id')->orWhere('payment_id', 'not like', 'governed:%');
                    })
                    ->whereNotNull('end_date')
                    ->where('end_date', '>', $now)
                    ->lockForUpdate()
                    ->max('end_date');

                $paidBoundary = $latestPaidEnd ? Carbon::parse((string) $latestPaidEnd, 'UTC')->utc() : null;

                $governedPeriods = DB::table('governed_entitlement_periods')
                    ->where('user_id', $userId)
                    ->orderBy('period_start_at')
                    ->lockForUpdate()
                    ->get();

                $cursor = $paidBoundary?->copy();
                foreach ($governedPeriods as $grant) {
                    $grantStart = Carbon::parse((string) $grant->period_start_at, 'UTC')->utc();
                    $grantEnd = Carbon::parse((string) $grant->period_end_at, 'UTC')->utc();

                    if ($grant->revoked_at !== null || $grantEnd->lte($now)) {
                        if ($grant->subscription_id !== null) {
                            $sub = Subscription::query()->whereKey($grant->subscription_id)->where('user_id', $userId)->lockForUpdate()->first();
                            if ($sub && $sub->status !== $inactiveStatus) {
                                $sub->forceFill(['status' => $inactiveStatus])->save();
                            }
                        }

                        continue;
                    }

                    if ($cursor !== null && $grantStart->lt($cursor)) {
                        $effectiveStart = $grantStart->gt($now) ? $grantStart : $now;
                        $remainingSeconds = max(0, $grantEnd->getTimestamp() - $effectiveStart->getTimestamp());
                        if ($remainingSeconds > 0) {
                            $newStart = $cursor->copy();
                            $newEnd = $newStart->copy()->addSeconds($remainingSeconds);
                            $this->updateGovernedGrantAndSubscription($userId, $grant, $newStart, $newEnd, 'scheduled', $now);
                            $cursor = $newEnd;
                        }
                    } else {
                        $expectedStatus = $grantStart->lte($now) ? $activeStatus : 'scheduled';
                        if ($grant->subscription_id !== null) {
                            $sub = Subscription::query()->whereKey($grant->subscription_id)->where('user_id', $userId)->lockForUpdate()->first();
                            if ($sub && $sub->status !== $expectedStatus) {
                                $sub->forceFill(['status' => $expectedStatus])->save();
                            }
                        }
                        $cursor = $grantEnd->copy();
                    }
                }
            }

            $beforeSubscribed = (bool) $user->is_subscribe;
            $afterSubscribed = $this->syncUserSubscriptionState($userId, $now);

            if ($dueScheduled->isNotEmpty() || $expiredSubscriptions->isNotEmpty() || $beforeSubscribed !== $afterSubscribed || $actor !== null) {
                DB::afterCommit(static fn () => SubscriptionEntitlementCache::invalidateFor($userId));
            }

            $activeIds = Subscription::query()
                ->where('user_id', $userId)
                ->where('status', $activeStatus)
                ->where(function ($query) use ($now): void {
                    $query->whereNull('start_date')->orWhere('start_date', '<=', $now);
                })
                ->where(function ($query) use ($now): void {
                    $query->whereNull('end_date')->orWhere('end_date', '>', $now);
                })
                ->pluck('id')
                ->all();

            $scheduledIds = Subscription::query()
                ->where('user_id', $userId)
                ->where('status', 'scheduled')
                ->pluck('id')
                ->all();

            if ($dueScheduled->isNotEmpty() || $expiredActive->isNotEmpty() || $beforeSubscribed !== $afterSubscribed || $actor !== null) {
                DB::afterCommit(static fn () => SubscriptionEntitlementCache::invalidateFor($userId));
            }

            $summary = [
                'user_id' => $userId,
                'activated_count' => $dueScheduled->count(),
                'expired_count' => $expiredActive->count(),
                'is_subscribe_before' => $beforeSubscribed,
                'is_subscribe_after' => $afterSubscribed,
                'active_subscription_ids' => $activeIds,
                'scheduled_subscription_ids' => $scheduledIds,
            ];

            if ($actor !== null) {
                $this->audit->record($actor, 'subscriptions.entitlements.reconciled', User::class, $userId, null, $summary);
            }

            return $summary;
        }, 3);
    }

    public function syncUserSubscriptionState(int $userId, ?Carbon $now = null): bool
    {
        $now ??= now('UTC');
        $activeStatus = config('constant.SUBSCRIPTION_STATUS.ACTIVE', 'active');

        $hasActive = Subscription::query()
            ->where('user_id', $userId)
            ->where('status', $activeStatus)
            ->where(function ($query) use ($now): void {
                $query->whereNull('start_date')->orWhere('start_date', '<=', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_date')->orWhere('end_date', '>', $now);
            })
            ->exists();

        User::query()->whereKey($userId)->update(['is_subscribe' => $hasActive ? 1 : 0]);

        return $hasActive;
    }

    private function updateGovernedGrantAndSubscription(int $userId, object $grant, Carbon $start, Carbon $end, string $status, Carbon $now): void
    {
        DB::table('governed_entitlement_periods')->where('id', $grant->id)->update([
            'period_start_at' => $start->toDateTimeString(),
            'period_end_at' => $end->toDateTimeString(),
            'updated_at' => $now,
        ]);

        if ($grant->subscription_id !== null) {
            Subscription::query()
                ->whereKey($grant->subscription_id)
                ->where('user_id', $userId)
                ->whereIn('status', ['active', 'scheduled'])
                ->update([
                    'start_date' => $start->toDateTimeString(),
                    'end_date' => $end->toDateTimeString(),
                    'status' => $status,
                    'updated_at' => $now,
                ]);
        }
    }
}
