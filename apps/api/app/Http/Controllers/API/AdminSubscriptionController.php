<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\VerifiedPayment;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Models\SubscriptionTransactions;
use Modules\Coupon\Models\Coupon;
use Stripe\StripeClient;

class AdminSubscriptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.view'), 403);
        $query = Plan::query()->with(['planLimitation.limitation_data', 'regionalPrices'])->withCount('subscriptions');
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$search}%")
                ->orWhere('identifier', 'like', "%{$search}%"));
        }
        if ($request->input('status') === 'active') $query->where('status', 1);
        if ($request->input('status') === 'archived') $query->where('status', 0);

        $page = $query->orderByDesc('updated_at')->paginate(min(max($request->integer('per_page', 25), 1), 100));
        $page->getCollection()->transform(function (Plan $plan): Plan {
            $plan->setAttribute('entitlements', $this->planLimits($plan));
            $regionalPrices = $this->regionalPricePayload($plan);
            $plan->unsetRelation('regionalPrices')->setAttribute('regional_prices', $regionalPrices);
            return $plan;
        });
        return response()->json($page);
    }

    public function store(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.plans.create'), 403);
        if ($request->exists('trial_days')) abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.trials.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_translations' => ['sometimes', 'array:en,bn'],
            'name_translations.en' => ['nullable', 'string', 'max:120'],
            'name_translations.bn' => ['nullable', 'string', 'max:120'],
            'identifier' => ['sometimes', 'nullable', 'string', 'max:120', 'alpha_dash', 'unique:plan,identifier'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'level' => ['required', 'integer', 'min:0', 'max:10000'],
            'duration' => ['required', 'in:day,week,month,year'],
            'duration_value' => ['required', 'integer', 'min:1', 'max:120'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:90'],
            'limits' => ['sometimes', 'array'],
            'limits.device_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'limits.profile_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'limits.simultaneous_streams' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10'],
            'limits.max_video_quality' => ['sometimes', 'nullable', 'integer', 'in:480,720,1080,1440,2160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => ['sometimes', 'boolean'],
            'regional_prices' => ['sometimes', 'array', 'max:250'],
            'regional_prices.*.country_code' => ['required', 'string', 'regex:/^[A-Z]{2}$/', 'distinct', Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at'))],
            'regional_prices.*.currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/', Rule::exists('currencies', 'currency_code')->where(fn ($query) => $query->whereNull('deleted_at')->whereIn('no_of_decimal', [0, 2]))],
            'regional_prices.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
        ]);
        $this->validatePrimaryPricePrecision($data['price']);
        $this->validateRegionalPricePrecision($data['regional_prices'] ?? []);
        if (isset($data['name_translations'])) {
            $data['name_translations'] = array_filter($data['name_translations'], static fn ($value): bool => is_string($value) && trim($value) !== '');
        }
        $data['identifier'] = $data['identifier'] ?? Str::slug($data['name']).'-'.Str::lower(Str::random(6));
        $data['status'] = (bool) ($data['status'] ?? false);
        $limits = $data['limits'] ?? null;
        $regionalPrices = $data['regional_prices'] ?? [];
        unset($data['limits']);
        unset($data['regional_prices']);
        $plan = DB::transaction(function () use ($request, $data, $limits, $regionalPrices, $audit): Plan {
            $plan = Plan::query()->create($data);
            $plan->forceFill(['created_by' => $request->user()->getKey()])->save();
            if ($limits !== null) $this->syncPlanLimits($plan, $limits);
            $this->syncRegionalPrices($plan, $regionalPrices);
            $plan->load(['planLimitation.limitation_data', 'regionalPrices']);
            $plan->setAttribute('entitlements', $this->planLimits($plan));
            $regionalPricePayload = $this->regionalPricePayload($plan);
            $plan->unsetRelation('regionalPrices')->setAttribute('regional_prices', $regionalPricePayload);
            $audit->record($request->user(), 'subscription.plan.created', 'plan', (int) $plan->id, null, $this->snapshot($plan));
            return $plan;
        });

        return response()->json(['data' => $plan], 201);
    }

    public function update(Request $request, Plan $plan, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.plans.update'), 403);
        if ($request->exists('trial_days')) abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.trials.manage'), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'name_translations' => ['sometimes', 'array:en,bn'],
            'name_translations.en' => ['nullable', 'string', 'max:120'],
            'name_translations.bn' => ['nullable', 'string', 'max:120'],
            'identifier' => ['sometimes', 'required', 'string', 'max:120', 'alpha_dash', 'unique:plan,identifier,'.$plan->id],
            'price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999'],
            'level' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000'],
            'duration' => ['sometimes', 'required', 'in:day,week,month,year'],
            'duration_value' => ['sometimes', 'required', 'integer', 'min:1', 'max:120'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:90'],
            'limits' => ['sometimes', 'array'],
            'limits.device_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'limits.profile_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'limits.simultaneous_streams' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10'],
            'limits.max_video_quality' => ['sometimes', 'nullable', 'integer', 'in:480,720,1080,1440,2160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'regional_prices' => ['sometimes', 'array', 'max:250'],
            'regional_prices.*.country_code' => ['required', 'string', 'regex:/^[A-Z]{2}$/', 'distinct', Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at'))],
            'regional_prices.*.currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/', Rule::exists('currencies', 'currency_code')->where(fn ($query) => $query->whereNull('deleted_at')->whereIn('no_of_decimal', [0, 2]))],
            'regional_prices.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
        ]);
        if (isset($data['name_translations'])) {
            $data['name_translations'] = array_filter($data['name_translations'], static fn ($value): bool => is_string($value) && trim($value) !== '');
        }
        if (array_key_exists('price', $data)) $this->validatePrimaryPricePrecision($data['price']);
        $this->validateRegionalPricePrecision($data['regional_prices'] ?? []);
        $limits = $data['limits'] ?? null;
        $regionalPrices = $data['regional_prices'] ?? null;
        unset($data['limits']);
        unset($data['regional_prices']);
        $plan = DB::transaction(function () use ($request, $data, $limits, $regionalPrices, $plan, $audit): Plan {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            $before = $this->snapshot($locked);
            $locked->fill($data);
            $locked->forceFill(['updated_by' => $request->user()->getKey()])->save();
            if ($limits !== null) $this->syncPlanLimits($locked, $limits);
            if ($regionalPrices !== null) $this->syncRegionalPrices($locked, $regionalPrices);
            $locked->load('regionalPrices');
            $audit->record($request->user(), 'subscription.plan.updated', 'plan', (int) $locked->id, $before, $this->snapshot($locked));
            return $locked;
        });

        $fresh = $plan->fresh()->load(['planLimitation.limitation_data', 'regionalPrices']);
        $fresh->setAttribute('entitlements', $this->planLimits($fresh));
        $regionalPrices = $this->regionalPricePayload($fresh);
        $fresh->unsetRelation('regionalPrices')->setAttribute('regional_prices', $regionalPrices);
        return response()->json(['data' => $fresh]);
    }

    public function pricingOptions(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.view'), 403);
        return response()->json(['data' => [
            'countries' => DB::table('countries')->where('status', 1)->whereNull('deleted_at')->whereNotNull('code')
                ->orderBy('name')->get(['code', 'name'])->map(static fn ($row): array => ['code' => strtoupper($row->code), 'name' => $row->name])->values(),
            'currencies' => DB::table('currencies')->whereNull('deleted_at')->whereIn('no_of_decimal', [0, 2])->orderBy('currency_code')
                ->get(['currency_code', 'currency_name', 'no_of_decimal'])->map(static fn ($row): array => ['code' => strtoupper($row->currency_code), 'name' => $row->currency_name, 'decimal_places' => (int) $row->no_of_decimal])->values(),
        ]]);
    }

    public function archive(Request $request, Plan $plan, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.plans.archive'), 403);
        abort_if(!$plan->status, 409, 'This plan is already archived.');
        $before = $this->snapshot($plan);
        $plan->forceFill(['status' => false, 'updated_by' => $request->user()->getKey()])->save();
        $audit->record($request->user(), 'subscription.plan.archived', 'plan', (int) $plan->id, $before, $this->snapshot($plan));

        return response()->json(['data' => $plan->fresh(), 'message' => 'Plan archived. Existing subscription snapshots are preserved.']);
    }

    public function subscribers(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.subscribers.view'), 403);
        $request->validate([
            'search' => ['sometimes', 'string', 'max:191'],
            'status' => ['sometimes', 'string', 'max:32'],
            'lifecycle' => ['sometimes', 'string', Rule::in(['active', 'expiring_7_days', 'expired', 'trial'])],
            'plan_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $columns = ['id', 'user_id', 'plan_id', 'name', 'identifier', 'status', 'start_date', 'end_date', 'amount', 'level', 'created_at'];
        if (Schema::hasColumn('subscriptions', 'cancel_at_period_end')) {
            $columns[] = 'cancel_at_period_end';
        }

        $query = Subscription::query()->with(['plan:id,name,identifier', 'user:id,email,first_name,last_name'])
            ->select($columns)
            ->latest('id');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('lifecycle')) {
            $now = now();
            $lifecycle = $request->string('lifecycle')->toString();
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
                if (Schema::hasColumn('subscriptions', 'is_trial')) $query->where('is_trial', false);
                if ($lifecycle === 'expiring_7_days') {
                    $query->whereBetween('end_date', [$now, $now->copy()->addDays(7)]);
                } else {
                    $query->where('end_date', '>', $now);
                }
            }
        }
        if ($request->filled('plan_id')) {
            $query->where('plan_id', $request->integer('plan_id'));
        }
        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->date('from')->toDateString());
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->date('to')->toDateString());
        }
        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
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

        $page = $query->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return response()->json($page);
    }

    public function subscriberDetail(Request $request, int $subscription): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.subscribers.view'), 403);
        $record = Subscription::query()
            ->with(['user:id,email,first_name,last_name', 'plan.planLimitation.limitation_data'])
            ->findOrFail($subscription);

        $userName = trim(implode(' ', array_filter([
            $record->user?->first_name,
            $record->user?->last_name,
        ])));

        $entitlements = $record->plan ? $this->planLimits($record->plan) : [];

        return response()->json([
            'data' => [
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
                'entitlements' => $entitlements,
            ],
        ]);
    }

    public function trialPolicies(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.view'), 403);
        if (! Schema::hasTable('trial_policies')) {
            return response()->json(['data' => []]);
        }

        $policies = DB::table('trial_policies')
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $policies]);
    }

    public function storeTrialPolicy(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.trials.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'plan_id' => ['nullable', 'integer', 'exists:plan,id'],
            'trial_days' => ['required', 'integer', 'min:0', 'max:90'],
            'eligibility_rule' => ['sometimes', 'string', 'in:new_subscribers,all_users,winback'],
            'requires_payment_method' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'allowed_country_codes' => ['sometimes', 'nullable', 'array', 'max:249'],
            'allowed_country_codes.*' => ['string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_user_limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        abort_if(
            (bool) ($data['requires_payment_method'] ?? false),
            422,
            'Payment-method-required trial policies are disabled because international SetupIntent enrollment is inactive.'
        );
        $now = now();
        $allowedCountries = isset($data['allowed_country_codes'])
            ? json_encode(array_values(array_unique(array_map('strtoupper', $data['allowed_country_codes']))), JSON_THROW_ON_ERROR)
            : null;
        $id = DB::table('trial_policies')->insertGetId([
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
            'created_by' => $request->user()->getKey(),
            'updated_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $policy = DB::table('trial_policies')->where('id', $id)->first();
        $audit->record($request->user(), 'subscription.trial_policy.created', 'trial_policy', (int) $id, null, (array) $policy);

        return response()->json(['data' => $policy], 201);
    }

    public function updateTrialPolicy(Request $request, int $policy, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.trials.manage'), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plan,id'],
            'trial_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:90'],
            'eligibility_rule' => ['sometimes', 'string', 'in:new_subscribers,all_users,winback'],
            'requires_payment_method' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'allowed_country_codes' => ['sometimes', 'nullable', 'array', 'max:249'],
            'allowed_country_codes.*' => ['string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_user_limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        abort_if(
            array_key_exists('requires_payment_method', $data) && (bool) $data['requires_payment_method'],
            422,
            'Payment-method-required trial policies are disabled because international SetupIntent enrollment is inactive.'
        );
        $updated = DB::transaction(function () use ($request, $policy, $data, $audit): object {
            $existing = DB::table('trial_policies')->where('id', $policy)->lockForUpdate()->first();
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

            $payload['updated_by'] = $request->user()->getKey();
            $payload['updated_at'] = now();

            DB::table('trial_policies')->where('id', $policy)->update($payload);
            $fresh = DB::table('trial_policies')->where('id', $policy)->first();
            $audit->record($request->user(), 'subscription.trial_policy.updated', 'trial_policy', $policy, $before, (array) $fresh);

            return $fresh;
        });

        return response()->json(['data' => $updated]);
    }

    public function cancelAtPeriodEnd(
        Request $request,
        int $subscription,
        AdminAuditLogger $audit,
        \App\Services\Payments\SubscriptionCancellationService $cancellationService,
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.plans.update'), 403);
        $data = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        abort_unless(
            Schema::hasColumn('subscriptions', 'cancel_at_period_end'),
            422,
            'Subscription cancellation scheduling is not supported by the current schema.'
        );

        $snapshot = Subscription::query()->findOrFail($subscription);
        if ((bool) $snapshot->cancel_at_period_end || $snapshot->status === 'cancelled') {
            return response()->json([
                'data' => $snapshot,
                'provider_sync' => null,
                'message' => 'Subscription is already scheduled for cancellation.',
            ]);
        }

        // Perform external provider HTTP/SDK call outside any DB row lock.
        $syncResult = $cancellationService->syncProviderCancelAtPeriodEnd($snapshot);
        $providerSync = $syncResult['mode'].($syncResult['provider'] ? ':'.$syncResult['provider'] : '');

        $result = DB::transaction(function () use ($request, $subscription, $data, $audit, $providerSync): array {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription);

            if ((bool) $locked->cancel_at_period_end || $locked->status === 'cancelled') {
                return ['subscription' => $locked, 'changed' => false, 'provider_sync' => null];
            }

            $before = $locked->only([
                'status',
                'cancel_at_period_end',
            ]);

            $locked->forceFill([
                'cancel_at_period_end' => true,
                'cancelled_at' => now(),
                'cancellation_reason' => $data['reason'] ?? null,
                'updated_by' => $request->user()->getKey(),
            ])->save();

            $after = $locked->only(array_values(array_filter([
                'status',
                'cancel_at_period_end',
                Schema::hasColumn('subscriptions', 'cancelled_at') ? 'cancelled_at' : null,
                Schema::hasColumn('subscriptions', 'cancellation_reason') ? 'cancellation_reason' : null,
            ])));
            $after['provider_sync'] = $providerSync;

            $audit->record($request->user(), 'subscription.subscriber.cancel_at_period_end', 'subscription', (int) $locked->id, $before, $after);

            return ['subscription' => $locked->fresh(), 'changed' => true, 'provider_sync' => $providerSync];
        });

        return response()->json([
            'data' => $result['subscription'],
            'provider_sync' => $result['provider_sync'],
            'message' => $result['changed']
                ? 'Subscription scheduled for cancellation at the end of the current billing period.'
                : 'Subscription is already scheduled for cancellation.',
        ]);
    }

    private function syncProviderCancelAtPeriodEnd(Subscription $subscription): string
    {
        $verifiedPayment = VerifiedPayment::query()
            ->where('fulfillment_type', 'subscription')
            ->where('fulfillment_id', $subscription->id)
            ->latest('id')
            ->first();

        $transaction = SubscriptionTransactions::query()
            ->where('subscriptions_id', $subscription->id)
            ->latest('id')
            ->first();

        $gateway = strtolower((string) ($verifiedPayment?->gateway ?? $transaction?->payment_type ?? ''));
        $details = [];
        if (is_string($transaction?->other_transactions_details)) {
            $decoded = json_decode($transaction->other_transactions_details, true);
            if (is_array($decoded)) {
                $details = $decoded;
            }
        } elseif (is_array($transaction?->other_transactions_details)) {
            $details = $transaction->other_transactions_details;
        }

        $candidates = array_values(array_filter([
            $verifiedPayment?->provider_reference,
            $transaction?->transaction_id,
            $details['subscription_id'] ?? null,
            $details['subscription'] ?? null,
            $details['subscription_code'] ?? null,
        ], fn ($value) => is_string($value) && trim($value) !== ''));

        if (
            in_array($gateway, ['revenuecat', 'in_app_purchase'], true)
            || collect($candidates)->contains(fn (string $ref) => str_starts_with($ref, 'rc_'))
        ) {
            abort(422, 'In-app / RevenueCat subscriptions cannot be cancelled server-side and must be managed through the app store.');
        }

        if ($gateway === 'stripe') {
            $stripeSubId = collect($candidates)->first(fn (string $ref) => str_starts_with($ref, 'sub_'));
            if (! $stripeSubId) {
                return 'local_only';
            }
            $secret = trim((string) GetpaymentMethod('stripe_secretkey'));
            if ($secret === '') {
                abort(422, 'Stripe credentials are not configured for subscription cancellation.');
            }
            try {
                (new StripeClient($secret))->subscriptions->update($stripeSubId, ['cancel_at_period_end' => true]);
            } catch (\Throwable $exception) {
                Log::warning('Stripe cancel-at-period-end sync failed.', [
                    'subscription_id' => $subscription->id,
                    'provider_subscription_id' => $stripeSubId,
                    'exception' => $exception::class,
                ]);
                abort(422, 'Failed to synchronize cancellation with Stripe.');
            }

            return 'stripe';
        }

        if ($gateway === 'razorpay') {
            $razorpaySubId = collect($candidates)->first(fn (string $ref) => str_starts_with($ref, 'sub_'));
            if (! $razorpaySubId) {
                return 'local_only';
            }
            $publicKey = trim((string) GetpaymentMethod('razorpay_publickey'));
            $secret = trim((string) GetpaymentMethod('razorpay_secretkey'));
            if ($publicKey === '' || $secret === '') {
                abort(422, 'Razorpay credentials are not configured for subscription cancellation.');
            }
            try {
                $api = new \Razorpay\Api\Api($publicKey, $secret);
                $api->subscription->fetch($razorpaySubId)->cancel(['cancel_at_cycle_end' => 1]);
            } catch (\Throwable $exception) {
                Log::warning('Razorpay cancel-at-period-end sync failed.', [
                    'subscription_id' => $subscription->id,
                    'provider_subscription_id' => $razorpaySubId,
                    'exception' => $exception::class,
                ]);
                abort(422, 'Failed to synchronize cancellation with Razorpay.');
            }

            return 'razorpay';
        }

        if ($gateway === 'paystack') {
            $paystackSubCode = collect($candidates)->first(fn (string $ref) => str_starts_with($ref, 'SUB_'));
            if (! $paystackSubCode) {
                return 'local_only';
            }
            $secret = trim((string) GetpaymentMethod('paystack_secretkey'));
            if ($secret === '') {
                abort(422, 'Paystack credentials are not configured for subscription cancellation.');
            }
            $token = trim((string) ($details['email_token'] ?? $details['token'] ?? ''));
            if ($token === '') {
                $lookup = Http::withToken($secret)
                    ->timeout(10)
                    ->get('https://api.paystack.co/subscription/'.rawurlencode($paystackSubCode));
                if ($lookup->successful() && ($lookup->json('status') ?? false)) {
                    $token = trim((string) ($lookup->json('data.email_token') ?? ''));
                }
            }
            $payload = ['code' => $paystackSubCode];
            if ($token !== '') {
                $payload['token'] = $token;
            }
            $response = Http::withToken($secret)
                ->timeout(10)
                ->post('https://api.paystack.co/subscription/disable', $payload);
            if (! $response->successful() || ! ($response->json('status') ?? false)) {
                Log::warning('Paystack cancel-at-period-end sync failed.', [
                    'subscription_id' => $subscription->id,
                    'provider_subscription_id' => $paystackSubCode,
                    'http_status' => $response->status(),
                ]);
                abort(422, 'Failed to synchronize cancellation with Paystack.');
            }

            return 'paystack';
        }

        return 'local_only';
    }

    public function performance(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.view'), 403);
        $includeFinancials = ExplicitPermission::allows($request->user(), 'finance.payments.view');

        $plans = Plan::query()->withCount([
            'subscriptions as active_subscribers_count' => fn ($query) => $query->where('status', 'active'),
        ])->orderBy('level')->get(['id', 'name', 'identifier', 'price', 'duration', 'duration_value', 'level', 'status']);

        $revenueByPlan = [];
        if ($includeFinancials && Schema::hasTable('subscriptions_transactions')) {
            $revenueByPlan = DB::table('subscriptions_transactions as transactions')
                ->join('subscriptions', 'subscriptions.id', '=', 'transactions.subscriptions_id')
                ->where('transactions.payment_status', 'paid')
                ->whereNull('transactions.deleted_at')
                ->whereNull('subscriptions.deleted_at')
                ->select('subscriptions.plan_id', 'transactions.currency_code', DB::raw('COUNT(transactions.id) as paid_transactions'), DB::raw('SUM(transactions.amount) as gross_revenue'))
                ->groupBy('subscriptions.plan_id', 'transactions.currency_code')->get()->groupBy('plan_id');
        }

        return response()->json(['data' => $plans->map(function (Plan $plan) use ($revenueByPlan, $includeFinancials): array {
            $row = [
                'id' => $plan->id, 'name' => $plan->name, 'identifier' => $plan->identifier,
                'price' => $plan->price, 'duration' => $plan->duration, 'duration_value' => $plan->duration_value,
                'level' => $plan->level, 'status' => (bool) $plan->status,
                'active_subscribers' => (int) $plan->active_subscribers_count,
            ];

            if ($includeFinancials) {
                $currencyGroups = $revenueByPlan[$plan->id] ?? collect();
                $row['paid_transactions'] = (int) $currencyGroups->sum('paid_transactions');
                $row['revenue_by_currency'] = $currencyGroups->mapWithKeys(fn ($entry) => [($entry->currency_code ?: 'UNRECORDED') => round((float) $entry->gross_revenue, 2)]);
            }

            return $row;
        })]);
    }

    public function simulate(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.view'), 403);
        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plan,id'],
            'required_plan_level' => ['required', 'integer', 'min:0'],
            'profile_count' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'device_count' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'stream_count' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'requested_video_quality' => ['sometimes', 'integer', 'in:480,720,1080,1440,2160'],
        ]);
        $plan = Plan::query()->with('planLimitation.limitation_data')->findOrFail($data['plan_id']);
        $limits = collect($plan->planLimitation)->keyBy(fn ($item) => $item->limitation_slug ?: $item->limitation_data?->slug);
        $limitValue = static function (string $slug) use ($limits): ?int {
            $entry = $limits->get($slug);
            if (!$entry || !(bool) $entry->limitation_value) return null;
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

        return response()->json(['data' => ['eligible' => !in_array(false, $checks, true), 'checks' => $checks]]);
    }

    public function coupons(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.coupons.manage'), 403);
        $query = Coupon::query()->with('subscriptionPlans:id,name,identifier')->latest('id')
            ->addSelect(['redemptions_count' => DB::table('user_coupon_redeem')->selectRaw('COUNT(*)')->whereColumn('coupon_id', 'coupons.id')])
            ->addSelect(['pending_reservations_count' => DB::table('subscription_coupon_reservations')->selectRaw('COUNT(*)')->whereColumn('coupon_id', 'coupons.id')->where('status', 'pending')->where('expires_at', '>', now())]);
        if ($request->filled('search')) $query->where('code', 'like', '%'.trim((string) $request->input('search')).'%');
        if ($request->input('status') === 'active') $query->where('status', 1);
        if ($request->input('status') === 'archived') $query->where('status', 0);
        return response()->json($query->paginate(min(max($request->integer('per_page', 25), 1), 100)));
    }

    public function storeCoupon(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.coupons.manage'), 403);
        $data = $this->validateCoupon($request);
        $coupon = DB::transaction(function () use ($request, $data, $audit): Coupon {
            $plans = $data['subscription_plan_ids'];
            unset($data['subscription_plan_ids']);
            $coupon = Coupon::query()->create($data);
            $coupon->forceFill(['created_by' => $request->user()->getKey()])->save();
            $coupon->subscriptionPlans()->sync($plans);
            $audit->record($request->user(), 'subscription.coupon.created', 'coupon', (int) $coupon->id, null, $coupon->only(['code', 'discount', 'discount_type', 'max_redemptions', 'per_user_limit', 'status']));
            return $coupon;
        });
        return response()->json(['data' => $coupon->load('subscriptionPlans:id,name,identifier')], 201);
    }

    public function updateCoupon(Request $request, Coupon $coupon, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.coupons.manage'), 403);
        $data = $this->validateCoupon($request, (int) $coupon->id, true);
        $coupon = DB::transaction(function () use ($request, $data, $coupon, $audit): Coupon {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);
            $before = $locked->only(['code', 'discount', 'discount_type', 'max_redemptions', 'per_user_limit', 'start_date', 'expire_date', 'status']);
            $plans = $data['subscription_plan_ids'] ?? null;
            unset($data['subscription_plan_ids']);
            $locked->fill($data);
            $locked->forceFill(['updated_by' => $request->user()->getKey()])->save();
            if ($plans !== null) $locked->subscriptionPlans()->sync($plans);
            $audit->record($request->user(), 'subscription.coupon.updated', 'coupon', (int) $locked->id, $before, $locked->only(['code', 'discount', 'discount_type', 'max_redemptions', 'per_user_limit', 'start_date', 'expire_date', 'status']));
            return $locked;
        });
        return response()->json(['data' => $coupon->load('subscriptionPlans:id,name,identifier')]);
    }

    public function archiveCoupon(Request $request, Coupon $coupon, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'subscriptions.coupons.manage'), 403);
        abort_if(!$coupon->status, 409, 'This coupon is already inactive.');
        $before = $coupon->only(['code', 'discount', 'discount_type', 'status']);
        $coupon->forceFill(['status' => false, 'updated_by' => $request->user()->getKey()])->save();
        $audit->record($request->user(), 'subscription.coupon.archived', 'coupon', (int) $coupon->id, $before, $coupon->only(['code', 'discount', 'discount_type', 'status']));
        return response()->json(['data' => $coupon->fresh(), 'message' => 'Coupon deactivated; redemption history is retained.']);
    }

    private function validateCoupon(Request $request, ?int $couponId = null, bool $partial = false): array
    {
        $required = $partial ? ['sometimes', 'required'] : ['required'];
        $data = $request->validate([
            'code' => [...$required, 'string', 'max:64', 'alpha_dash', 'unique:coupons,code'.($couponId ? ','.$couponId : '')],
            'discount' => [...$required, 'numeric', 'min:0'],
            'discount_type' => [...$required, 'in:fixed,percentage'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000000'],
            'per_user_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'expire_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', 'boolean'],
            'subscription_plan_ids' => [...($partial ? ['sometimes'] : ['required']), 'array', 'min:1'],
            'subscription_plan_ids.*' => ['integer', 'distinct', 'exists:plan,id'],
        ]);
        $discountType = $data['discount_type'] ?? ($couponId ? Coupon::query()->whereKey($couponId)->value('discount_type') : null);
        if ($discountType === 'percentage' && isset($data['discount'])) {
            validator($data, ['discount' => ['numeric', 'min:0', 'max:100']])->validate();
        }
        if (!$partial) {
            $data['status'] = (bool) ($data['status'] ?? false);
            $data['start_date'] = $data['start_date'] ?? now()->toDateString();
        }
        return $data;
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
            $decimalPlaces = (int) DB::table('currencies')->where('currency_code', $price['currency_code'])->value('no_of_decimal');
            if ($decimalPlaces === 0 && preg_match('/^\d+(?:\.0+)?$/', (string) $price['amount']) !== 1) {
                abort(422, 'Zero-decimal currencies require whole-number regional prices.');
            }
        }
    }

    private function validatePrimaryPricePrecision(mixed $amount): void
    {
        $currencyCode = strtoupper((string) (GetcurrentCurrency() ?: 'USD'));
        $currency = DB::table('currencies')->whereRaw('UPPER(currency_code) = ?', [$currencyCode])->whereNull('deleted_at')->first();
        if ($currency === null) return;

        $decimalPlaces = (int) $currency->no_of_decimal;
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
            if (!$slug) continue;
            $value = $mapping->limit;
            $decoded = is_string($value) ? json_decode($value, true) : null;
            if (is_array($decoded)) $value = $decoded['value'] ?? $decoded;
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
            if (!array_key_exists($input, $limits)) continue;
            $definition = DB::table('planlimitation')->where('slug', $slug)->whereNull('deleted_at')->first();
            abort_unless($definition, 409, "Plan limitation {$slug} is not installed.");
            $value = $limits[$input] === null ? null : (int) $limits[$input];
            DB::table('planlimitation_mapping')->updateOrInsert(
                ['plan_id' => $plan->id, 'planlimitation_id' => $definition->id],
                [
                    'limitation_slug' => $slug,
                    'limitation_value' => $value === null ? 0 : 1,
                    'limit' => $value === null ? null : (string) $value,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }
    }
}
