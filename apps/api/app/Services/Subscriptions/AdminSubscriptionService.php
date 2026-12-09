<?php

namespace App\Services\Subscriptions;

use App\Contracts\Repositories\SubscriptionRepositoryInterface;
use App\Contracts\Services\AdminSubscriptionServiceInterface;
use App\Models\User;
use App\Services\Payments\SubscriptionCancellationService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Coupon\Models\Coupon;
use Modules\Subscriptions\Models\Plan;

final class AdminSubscriptionService implements AdminSubscriptionServiceInterface
{
    public function __construct(
        private readonly SubscriptionRepositoryInterface $repository,
        private readonly SubscriptionCancellationService $cancellationService,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listPlans(array $filters): LengthAwarePaginator
    {
        $page = $this->repository->paginatePlans($filters);
        $page->getCollection()->transform(function (Plan $plan): Plan {
            $plan->setAttribute('entitlements', $this->planLimits($plan));
            $regionalPrices = $this->regionalPricePayload($plan);
            $plan->unsetRelation('regionalPrices')->setAttribute('regional_prices', $regionalPrices);

            return $plan;
        });

        return $page;
    }

    public function createPlan(User $actor, array $data): Plan
    {
        $this->validatePrimaryPricePrecision($data['price']);
        $this->validateRegionalPricePrecision($data['regional_prices'] ?? []);
        if (isset($data['name_translations'])) {
            $data['name_translations'] = array_filter($data['name_translations'], static fn ($value): bool => is_string($value) && trim($value) !== '');
        }
        $data['identifier'] = $data['identifier'] ?? Str::slug($data['name']).'-'.Str::lower(Str::random(6));
        $data['status'] = (bool) ($data['status'] ?? false);
        $limits = $data['limits'] ?? null;
        $regionalPrices = $data['regional_prices'] ?? [];
        unset($data['limits'], $data['regional_prices']);

        return DB::transaction(function () use ($actor, $data, $limits, $regionalPrices): Plan {
            $plan = $this->repository->createPlan($data);
            $plan->forceFill(['created_by' => $actor->getKey()])->save();
            if ($limits !== null) {
                $this->syncPlanLimits($plan, $limits);
            }
            $this->syncRegionalPrices($plan, $regionalPrices);
            $plan->load(['planLimitation.limitation_data', 'regionalPrices']);
            $plan->setAttribute('entitlements', $this->planLimits($plan));
            $regionalPricePayload = $this->regionalPricePayload($plan);
            $plan->unsetRelation('regionalPrices')->setAttribute('regional_prices', $regionalPricePayload);
            $this->audit->record($actor, 'subscription.plan.created', 'plan', (int) $plan->id, null, $this->snapshot($plan));

            return $plan;
        });
    }

    public function updatePlan(User $actor, Plan $plan, array $data): Plan
    {
        if (isset($data['name_translations'])) {
            $data['name_translations'] = array_filter($data['name_translations'], static fn ($value): bool => is_string($value) && trim($value) !== '');
        }
        if (array_key_exists('price', $data)) {
            $this->validatePrimaryPricePrecision($data['price']);
        }
        $this->validateRegionalPricePrecision($data['regional_prices'] ?? []);
        $limits = $data['limits'] ?? null;
        $regionalPrices = $data['regional_prices'] ?? null;
        unset($data['limits'], $data['regional_prices']);

        $plan = DB::transaction(function () use ($actor, $data, $limits, $regionalPrices, $plan): Plan {
            $locked = $this->repository->findPlanForUpdate($plan->id);
            $before = $this->snapshot($locked);
            $locked->fill($data);
            $locked->forceFill(['updated_by' => $actor->getKey()])->save();
            if ($limits !== null) {
                $this->syncPlanLimits($locked, $limits);
            }
            if ($regionalPrices !== null) {
                $this->syncRegionalPrices($locked, $regionalPrices);
            }
            $locked->load('regionalPrices');
            $this->audit->record($actor, 'subscription.plan.updated', 'plan', (int) $locked->id, $before, $this->snapshot($locked));

            return $locked;
        });

        $fresh = $plan->fresh()->load(['planLimitation.limitation_data', 'regionalPrices']);
        $fresh->setAttribute('entitlements', $this->planLimits($fresh));
        $regionalPricesPayload = $this->regionalPricePayload($fresh);
        $fresh->unsetRelation('regionalPrices')->setAttribute('regional_prices', $regionalPricesPayload);

        return $fresh;
    }

    public function pricingOptions(): array
    {
        return [
            'countries' => $this->repository->getCountriesForPricing()
                ->map(static fn ($row): array => ['code' => strtoupper($row->code), 'name' => $row->name])
                ->values(),
            'currencies' => $this->repository->getCurrenciesForPricing()
                ->map(static fn ($row): array => [
                    'code' => strtoupper($row->currency_code),
                    'name' => $row->currency_name,
                    'decimal_places' => (int) $row->no_of_decimal,
                ])
                ->values(),
        ];
    }

    public function archivePlan(User $actor, Plan $plan): Plan
    {
        abort_if(! $plan->status, 409, 'This plan is already archived.');
        $before = $this->snapshot($plan);
        $plan->forceFill(['status' => false, 'updated_by' => $actor->getKey()])->save();
        $this->audit->record($actor, 'subscription.plan.archived', 'plan', (int) $plan->id, $before, $this->snapshot($plan));

        return $plan->fresh();
    }

    public function subscribers(array $filters): LengthAwarePaginator
    {
        return $this->repository->paginateSubscribers($filters);
    }

    public function subscriberDetail(int $subscriptionId): array
    {
        $record = $this->repository->findSubscriberDetailOrFail($subscriptionId);
        $userName = trim(implode(' ', array_filter([
            $record->user?->first_name,
            $record->user?->last_name,
        ])));

        return [
            'subscription' => $record->only(array_values(array_filter([
                'id', 'user_id', 'plan_id', 'name', 'identifier', 'status',
                Schema::hasColumn('subscriptions', 'cancel_at_period_end') ? 'cancel_at_period_end' : null,
                Schema::hasColumn('subscriptions', 'cancelled_at') ? 'cancelled_at' : null,
                Schema::hasColumn('subscriptions', 'cancellation_reason') ? 'cancellation_reason' : null,
                'start_date', 'end_date', 'amount', 'discount_percentage', 'tax_amount',
                'total_amount', 'duration', 'type', 'level', 'is_trial', 'is_manual', 'created_at',
            ]))),
            'user' => $record->user ? [
                'id' => (int) $record->user->id,
                'email' => $record->user->email,
                'name' => $userName !== '' ? $userName : $record->user->email,
            ] : null,
            'entitlements' => $record->plan ? $this->planLimits($record->plan) : [],
        ];
    }

    public function trialPolicies(): Collection
    {
        return $this->repository->listTrialPolicies();
    }

    public function storeTrialPolicy(User $actor, array $data): object
    {
        abort_if(
            (bool) ($data['requires_payment_method'] ?? false),
            422,
            'Payment-method-required trial policies are disabled because international SetupIntent enrollment is inactive.'
        );
        $now = now();
        $allowedCountries = isset($data['allowed_country_codes'])
            ? json_encode(array_values(array_unique(array_map('strtoupper', $data['allowed_country_codes']))), JSON_THROW_ON_ERROR)
            : null;

        $id = $this->repository->insertTrialPolicy([
            'name' => trim($data['name']),
            'plan_id' => $data['plan_id'] ?? null,
            'trial_days' => (int) $data['trial_days'],
            'eligibility_rule' => $data['eligibility_rule'] ?? 'new_subscribers',
            'requires_payment_method' => false,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'allowed_country_codes' => $allowedCountries,
            'max_redemptions' => $data['max_redemptions'] ?? null,
            'per_user_limit' => (int) ($data['per_user_limit'] ?? 1),
            'description' => $data['description'] ?? null,
            'created_by' => $actor->getKey(),
            'updated_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $policy = $this->repository->findTrialPolicyById($id);
        $this->audit->record($actor, 'subscription.trial_policy.created', 'trial_policy', $id, null, (array) $policy);

        return $policy;
    }

    public function updateTrialPolicy(User $actor, int $policyId, array $data): object
    {
        abort_if(
            array_key_exists('requires_payment_method', $data) && (bool) $data['requires_payment_method'],
            422,
            'Payment-method-required trial policies are disabled because international SetupIntent enrollment is inactive.'
        );

        return DB::transaction(function () use ($actor, $policyId, $data): object {
            $existing = $this->repository->findTrialPolicyById($policyId, true);
            abort_if(! $existing, 404);
            $before = (array) $existing;

            $payload = array_filter([
                'name' => isset($data['name']) ? trim($data['name']) : null,
                'plan_id' => array_key_exists('plan_id', $data) ? $data['plan_id'] : null,
                'trial_days' => array_key_exists('trial_days', $data) ? (int) $data['trial_days'] : null,
                'eligibility_rule' => $data['eligibility_rule'] ?? null,
                'requires_payment_method' => array_key_exists('requires_payment_method', $data) ? (bool) $data['requires_payment_method'] : null,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null,
                'description' => array_key_exists('description', $data) ? $data['description'] : null,
            ], static fn ($value): bool => $value !== null);

            if (array_key_exists('plan_id', $data) && $data['plan_id'] === null) {
                $payload['plan_id'] = null;
            }
            if (array_key_exists('description', $data) && $data['description'] === null) {
                $payload['description'] = null;
            }
            if (array_key_exists('allowed_country_codes', $data)) {
                $payload['allowed_country_codes'] = $data['allowed_country_codes'] !== null
                    ? json_encode(array_values(array_unique(array_map('strtoupper', $data['allowed_country_codes']))), JSON_THROW_ON_ERROR)
                    : null;
            }
            if (array_key_exists('max_redemptions', $data)) {
                $payload['max_redemptions'] = $data['max_redemptions'];
            }
            if (array_key_exists('per_user_limit', $data)) {
                $payload['per_user_limit'] = (int) $data['per_user_limit'];
            }

            $payload['updated_by'] = $actor->getKey();
            $payload['updated_at'] = now();

            $this->repository->updateTrialPolicy($policyId, $payload);
            $fresh = $this->repository->findTrialPolicyById($policyId);
            $this->audit->record($actor, 'subscription.trial_policy.updated', 'trial_policy', $policyId, $before, (array) $fresh);

            return $fresh;
        });
    }

    public function cancelAtPeriodEnd(User $actor, int $subscriptionId, ?string $reason): array
    {
        abort_unless(
            Schema::hasColumn('subscriptions', 'cancel_at_period_end'),
            422,
            'Subscription cancellation scheduling is not supported by the current schema.'
        );

        $snapshot = $this->repository->findSubscriptionOrFail($subscriptionId);
        if ((bool) $snapshot->cancel_at_period_end || $snapshot->status === 'cancelled') {
            return [
                'data' => $snapshot,
                'provider_sync' => null,
                'message' => 'Subscription is already scheduled for cancellation.',
            ];
        }

        $syncResult = $this->cancellationService->syncProviderCancelAtPeriodEnd($snapshot);
        $providerSync = $syncResult['mode'].($syncResult['provider'] ? ':'.$syncResult['provider'] : '');

        $result = DB::transaction(function () use ($actor, $subscriptionId, $reason, $providerSync): array {
            $locked = $this->repository->findSubscriptionOrFail($subscriptionId, true);

            if ((bool) $locked->cancel_at_period_end || $locked->status === 'cancelled') {
                return ['subscription' => $locked, 'changed' => false, 'provider_sync' => null];
            }

            $before = $locked->only(['status', 'cancel_at_period_end']);

            $locked->forceFill([
                'cancel_at_period_end' => true,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'updated_by' => $actor->getKey(),
            ])->save();

            $after = $locked->only(array_values(array_filter([
                'status',
                'cancel_at_period_end',
                Schema::hasColumn('subscriptions', 'cancelled_at') ? 'cancelled_at' : null,
                Schema::hasColumn('subscriptions', 'cancellation_reason') ? 'cancellation_reason' : null,
            ])));
            $after['provider_sync'] = $providerSync;

            $this->audit->record($actor, 'subscription.subscriber.cancel_at_period_end', 'subscription', (int) $locked->id, $before, $after);

            return ['subscription' => $locked->fresh(), 'changed' => true, 'provider_sync' => $providerSync];
        });

        return [
            'data' => $result['subscription'],
            'provider_sync' => $result['provider_sync'],
            'message' => $result['changed']
                ? 'Subscription scheduled for cancellation at the end of the current billing period.'
                : 'Subscription is already scheduled for cancellation.',
        ];
    }

    public function performance(User $actor): Collection
    {
        $includeFinancials = ExplicitPermission::allows($actor, Permissions::FINANCE_PAYMENTS_VIEW);
        $plans = $this->repository->listPlansWithActiveCount();
        $revenueByPlan = $includeFinancials ? $this->repository->getPaidRevenueByPlan() : [];

        return $plans->map(function (Plan $plan) use ($revenueByPlan, $includeFinancials): array {
            $row = [
                'id' => $plan->id,
                'name' => $plan->name,
                'identifier' => $plan->identifier,
                'price' => $plan->price,
                'duration' => $plan->duration,
                'duration_value' => $plan->duration_value,
                'level' => $plan->level,
                'status' => (bool) $plan->status,
                'active_subscribers' => (int) $plan->active_subscribers_count,
            ];

            if ($includeFinancials) {
                $currencyGroups = $revenueByPlan[$plan->id] ?? collect();
                $row['paid_transactions'] = (int) $currencyGroups->sum('paid_transactions');
                $row['revenue_by_currency'] = $currencyGroups->mapWithKeys(fn ($entry) => [($entry->currency_code ?: 'UNRECORDED') => round((float) $entry->gross_revenue, 2)]);
            }

            return $row;
        });
    }

    public function simulate(array $data): array
    {
        $plan = $this->repository->findPlanWithLimitationsOrFail((int) $data['plan_id']);
        $limits = collect($plan->planLimitation)->keyBy(fn ($item) => $item->limitation_slug ?: $item->limitation_data?->slug);
        $limitValue = static function (string $slug) use ($limits): ?int {
            $entry = $limits->get($slug);
            if (! $entry || ! (bool) $entry->limitation_value) {
                return null;
            }
            $value = json_decode((string) $entry->limit, true);

            return is_array($value) ? (int) ($value['value'] ?? 0) : (is_numeric($value) ? (int) $value : null);
        };
        $levelOk = $plan->status && (int) $plan->level >= (int) $data['required_plan_level'];
        $checks = [
            'plan_active' => (bool) $plan->status,
            'content_plan_level' => $levelOk,
            'profiles' => (int) ($data['profile_count'] ?? 1) <= ($limitValue('profile-limit') ?? 1),
            'devices' => (int) ($data['device_count'] ?? 1) <= ($limitValue('device-limit') ?? 1),
            'simultaneous_streams' => (int) ($data['stream_count'] ?? 1) <= ($limitValue('simultaneous-streams') ?? 1),
            'video_quality' => $limitValue('max-video-quality') === null || (int) ($data['requested_video_quality'] ?? 720) <= $limitValue('max-video-quality'),
        ];

        return ['eligible' => ! in_array(false, $checks, true), 'checks' => $checks];
    }

    public function coupons(array $filters): LengthAwarePaginator
    {
        return $this->repository->paginateCoupons($filters);
    }

    public function storeCoupon(User $actor, array $data): Coupon
    {
        $data['status'] = (bool) ($data['status'] ?? false);
        $data['start_date'] = $data['start_date'] ?? now()->toDateString();

        $coupon = DB::transaction(function () use ($actor, $data): Coupon {
            $plans = $data['subscription_plan_ids'];
            unset($data['subscription_plan_ids']);
            $coupon = $this->repository->createCoupon($data);
            $coupon->forceFill(['created_by' => $actor->getKey()])->save();
            $coupon->subscriptionPlans()->sync($plans);
            $this->audit->record($actor, 'subscription.coupon.created', 'coupon', (int) $coupon->id, null, $coupon->only(['code', 'discount', 'discount_type', 'max_redemptions', 'per_user_limit', 'status']));

            return $coupon;
        });

        return $coupon->load('subscriptionPlans:id,name,identifier');
    }

    public function updateCoupon(User $actor, Coupon $coupon, array $data): Coupon
    {
        $updated = DB::transaction(function () use ($actor, $data, $coupon): Coupon {
            $locked = $this->repository->findCouponForUpdate((int) $coupon->id);
            $before = $locked->only(['code', 'discount', 'discount_type', 'max_redemptions', 'per_user_limit', 'start_date', 'expire_date', 'status']);
            $plans = $data['subscription_plan_ids'] ?? null;
            unset($data['subscription_plan_ids']);
            $locked->fill($data);
            $locked->forceFill(['updated_by' => $actor->getKey()])->save();
            if ($plans !== null) {
                $locked->subscriptionPlans()->sync($plans);
            }
            $this->audit->record($actor, 'subscription.coupon.updated', 'coupon', (int) $locked->id, $before, $locked->only(['code', 'discount', 'discount_type', 'max_redemptions', 'per_user_limit', 'start_date', 'expire_date', 'status']));

            return $locked;
        });

        return $updated->load('subscriptionPlans:id,name,identifier');
    }

    public function archiveCoupon(User $actor, Coupon $coupon): Coupon
    {
        abort_if(! $coupon->status, 409, 'This coupon is already inactive.');
        $before = $coupon->only(['code', 'discount', 'discount_type', 'status']);
        $coupon->forceFill(['status' => false, 'updated_by' => $actor->getKey()])->save();
        $this->audit->record($actor, 'subscription.coupon.archived', 'coupon', (int) $coupon->id, $before, $coupon->only(['code', 'discount', 'discount_type', 'status']));

        return $coupon->fresh();
    }

    private function snapshot(Plan $plan): array
    {
        return array_merge($plan->only(['name', 'name_translations', 'identifier', 'price', 'level', 'duration', 'duration_value', 'trial_days', 'description', 'status']), [
            'entitlements' => $this->planLimits($plan),
            'regional_prices' => $plan->regionalPrices()->get(['country_code', 'currency_code', 'amount'])
                ->map(static fn ($price): array => ['country_code' => $price->country_code, 'currency_code' => $price->currency_code, 'amount' => (float) $price->amount])->values()->all(),
        ]);
    }

    private function regionalPricePayload(Plan $plan): array
    {
        return $plan->regionalPrices->map(static fn ($price): array => [
            'country_code' => $price->country_code,
            'currency_code' => $price->currency_code,
            'amount' => (float) $price->amount,
        ])->values()->all();
    }

    private function syncRegionalPrices(Plan $plan, array $prices): void
    {
        $countryCodes = collect($prices)->pluck('country_code')->all();
        $query = $plan->regionalPrices();
        if ($countryCodes === []) {
            $query->delete();

            return;
        }

        $query->whereNotIn('country_code', $countryCodes)->delete();
        foreach ($prices as $price) {
            $plan->regionalPrices()->updateOrCreate(
                ['country_code' => $price['country_code']],
                ['currency_code' => $price['currency_code'], 'amount' => $price['amount']],
            );
        }
    }

    private function validateRegionalPricePrecision(array $prices): void
    {
        foreach ($prices as $price) {
            $decimalPlaces = $this->repository->getCurrencyDecimalPlaces((string) $price['currency_code']);
            if ($decimalPlaces === 0 && preg_match('/^\d+(?:\.0+)?$/', (string) $price['amount']) !== 1) {
                abort(422, 'Zero-decimal currencies require whole-number regional prices.');
            }
        }
    }

    private function validatePrimaryPricePrecision(mixed $amount): void
    {
        $currencyCode = strtoupper((string) (GetcurrentCurrency() ?: 'USD'));
        $decimalPlaces = $this->repository->getCurrencyDecimalPlaces($currencyCode);
        if ($decimalPlaces === null) {
            return;
        }

        if (! in_array($decimalPlaces, [0, 2], true)) {
            abort(422, 'The configured primary currency precision is not supported by the payment providers.');
        }

        $pattern = $decimalPlaces === 0 ? '/^\d+(?:\.0+)?$/' : '/^\d+(?:\.\d{1,2})?$/';
        if (preg_match($pattern, (string) $amount) !== 1) {
            abort(422, 'The plan price does not match the configured primary currency precision.');
        }
    }

    private function planLimits(Plan $plan): array
    {
        $limits = [];
        foreach ($plan->planLimitation as $mapping) {
            $slug = $mapping->limitation_slug ?: $mapping->limitation_data?->slug;
            if (! $slug) {
                continue;
            }
            $value = $mapping->limit;
            $decoded = is_string($value) ? json_decode($value, true) : null;
            if (is_array($decoded)) {
                $value = $decoded['value'] ?? $decoded;
            }
            $limits[$slug] = (int) $mapping->limitation_value === 1 && is_numeric($value) ? (int) $value : null;
        }

        return $limits;
    }

    private function syncPlanLimits(Plan $plan, array $limits): void
    {
        $fields = [
            'device_limit' => 'device-limit',
            'profile_limit' => 'profile-limit',
            'simultaneous_streams' => 'simultaneous-streams',
            'max_video_quality' => 'max-video-quality',
        ];
        foreach ($fields as $input => $slug) {
            if (! array_key_exists($input, $limits)) {
                continue;
            }
            $definition = $this->repository->getPlanLimitationBySlug($slug);
            abort_unless($definition, 409, "Plan limitation {$slug} is not installed.");
            $value = $limits[$input] === null ? null : (int) $limits[$input];
            $this->repository->upsertPlanLimitationMapping((int) $plan->id, (int) $definition->id, [
                'limitation_slug' => $slug,
                'limitation_value' => $value === null ? 0 : 1,
                'limit' => $value === null ? null : (string) $value,
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        }
    }
}
