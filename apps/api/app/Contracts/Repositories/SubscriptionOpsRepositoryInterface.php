<?php

namespace App\Contracts\Repositories;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;

interface SubscriptionOpsRepositoryInterface
{
    public function paginateAdjustments(?string $status, int $perPage = 25): LengthAwarePaginator;

    public function ownsActiveSubscription(int $subscriptionId, int $userId): bool;

    public function findAdjustmentByIdempotencyKey(string $idempotencyKey): ?object;

    public function insertAdjustment(array $attributes): void;

    public function findAdjustmentById(string $adjustmentId, bool $lock = false): ?object;

    public function updateAdjustment(string $adjustmentId, array $attributes): void;

    public function lockUser(int $userId): User;

    public function findPlanOrFail(int $planId): Plan;

    public function findOwnedSubscriptionForUpdate(int $subscriptionId, int $userId): Subscription;

    public function findLatestActiveOrScheduledSubscriptionForUpdate(int $userId, Carbon $now): ?Subscription;

    public function createSubscription(array $attributes): Subscription;

    public function insertGovernedEntitlementPeriod(array $attributes): void;

    public function markUserSubscribed(int $userId): void;

    public function findPpvForUpdate(int $ppvId): PayPerView;

    public function isPpvRevoked(int $ppvId): bool;

    public function paginatePpvRevenue(int $perPage = 25): LengthAwarePaginator;

    public function findCustomerTicket(int $ticketId, int|string $customerId): ?object;

    public function upsertSupportSurvey(int $ticketId, array $values): void;
}
