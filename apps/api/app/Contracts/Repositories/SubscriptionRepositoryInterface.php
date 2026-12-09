<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Modules\Coupon\Models\Coupon;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;

interface SubscriptionRepositoryInterface
{
    public function paginatePlans(array $filters): LengthAwarePaginator;

    public function createPlan(array $attributes): Plan;

    public function findPlanForUpdate(int $planId): Plan;

    public function getCountriesForPricing(): Collection;

    public function getCurrenciesForPricing(): Collection;

    public function paginateSubscribers(array $filters): LengthAwarePaginator;

    public function findSubscriberDetailOrFail(int $subscriptionId): Subscription;

    public function listTrialPolicies(): Collection;

    public function insertTrialPolicy(array $attributes): int;

    public function findTrialPolicyById(int $id, bool $lock = false): ?object;

    public function updateTrialPolicy(int $id, array $attributes): void;

    public function findSubscriptionOrFail(int $subscriptionId, bool $lock = false): Subscription;

    public function listPlansWithActiveCount(): EloquentCollection;

    public function getPaidRevenueByPlan(): Collection;

    public function findPlanWithLimitationsOrFail(int $planId): Plan;

    public function paginateCoupons(array $filters): LengthAwarePaginator;

    public function createCoupon(array $attributes): Coupon;

    public function findCouponForUpdate(int $couponId): Coupon;

    public function getCurrencyDecimalPlaces(string $currencyCode): ?int;

    public function getPlanLimitationBySlug(string $slug): ?object;

    public function upsertPlanLimitationMapping(int $planId, int $limitationId, array $values): void;
}
