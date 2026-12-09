<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\Coupon\Models\Coupon;
use Modules\Subscriptions\Models\Plan;

interface AdminSubscriptionServiceInterface
{
    public function listPlans(array $filters): LengthAwarePaginator;

    public function createPlan(User $actor, array $data): Plan;

    public function updatePlan(User $actor, Plan $plan, array $data): Plan;

    public function pricingOptions(): array;

    public function archivePlan(User $actor, Plan $plan): Plan;

    public function subscribers(array $filters): LengthAwarePaginator;

    public function subscriberDetail(int $subscriptionId): array;

    public function trialPolicies(): Collection;

    public function storeTrialPolicy(User $actor, array $data): object;

    public function updateTrialPolicy(User $actor, int $policyId, array $data): object;

    public function cancelAtPeriodEnd(User $actor, int $subscriptionId, ?string $reason): array;

    public function performance(User $actor): Collection;

    public function simulate(array $data): array;

    public function coupons(array $filters): LengthAwarePaginator;

    public function storeCoupon(User $actor, array $data): Coupon;

    public function updateCoupon(User $actor, Coupon $coupon, array $data): Coupon;

    public function archiveCoupon(User $actor, Coupon $coupon): Coupon;
}
