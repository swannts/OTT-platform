<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use Carbon\Carbon;
use App\Services\Cache\SubscriptionEntitlementCache;
use Illuminate\Support\Facades\DB;
use Modules\Frontend\Models\PayPerView;
use Modules\Frontend\Models\PayperviewTransaction;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Models\SubscriptionTransactions;
use Modules\Subscriptions\Transformers\PlanResource;
use RuntimeException;

class PaymentFulfillmentService
{
    public function __construct(
        private readonly CheckoutPricingService $checkoutPricing,
        private readonly CouponReservationService $couponReservations,
        private readonly TrialEligibilityService $trialEligibility,
    ) {}

    public function fulfillVerifiedPayment(
        string $gateway,
        string $providerReference,
        int $userId,
        string $purchaseType,
        int $purchaseId,
        int $amountMinor,
        string $currency,
        ?int $promotionId = null,
        ?string $contentType = null,
        ?string $couponReservationToken = null
    ): Subscription|PayPerView {
        return DB::transaction(function () use (
            $gateway,
            $providerReference,
            $userId,
            $purchaseType,
            $purchaseId,
            $amountMinor,
            $currency,
            $promotionId,
            $contentType,
            $couponReservationToken
        ): Subscription|PayPerView {
            $receipt = VerifiedPayment::query()->firstOrCreate(
                ['gateway' => $gateway, 'provider_reference' => $providerReference],
                [
                    'user_id' => $userId,
                    'purchase_type' => $purchaseType,
                    'purchase_id' => $purchaseId,
                    'amount_minor' => $amountMinor,
                    'currency' => strtoupper($currency),
                ]
            );
            $receipt = VerifiedPayment::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();

            if ((int) $receipt->user_id !== $userId
                || $receipt->purchase_type !== $purchaseType
                || (int) $receipt->purchase_id !== $purchaseId
                || (int) $receipt->amount_minor !== $amountMinor
                || strtoupper((string) $receipt->currency) !== strtoupper($currency)) {
                throw new RuntimeException('Provider transaction was already associated with a different purchase.');
            }

            if ($receipt->fulfilled_at) {
                return $receipt->fulfillment_type === 'subscription'
                    ? Subscription::findOrFail($receipt->fulfillment_id)
                    : PayPerView::findOrFail($receipt->fulfillment_id);
            }

            $metaStatus = (string) ($receipt->gateway_metadata['status'] ?? '');
            if ($metaStatus === 'refunded') {
                throw new RuntimeException('Cannot fulfill a refunded payment.');
            }
            if (in_array($metaStatus, ['risk_held', 'risk_rejected'], true)) {
                throw new RuntimeException("Cannot automatically fulfill payment in state [{$metaStatus}].");
            }

            $amount = $amountMinor / $this->checkoutPricing->currencyMultiplier($currency, $gateway);
            if ($purchaseType === 'subscription') {
                $plan = Plan::where('id', $purchaseId)->where('status', 1)->firstOrFail();
                $fulfillment = $this->activateUserSubscription(
                    $userId,
                    $plan,
                    $amount,
                    $gateway,
                    $providerReference,
                    $promotionId,
                    strtoupper($currency),
                    (int) $receipt->id
                );
                if ($promotionId || $couponReservationToken) {
                    $this->couponReservations->consume($couponReservationToken, (int) $promotionId, $userId, (int) $fulfillment->id);
                }
                $receipt->fulfillment_type = 'subscription';
            } elseif ($purchaseType === 'pay_per_view') {
                $content = $this->checkoutPricing->resolveContentModel((string) $contentType, $purchaseId);
                if (! $content) {
                    throw new RuntimeException('The content associated with the verified payment no longer exists.');
                }
                $fulfillment = $this->activatePayPerViewAccess($userId, $content, (string) $contentType, $amount, $gateway, $providerReference);
                $receipt->fulfillment_type = 'pay_per_view';
            } else {
                throw new RuntimeException('Unsupported verified payment purchase type.');
            }

            $receipt->fulfillment_id = $fulfillment->id;
            $receipt->fulfilled_at = now();
            $receipt->save();

            return $fulfillment;
        });
    }

    public function activateUserSubscription(
        int $userId,
        Plan $plan,
        float $amount,
        string $paymentType,
        string $transactionId,
        ?int $promotionId = null,
        string $currency = 'USD',
        ?int $verifiedPaymentId = null
    ): Subscription {
        // Serialize all paid activations for this account so independently verified renewals add up.
        $customer = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
        if (! $customer) {
            throw new RuntimeException('Subscription customer no longer exists.');
        }

        $now = Carbon::now('UTC');
        $current = Subscription::query()->where('user_id', $userId)->where('status', 'active')
            ->whereNotNull('end_date')->where('end_date', '>', $now)
            ->orderByDesc('id')->lockForUpdate()->first();
        $hasPaidHistory = $current !== null && SubscriptionTransactions::query()
            ->where('subscriptions_id', $current->id)
            ->where('payment_status', 'paid')
            ->exists();
        $samePlanRenewal = $current
            && $hasPaidHistory
            && $verifiedPaymentId !== null
            && $amount > 0
            && (int) $current->plan_id === (int) $plan->id
            && ! (bool) $current->is_trial;

        // Keep existing upgrade/downgrade behavior. Only same-plan paid renewals are stacked.
        Subscription::query()->where('user_id', $userId)->where('status', 'active')
            ->when($samePlanRenewal, fn ($query) => $query->where('id', '!=', $current->id))
            ->update(['status' => 'inactive']);

        $startDate = $samePlanRenewal
            ? Carbon::parse((string) $current->end_date, 'UTC')->utc()->toDateTimeString()
            : $now->toDateTimeString();
        $endDate = $this->calculatePlanExpirationDate($startDate, $plan->duration, (int) ($plan->duration_value ?? 1));
        $limitationData = PlanResource::collection([$plan]);

        if ($samePlanRenewal) {
            $subscription = $current;
            $previousEnd = Carbon::parse((string) $current->end_date, 'UTC')->utc();
            $newEnd = Carbon::parse($endDate, 'UTC')->utc();
            $subscription->forceFill([
                'end_date' => $endDate,
                'status' => 'active',
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
                'cancellation_reason' => null,
            ])->save();

            // Preserve the order of approved future grants when this paid period grows.
            // The customer row lock and surrounding fulfillment transaction serialize this
            // reflow with other payment and adjustment operations.
            if ($newEnd->gt($previousEnd) && \Illuminate\Support\Facades\Schema::hasTable('governed_entitlement_periods')) {
                $shiftSeconds = $newEnd->getTimestamp() - $previousEnd->getTimestamp();
                $futureGrants = DB::table('governed_entitlement_periods')
                    ->where('user_id', $userId)
                    ->whereNull('revoked_at')
                    ->where('period_start_at', '>=', $previousEnd->toDateTimeString())
                    ->orderBy('period_start_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($futureGrants as $grant) {
                    $grantStart = Carbon::parse((string) $grant->period_start_at, 'UTC')->utc()->addSeconds($shiftSeconds);
                    $grantEnd = Carbon::parse((string) $grant->period_end_at, 'UTC')->utc()->addSeconds($shiftSeconds);
                    DB::table('governed_entitlement_periods')->where('id', $grant->id)->update([
                        'period_start_at' => $grantStart->toDateTimeString(),
                        'period_end_at' => $grantEnd->toDateTimeString(),
                        'updated_at' => $now,
                    ]);

                    if ($grant->subscription_id !== null) {
                        Subscription::query()
                            ->whereKey($grant->subscription_id)
                            ->where('user_id', $userId)
                            ->where('status', 'scheduled')
                            ->update([
                                'start_date' => $grantStart->toDateTimeString(),
                                'end_date' => $grantEnd->toDateTimeString(),
                                'updated_at' => $now,
                            ]);
                    }
                }
            }
        } else {
            $subscription = Subscription::create([
                'plan_id' => $plan->id,
                'user_id' => $userId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'status' => 'active',
                'is_trial' => false,
                'amount' => $plan->price,
                'discount_percentage' => $plan->discount_percentage,
                'total_amount' => $amount,
                'name' => $plan->name,
                'identifier' => $plan->identifier,
                'type' => $plan->duration,
                'duration' => $plan->duration_value,
                'level' => $plan->level,
                'plan_type' => json_encode($limitationData),
                'coupon_id' => $promotionId,
            ]);
        }

        SubscriptionTransactions::create([
            'subscriptions_id' => $subscription->id,
            'user_id' => $userId,
            'amount' => $amount,
            'currency_code' => strtoupper($currency),
            'payment_type' => $paymentType,
            'payment_status' => 'paid',
            'transaction_id' => $transactionId,
        ]);

        if ($verifiedPaymentId !== null) {
            $start = Carbon::parse($startDate, 'UTC')->utc();
            $end = Carbon::parse($endDate, 'UTC')->utc();
            DB::table('subscription_entitlement_periods')->insert([
                'verified_payment_id' => $verifiedPaymentId,
                'subscription_id' => $subscription->id,
                'user_id' => $userId,
                'duration_seconds' => max(0, $end->getTimestamp() - $start->getTimestamp()),
                'period_start_at' => $start->toDateTimeString(),
                'period_end_at' => $end->toDateTimeString(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        User::where('id', $userId)->update(['is_subscribe' => 1]);
        DB::afterCommit(static fn () => SubscriptionEntitlementCache::invalidateFor($userId));

        return $subscription;
    }

    public function startEligibleTrial(User $user, Plan $plan, ?string $countryCode = null, bool $hasPaymentMethod = false, ?string $enrollmentId = null): ?Subscription
    {
        return DB::transaction(function () use ($user, $plan, $countryCode, $hasPaymentMethod, $enrollmentId): ?Subscription {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            // A policy row is the serialization point for its global redemption cap.
            $policy = DB::table('trial_policies')->where('is_active', true)
                ->where(function ($query) use ($plan): void {
                    $query->where('plan_id', $plan->id)->orWhereNull('plan_id');
                })->orderByRaw('CASE WHEN plan_id IS NOT NULL THEN 0 ELSE 1 END')
                ->orderByDesc('id')->lockForUpdate()->first();
            $existingTrial = Subscription::query()->where('user_id', $user->id)
                ->where('plan_id', $plan->id)
                ->where('is_trial', true)
                ->where('status', 'active')
                ->where(function ($query): void {
                    $query->whereNull('end_date')
                        ->orWhere('end_date', '>=', now());
                })
                ->first();
            if ($existingTrial) {
                return $existingTrial;
            }

            $eligibility = $this->trialEligibility->evaluate($user, $plan, $countryCode, $hasPaymentMethod);
            if (! $eligibility['eligible']) {
                return null;
            }
            if ((int) ($eligibility['policy_id'] ?? 0) !== (int) ($policy->id ?? 0)) {
                return null;
            }
            if ($policy && $policy->max_redemptions !== null && (int) $policy->max_redemptions > 0
                && DB::table('trial_redemptions')->where('policy_id', $policy->id)->count()
                    + $this->trialEligibility->legacyTrialCount($policy) >= (int) $policy->max_redemptions) {
                return null;
            }
            if ($policy && DB::table('trial_redemptions')->where('policy_id', $policy->id)
                ->where('user_id', $user->id)->count() + $this->trialEligibility->legacyTrialCount($policy, $user->id)
                    >= max(1, (int) ($policy->per_user_limit ?? 1))) {
                return null;
            }
            if ((bool) ($policy->requires_payment_method ?? false)) {
                $enrollment = $enrollmentId ? DB::table('trial_enrollments')->where('id', $enrollmentId)
                    ->where('user_id', $user->id)->where('plan_id', $plan->id)
                    ->whereNull('subscription_id')->where('expires_at', '>', now())->lockForUpdate()->first() : null;
                if (! $enrollment || ! $hasPaymentMethod) {
                    return null;
                }
            }

            $trialDays = (int) ($eligibility['trial_days'] ?? $plan->trial_days ?? 0);
            if ($trialDays <= 0) {
                return null;
            }

            $start = now();
            $snapshot = PlanResource::collection([$plan]);
            $subscription = Subscription::query()->create([
                'plan_id' => $plan->id,
                'user_id' => $user->id,
                'start_date' => $start,
                'end_date' => $start->copy()->addDays($trialDays),
                'status' => 'active',
                'is_trial' => true,
                'amount' => $plan->price,
                'total_amount' => 0,
                'name' => $plan->name,
                'identifier' => $plan->identifier,
                'type' => 'trial',
                'duration' => $trialDays,
                'level' => $plan->level,
                'plan_type' => json_encode($snapshot),
            ]);
            DB::table('trial_redemptions')->insert([
                'policy_id' => $policy->id ?? null, 'user_id' => $user->id, 'plan_id' => $plan->id,
                'subscription_id' => $subscription->id, 'enrollment_id' => $enrollmentId,
                'created_at' => now(),
            ]);
            if ($enrollmentId) {
                DB::table('trial_enrollments')->where('id', $enrollmentId)
                    ->whereNull('subscription_id')->update(['subscription_id' => $subscription->id, 'updated_at' => now()]);
            }
            User::query()->whereKey($user->id)->update(['is_subscribe' => 1]);
            $userId = (int) $user->id;
            DB::afterCommit(static fn () => SubscriptionEntitlementCache::invalidateFor($userId));

            return $subscription;
        }, 3);
    }

    /** Fulfill only from the explicitly authorized administrative risk-review path. */
    public function fulfillAfterRiskReview(VerifiedPayment $payment): Subscription|PayPerView
    {
        return DB::transaction(function () use ($payment): Subscription|PayPerView {
            $locked = VerifiedPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $meta = is_array($locked->gateway_metadata) ? $locked->gateway_metadata : [];
            if (! in_array((string) ($meta['status'] ?? ''), ['risk_held', 'risk_rejected'], true)
                || $locked->gateway !== 'sslcommerz'
                || ! in_array(strtoupper((string) ($meta['validated_status'] ?? '')), ['VALID', 'VALIDATED'], true)
                || trim((string) ($locked->val_id ?? '')) === ''
                || trim((string) ($locked->bank_tran_id ?? '')) === '') {
                throw new RuntimeException('Risk review cannot fulfill a payment without independent SSLCOMMERZ validation evidence.');
            }

            $refundInFlight = RefundRequest::query()->where('verified_payment_id', $locked->id)
                ->whereIn('status', ['pending', 'approved', 'processing', 'succeeded'])->exists();
            if ($refundInFlight) {
                throw new RuntimeException('A payment with an active refund request cannot be risk-review fulfilled.');
            }

            $locked->forceFill(['gateway_metadata' => array_merge($meta, ['status' => 'verified'])])->save();

            return $this->fulfillVerifiedPayment(
                (string) $locked->gateway,
                (string) $locked->provider_reference,
                (int) $locked->user_id,
                (string) $locked->purchase_type,
                (int) $locked->purchase_id,
                (int) $locked->amount_minor,
                strtoupper((string) $locked->currency),
                ! empty($meta['promotion_id']) ? (int) $meta['promotion_id'] : null,
                (string) ($meta['content_type'] ?? ''),
                ! empty($meta['coupon_reservation']) ? (string) $meta['coupon_reservation'] : null
            );
        }, 3);
    }

    public function activatePayPerViewAccess(
        int $userId,
        object $content,
        string $type,
        float $amount,
        string $paymentType,
        string $transactionId
    ): PayPerView {
        $availabilityDays = max(1, (int) ($content->available_for ?? 2));
        $isRental = strtolower((string) ($content->purchase_type ?? 'rental')) === 'rental';
        $configuredAccessDuration = (int) ($content->access_duration ?? 0);
        // Compatibility for older catalog rows without the dedicated duration.
        $accessDuration = $isRental
            ? max(1, $configuredAccessDuration > 0 ? $configuredAccessDuration : $availabilityDays)
            : null;
        $viewExpiry = now()->addDays($availabilityDays);

        $ppv = PayPerView::create([
            'user_id' => $userId,
            'movie_id' => $content->id,
            'type' => $type,
            'content_price' => $content->price ?? 0,
            'price' => $amount,
            'discount_percentage' => $content->discount_percentage ?? 0,
            'view_expiry_date' => $viewExpiry,
            'access_duration' => $accessDuration,
            'available_for' => $availabilityDays,
        ]);

        PayperviewTransaction::create([
            'user_id' => $userId,
            'amount' => $amount,
            'payment_type' => $paymentType,
            'payment_status' => 'paid',
            'transaction_id' => $transactionId,
            'pay_per_view_id' => $ppv->id,
        ]);

        return $ppv;
    }

    private function calculatePlanExpirationDate(string $startDate, ?string $duration, int $durationValue): string
    {
        $startAt = Carbon::parse($startDate, 'UTC')->utc();
        $endAt = match ($duration) {
            'month' => $startAt->addMonths($durationValue),
            'year' => $startAt->addYears($durationValue),
            'week' => $startAt->addWeeks($durationValue),
            default => $startAt->addDays($durationValue),
        };

        return $endAt->format('Y-m-d H:i:s');
    }
}
