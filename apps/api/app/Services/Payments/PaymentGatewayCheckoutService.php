<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Models\VerifiedPayment;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Transformers\SubscriptionResource;

class PaymentGatewayCheckoutService
{
    public function __construct(
        private readonly CheckoutPricingService $checkoutPricing,
        private readonly CouponReservationService $couponReservations,
        private readonly PaymentFulfillmentService $fulfillment,
        private readonly TrialEligibilityService $trialEligibility,
    ) {}

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function createMobilePaymentIntent(User $user, Request $request): array
    {
        return [
            'ok' => false,
            'message' => 'Mobile payment checkout is unavailable. Complete purchases through the Bangladesh SSLCOMMERZ checkout.',
            'status' => 410,
        ];
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function verifyMobilePaymentIntent(User $user, string $paymentIntentId): array
    {
        return [
            'ok' => false,
            'message' => 'Mobile payment verification is disabled. Use the Bangladesh SSLCOMMERZ checkout for new purchases.',
            'status' => 410,
        ];
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function createSubscriptionSession(
        string $paymentMethod,
        Plan $plan,
        float $price,
        string $currency,
        User $user,
        ?int $promotionId,
        string $frontendUrl,
        ?string $reservationToken = null
    ): array {
        if (strtolower(trim($paymentMethod)) !== 'sslcommerz') {
            return $this->rejectUnsupportedGateway($reservationToken, 'Only SSLCOMMERZ is active for Bangladesh web checkout.', 422);
        }

        return $this->createSslcommerzSubscriptionSession($plan, $price, $currency, $user, $promotionId, $reservationToken);
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    private function createSslcommerzSubscriptionSession(
        Plan $plan,
        float $price,
        string $currency,
        User $user,
        ?int $promotionId,
        ?string $reservationToken
    ): array {
        $sslcommerz = app(SslcommerzService::class);
        $currency = 'BDT';
        $amountMinor = SslcommerzValidationService::decimalToMinor(number_format($price, 2, '.', ''), 2);
        $tranId = 'SSLCZ-'.strtoupper(str_replace('-', '', (string) Str::uuid()));

        $payment = VerifiedPayment::query()->create([
            'gateway' => 'sslcommerz',
            'provider_reference' => $tranId,
            'user_id' => $user->id,
            'purchase_type' => 'subscription',
            'purchase_id' => $plan->id,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'gateway_metadata' => [
                'status' => SslcommerzValidationService::STATE_INITIATED,
                'sandbox' => $sslcommerz->isSandbox(),
                'store_id' => $sslcommerz->currentStoreId(),
                'promotion_id' => $promotionId,
                'coupon_reservation' => $reservationToken,
            ],
        ]);

        try {
            $session = $sslcommerz->createSession([
                'total_amount' => number_format($price, 2, '.', ''),
                'currency' => $currency,
                'tran_id' => $tranId,
                'success_url' => url('/api/v3/payments/sslcommerz/success'),
                'fail_url' => url('/api/v3/payments/sslcommerz/fail'),
                'cancel_url' => url('/api/v3/payments/sslcommerz/cancel'),
                'ipn_url' => url('/api/webhooks/sslcommerz/ipn'),
                'cus_name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->name ?? 'Customer'),
                'cus_email' => (string) $user->email,
                'cus_phone' => (string) (request()->input('cus_phone') ?: $user->mobile ?: ''),
                'product_name' => $plan->name.' Subscription',
                'product_category' => 'OTT Subscription',
                'value_a' => 'subscription',
                'value_b' => (string) $plan->id,
                'value_c' => (string) $user->id,
            ]);

            $this->couponReservations->bind($reservationToken, 'sslcommerz', $tranId);
            $payment->forceFill([
                'gateway_metadata' => array_merge($payment->gateway_metadata ?? [], [
                    'status' => 'pending',
                    'sessionkey' => $session['sessionkey'],
                ]),
            ])->save();

            return [
                'ok' => true,
                'data' => [
                    'gateway' => 'sslcommerz',
                    'tran_id' => $tranId,
                    'sessionkey' => $session['sessionkey'],
                    'redirect_url' => $session['gateway_page_url'],
                ],
                'message' => 'SSLCOMMERZ checkout session created.',
            ];
        } catch (Exception $e) {
            $this->couponReservations->release($reservationToken);
            $payment->forceFill([
                'gateway_metadata' => array_merge($payment->gateway_metadata ?? [], [
                    'status' => 'init_failed',
                    'error' => substr($e->getMessage(), 0, 255),
                ]),
            ])->save();
            Log::error('SSLCOMMERZ subscription session creation failed.', ['exception' => $e::class]);

            return ['ok' => false, 'message' => 'Unable to initialize SSLCOMMERZ payment. Please try again.', 'status' => 502];
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function verifySubscriptionPayment(User $user, array $input): array
    {
        $gateway = strtolower(trim((string) ($input['gateway'] ?? '')));
        if ($gateway !== 'sslcommerz') {
            return ['ok' => false, 'message' => 'Only Bangladesh SSLCOMMERZ payments can activate new subscriptions.', 'status' => 410];
        }

        try {
            return $this->verifySslcommerzPayment($user, $input, 'subscription');
        } catch (Exception $e) {
            Log::error('Subscription payment verification failed.', ['gateway' => $gateway, 'exception' => $e::class]);

            return ['ok' => false, 'message' => 'Payment verification failed. Please contact support if you were charged.', 'status' => 500];
        }
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function createPayPerViewSession(
        string $paymentMethod,
        object $content,
        string $contentType,
        float $finalPrice,
        string $currency,
        User $user,
        string $frontendUrl
    ): array {
        if (strtolower(trim($paymentMethod)) !== 'sslcommerz') {
            return ['ok' => false, 'message' => 'Only SSLCOMMERZ is active for Bangladesh web checkout.', 'status' => 422];
        }

        return $this->createSslcommerzPayPerViewSession($content, $contentType, $finalPrice, $currency, $user);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function verifyPayPerViewPayment(User $user, array $input): array
    {
        $gateway = strtolower(trim((string) ($input['gateway'] ?? '')));
        if ($gateway !== 'sslcommerz') {
            return ['ok' => false, 'message' => 'Only Bangladesh SSLCOMMERZ payments can unlock new rentals.', 'status' => 410];
        }

        try {
            return $this->verifySslcommerzPayment($user, $input, 'pay_per_view');
        } catch (Exception $e) {
            Log::error('PPV payment verification failed.', ['gateway' => $gateway, 'exception' => $e::class]);

            return ['ok' => false, 'message' => 'Payment verification failed. Please contact support if you were charged.', 'status' => 500];
        }
    }

    /**
     * @return array{ok: false, message: string, status: int}
     */
    private function rejectUnsupportedGateway(?string $reservationToken, string $message, int $status): array
    {
        $this->couponReservations->release($reservationToken);

        return ['ok' => false, 'message' => $message, 'status' => $status];
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    private function createSslcommerzPayPerViewSession(
        object $content,
        string $contentType,
        float $finalPrice,
        string $currency,
        User $user
    ): array {
        $sslcommerz = app(SslcommerzService::class);
        $currency = 'BDT';
        $amountMinor = SslcommerzValidationService::decimalToMinor(number_format($finalPrice, 2, '.', ''), 2);
        $tranId = 'SSLCZ-'.strtoupper(str_replace('-', '', (string) Str::uuid()));

        $payment = VerifiedPayment::query()->create([
            'gateway' => 'sslcommerz',
            'provider_reference' => $tranId,
            'user_id' => $user->id,
            'purchase_type' => 'pay_per_view',
            'purchase_id' => $content->id,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'gateway_metadata' => [
                'status' => SslcommerzValidationService::STATE_INITIATED,
                'sandbox' => $sslcommerz->isSandbox(),
                'store_id' => $sslcommerz->currentStoreId(),
                'content_type' => $contentType,
            ],
        ]);

        try {
            $session = $sslcommerz->createSession([
                'total_amount' => number_format($finalPrice, 2, '.', ''),
                'currency' => $currency,
                'tran_id' => $tranId,
                'success_url' => url('/api/v3/payments/sslcommerz/success'),
                'fail_url' => url('/api/v3/payments/sslcommerz/fail'),
                'cancel_url' => url('/api/v3/payments/sslcommerz/cancel'),
                'ipn_url' => url('/api/webhooks/sslcommerz/ipn'),
                'cus_name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->name ?? 'Customer'),
                'cus_email' => (string) $user->email,
                'cus_phone' => (string) (request()->input('cus_phone') ?: $user->mobile ?: ''),
                'product_name' => 'Pay-Per-View: '.($content->name ?? 'Content'),
                'product_category' => 'OTT PPV',
                'value_a' => 'pay_per_view',
                'value_b' => (string) $content->id,
                'value_c' => (string) $user->id,
                'value_d' => $contentType,
            ]);

            $payment->forceFill([
                'gateway_metadata' => array_merge($payment->gateway_metadata ?? [], [
                    'status' => 'pending',
                    'sessionkey' => $session['sessionkey'],
                ]),
            ])->save();

            return [
                'ok' => true,
                'data' => [
                    'gateway' => 'sslcommerz',
                    'tran_id' => $tranId,
                    'sessionkey' => $session['sessionkey'],
                    'redirect_url' => $session['gateway_page_url'],
                ],
                'message' => 'SSLCOMMERZ checkout session created.',
            ];
        } catch (Exception $e) {
            $payment->forceFill([
                'gateway_metadata' => array_merge($payment->gateway_metadata ?? [], [
                    'status' => 'init_failed',
                    'error' => substr($e->getMessage(), 0, 255),
                ]),
            ])->save();
            Log::error('SSLCOMMERZ PPV session creation failed.', ['exception' => $e::class]);

            return ['ok' => false, 'message' => 'Unable to initialize SSLCOMMERZ payment. Please try again.', 'status' => 502];
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    private function verifySslcommerzPayment(User $user, array $input, string $expectedPurchaseType): array
    {
        $tranId = trim((string) ($input['tran_id'] ?? ''));
        if ($tranId === '') {
            return ['ok' => false, 'message' => 'Missing SSLCOMMERZ transaction identifier.', 'status' => 422];
        }

        $payment = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->where('provider_reference', $tranId)
            ->where('user_id', $user->id)
            ->where('purchase_type', $expectedPurchaseType)
            ->first();

        if (! $payment) {
            return ['ok' => false, 'message' => 'SSLCOMMERZ transaction record not found for this account.', 'status' => 404];
        }

        $result = app(SslcommerzValidationService::class)->validateAndFulfill(
            $tranId,
            isset($input['val_id']) ? (string) $input['val_id'] : null
        );

        if (in_array($result['status'], [SslcommerzValidationService::STATE_RISK_HELD, SslcommerzValidationService::STATE_RISK_REJECTED], true)) {
            return ['ok' => false, 'message' => $result['message'] ?? 'Payment is held for risk verification.', 'status' => 409];
        }

        if ($result['status'] !== 'fulfilled') {
            return ['ok' => false, 'message' => $result['message'] ?? 'SSLCOMMERZ payment has not been validated.', 'status' => 400];
        }

        $refreshed = $result['payment'];
        if ($expectedPurchaseType === 'subscription') {
            $subscription = Subscription::query()->find($refreshed->fulfillment_id);

            return ['ok' => true, 'data' => ['subscription' => $subscription ? new SubscriptionResource($subscription) : null], 'message' => 'Subscription activated successfully.'];
        }

        return ['ok' => true, 'data' => ['ppv' => PayPerView::query()->find($refreshed->fulfillment_id)], 'message' => 'Pay-per-view rental unlocked successfully.'];
    }
}
