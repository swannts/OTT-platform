<?php

namespace App\Services\Subscriptions;

use App\Contracts\Repositories\SubscriptionOpsRepositoryInterface;
use App\Contracts\Services\AdminSubscriptionOpsServiceInterface;
use App\Models\User;
use App\Services\Cache\SubscriptionEntitlementCache;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Transformers\PlanlimitationMappingResource;

final class AdminSubscriptionOpsService implements AdminSubscriptionOpsServiceInterface
{
    public function __construct(
        private readonly SubscriptionOpsRepositoryInterface $repository,
        private readonly SubscriptionEntitlementLifecycleService $entitlementLifecycle,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function adjustments(?string $status): LengthAwarePaginator
    {
        return $this->repository->paginateAdjustments($status);
    }

    public function requestAdjustment(User $actor, array $data): array
    {
        if (empty($data['subscription_id']) && empty($data['plan_id'])) {
            abort(422, 'Either subscription_id or plan_id is required.');
        }

        if (! empty($data['subscription_id'])) {
            $ownedActive = $this->repository->ownsActiveSubscription((int) $data['subscription_id'], (int) $data['user_id']);
            abort_unless($ownedActive, 422, 'Target subscription must belong to the customer and be currently active.');
        }

        $existing = $this->repository->findAdjustmentByIdempotencyKey($data['idempotency_key']);
        if ($existing) {
            $sameRequest = (int) $existing->submitted_by === (int) $actor->getKey()
                && (int) $existing->user_id === (int) $data['user_id']
                && (int) ($existing->subscription_id ?? 0) === (int) ($data['subscription_id'] ?? 0)
                && (int) ($existing->plan_id ?? 0) === (int) ($data['plan_id'] ?? 0)
                && $existing->adjustment_type === $data['adjustment_type']
                && (int) $existing->days === (int) $data['days']
                && $existing->reason === trim($data['reason']);
            abort_unless($sameRequest, 409, 'This idempotency key is already assigned to a different adjustment request.');

            return ['data' => $existing, 'status_code' => 200];
        }

        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertAdjustment([
            'id' => $id,
            'user_id' => (int) $data['user_id'],
            'subscription_id' => $data['subscription_id'] ?? null,
            'plan_id' => $data['plan_id'] ?? null,
            'adjustment_type' => $data['adjustment_type'],
            'days' => (int) $data['days'],
            'reason' => trim($data['reason']),
            'status' => 'pending_approval',
            'submitted_by' => $actor->getKey(),
            'idempotency_key' => $data['idempotency_key'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'subscriptions.adjustment.requested', 'subscription_adjustment', $id, null, $data);

        return ['data' => $this->repository->findAdjustmentById($id), 'status_code' => 201];
    }

    public function reviewAdjustment(User $actor, string $adjustmentId, array $data): object
    {
        return DB::transaction(function () use ($adjustmentId, $data, $actor): object {
            $row = $this->repository->findAdjustmentById($adjustmentId, true);
            abort_unless((bool) $row, 404);
            abort_if((int) $row->submitted_by === (int) $actor->getKey(), 403, 'Independent approver required.');
            abort_unless($row->status === 'pending_approval', 409, 'Adjustment is not awaiting approval.');

            $now = now('UTC');
            if ($data['decision'] === 'reject') {
                $this->repository->updateAdjustment($adjustmentId, [
                    'status' => 'rejected',
                    'reviewed_by' => $actor->getKey(),
                    'reviewed_at' => $now,
                    'review_note' => trim($data['note']),
                    'updated_at' => $now,
                ]);
                $this->audit->record($actor, 'subscriptions.adjustment.rejected', 'subscription_adjustment', $adjustmentId, ['status' => 'pending_approval'], ['status' => 'rejected']);

                return $this->repository->findAdjustmentById($adjustmentId);
            }

            $this->repository->lockUser((int) $row->user_id);

            $plan = $row->plan_id ? $this->repository->findPlanOrFail((int) $row->plan_id) : null;
            if (! $plan && $row->subscription_id) {
                $sourceSub = $this->repository->findOwnedSubscriptionForUpdate((int) $row->subscription_id, (int) $row->user_id);
                $plan = $this->repository->findPlanOrFail((int) $sourceSub->plan_id);
            }
            abort_unless((bool) $plan, 422, 'A valid plan or source subscription is required.');

            $latestActive = $this->repository->findLatestActiveOrScheduledSubscriptionForUpdate((int) $row->user_id, $now);
            $effectiveStart = $latestActive && $latestActive->end_date
                ? Carbon::parse($latestActive->end_date, 'UTC')
                : $now;
            $effectiveEnd = $effectiveStart->copy()->addDays((int) $row->days);
            $isImmediatelyActive = $effectiveStart->lte($now);
            $planLimitations = PlanlimitationMappingResource::collection($plan->planLimitation);

            $governedSub = $this->repository->createSubscription([
                'plan_id' => $plan->id,
                'user_id' => $row->user_id,
                'name' => $plan->name.' (Governed '.$row->adjustment_type.')',
                'identifier' => 'governed:'.$row->adjustment_type.':'.$row->id,
                'type' => 'day',
                'duration' => (string) $row->days,
                'level' => $plan->level ?? 1,
                'plan_type' => json_encode($planLimitations),
                'amount' => 0,
                'total_amount' => 0,
                'status' => $isImmediatelyActive ? 'active' : 'scheduled',
                'is_trial' => 0,
                'start_date' => $effectiveStart,
                'end_date' => $effectiveEnd,
                'payment_id' => null,
            ]);

            $this->repository->insertGovernedEntitlementPeriod([
                'id' => (string) Str::uuid7(),
                'adjustment_id' => $row->id,
                'user_id' => $row->user_id,
                'subscription_id' => $governedSub->id,
                'grant_type' => $row->adjustment_type,
                'duration_seconds' => (int) $row->days * 86400,
                'period_start_at' => $effectiveStart,
                'period_end_at' => $effectiveEnd,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($isImmediatelyActive) {
                $this->repository->markUserSubscribed((int) $row->user_id);
            }

            DB::afterCommit(static fn () => SubscriptionEntitlementCache::invalidateFor((int) $row->user_id));

            $this->repository->updateAdjustment($adjustmentId, [
                'status' => 'applied',
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => $now,
                'applied_at' => $now,
                'review_note' => trim($data['note']),
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'subscriptions.adjustment.applied', 'subscription_adjustment', $adjustmentId, ['status' => 'pending_approval'], ['status' => 'applied', 'days' => (int) $row->days]);

            return $this->repository->findAdjustmentById($adjustmentId);
        }, 3);
    }

    public function revokeAdjustment(User $actor, string $adjustmentId, string $reason): object
    {
        return $this->entitlementLifecycle->revokeGovernedGrant($actor, $adjustmentId, $reason);
    }

    public function reconcileCustomer(User $actor, int $customerId): array
    {
        return $this->entitlementLifecycle->reconcileUserEntitlements($customerId, $actor);
    }

    public function extendPpvRental(User $actor, int $ppvId, array $data): PayPerView
    {
        return DB::transaction(function () use ($ppvId, $data, $actor): PayPerView {
            $ppv = $this->repository->findPpvForUpdate($ppvId);
            abort_if($this->repository->isPpvRevoked($ppv->id), 409, 'Refunded or revoked PPV rentals cannot be extended.');

            $now = now('UTC');
            $before = ['view_expiry_date' => $ppv->view_expiry_date, 'access_duration' => $ppv->access_duration];
            if ($ppv->first_play_date !== null && (int) ($ppv->access_duration ?? 0) > 0) {
                $firstPlay = Carbon::parse($ppv->first_play_date);
                $currentEnd = $firstPlay->copy()->addDays((int) $ppv->access_duration);
                $newDuration = $currentEnd->isFuture()
                    ? (int) $ppv->access_duration + (int) $data['days']
                    : (int) ceil($firstPlay->floatDiffInDays($now)) + (int) $data['days'];
                $ppv->forceFill(['access_duration' => $newDuration])->save();
            } else {
                $base = $ppv->view_expiry_date && Carbon::parse($ppv->view_expiry_date)->isFuture()
                    ? Carbon::parse($ppv->view_expiry_date)
                    : $now;
                $ppv->forceFill(['view_expiry_date' => $base->copy()->addDays((int) $data['days'])])->save();
            }

            $this->audit->record($actor, 'ppv.rental.extended', PayPerView::class, $ppv->id, $before, [
                'view_expiry_date' => $ppv->view_expiry_date,
                'access_duration' => $ppv->access_duration,
                'reason' => trim($data['reason']),
            ]);

            return $ppv->fresh();
        }, 3);
    }

    public function ppvRevenueReport(): LengthAwarePaginator
    {
        return $this->repository->paginatePpvRevenue();
    }

    public function submitSupportSurvey(User $actor, int $ticketId, array $data): void
    {
        $row = $this->repository->findCustomerTicket($ticketId, $actor->getKey());
        abort_unless((bool) $row, 404);

        $now = now('UTC');
        $this->repository->upsertSupportSurvey($ticketId, [
            'id' => (string) Str::uuid7(),
            'rating' => (int) $data['rating'],
            'feedback' => $data['feedback'] ?? null,
            'submitted_at' => $now,
            'updated_at' => $now,
            'created_at' => $now,
        ]);
    }
}
