<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Models\VerifiedPayment;
use App\Support\Playback\TrustedCountryResolver;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Transformers\SubscriptionResource;
use Razorpay\Api\Api as RazorpayApi;
use RuntimeException;
use Stripe\StripeClient;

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
            'message' => 'Stripe mobile payments are disabled. Use the Bangladesh SSLCOMMERZ checkout for new purchases.',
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
        return match ($paymentMethod) {
            'sslcommerz' => $this->createSslcommerzSubscriptionSession($plan, $price, $currency, $user, $promotionId, $reservationToken),
            'stripe', 'razorpay', 'paystack', 'paypal' => $this->rejectUnsupportedGateway($reservationToken, 'Only SSLCOMMERZ is active for Bangladesh web checkout.', 422),
            default => $this->rejectUnsupportedGateway($reservationToken, "Payment method [{$paymentMethod}] is not supported for web checkout.", 400),
        };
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
        $tranId = 'SSLCZ-'.strtoupper(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()));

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
        $gateway = strtolower((string) $input['gateway']);
        if ($gateway !== 'sslcommerz') {
            return ['ok' => false, 'message' => 'Only Bangladesh SSLCOMMERZ payments can activate new subscriptions.', 'status' => 410];
        }

        try {
            if ($gateway === 'sslcommerz') {
                return $this->verifySslcommerzPayment($user, $input, 'subscription');
            }
            if ($gateway === 'stripe') {
                $stripe = new StripeClient(GetpaymentMethod('stripe_secretkey'));
                $session = $stripe->checkout->sessions->retrieve((string) $input['session_id']);
                $metadata = $session->metadata;
                $expectedCurrency = strtoupper((string) ($metadata->currency ?? (GetcurrentCurrency() ?: 'USD')));
                $expectedAmount = isset($metadata->amount_minor) ? (int) $metadata->amount_minor : null;

                if ($session->payment_status !== 'paid'
                    || (string) ($metadata->user_id ?? '') !== (string) $user->id
                    || strtoupper((string) $session->currency) !== $expectedCurrency
                    || ($expectedAmount !== null && (int) $session->amount_total !== $expectedAmount)) {
                    return ['ok' => false, 'message' => 'Stripe payment is incomplete or does not match this account.', 'status' => 400];
                }

                $plan = Plan::where('id', (int) ($metadata->plan_id ?? 0))->where('status', 1)->first();
                if (! $plan) {
                    return ['ok' => false, 'message' => 'The plan associated with this payment is unavailable.', 'status' => 404];
                }

                $subscription = $this->fulfillment->fulfillVerifiedPayment(
                    'stripe',
                    (string) ($session->payment_intent ?: $session->id),
                    $user->id,
                    'subscription',
                    $plan->id,
                    (int) $session->amount_total,
                    strtoupper((string) $session->currency),
                    ! empty($metadata->promotion_id) ? (int) $metadata->promotion_id : null,
                    null,
                    ! empty($metadata->coupon_reservation) ? (string) $metadata->coupon_reservation : null
                );

                return ['ok' => true, 'data' => ['subscription' => new SubscriptionResource($subscription)], 'message' => 'Subscription activated successfully.'];
            }

            if ($gateway === 'razorpay') {
                $api = new RazorpayApi(GetpaymentMethod('razorpay_publickey'), GetpaymentMethod('razorpay_secretkey'));
                $api->utility->verifyPaymentSignature([
                    'razorpay_order_id' => $input['order_id'],
                    'razorpay_payment_id' => $input['payment_id'],
                    'razorpay_signature' => $input['signature'],
                ]);

                $order = $api->order->fetch((string) $input['order_id']);
                $notes = $order['notes'] ?? [];
                $expectedCurrency = strtoupper((string) ($notes['currency'] ?? (GetcurrentCurrency() ?: 'USD')));
                $expectedAmount = isset($notes['amount_minor']) ? (int) $notes['amount_minor'] : null;

                if ((string) ($notes['user_id'] ?? '') !== (string) $user->id
                    || ($notes['purchase_type'] ?? '') !== 'subscription'
                    || strtoupper((string) ($order['currency'] ?? '')) !== $expectedCurrency
                    || ($expectedAmount !== null && (int) ($order['amount'] ?? 0) !== $expectedAmount)) {
                    return ['ok' => false, 'message' => 'Razorpay order does not belong to this account.', 'status' => 403];
                }

                $payment = $api->payment->fetch((string) $input['payment_id']);
                if ($payment->status !== 'captured'
                    || (string) ($payment->order_id ?? '') !== (string) $input['order_id']
                    || (int) $payment->amount !== (int) ($order['amount'] ?? 0)
                    || strtoupper((string) $payment->currency) !== strtoupper((string) ($order['currency'] ?? ''))) {
                    return ['ok' => false, 'message' => 'Razorpay payment is not captured for this order.', 'status' => 400];
                }

                $planId = (int) ($notes['plan_id'] ?? 0);
                if (! empty($input['plan_id']) && (int) $input['plan_id'] !== $planId) {
                    return ['ok' => false, 'message' => 'Requested plan does not match the paid order.', 'status' => 422];
                }
                $plan = Plan::where('id', $planId)->where('status', 1)->first();
                if (! $plan) {
                    return ['ok' => false, 'message' => 'The plan associated with this order is unavailable.', 'status' => 404];
                }

                $subscription = $this->fulfillment->fulfillVerifiedPayment(
                    'razorpay',
                    (string) $payment->id,
                    $user->id,
                    'subscription',
                    $plan->id,
                    (int) $payment->amount,
                    strtoupper((string) $payment->currency),
                    ! empty($notes['promotion_id']) ? (int) $notes['promotion_id'] : null,
                    null,
                    ! empty($notes['coupon_reservation']) ? (string) $notes['coupon_reservation'] : null
                );

                return ['ok' => true, 'data' => ['subscription' => new SubscriptionResource($subscription)], 'message' => 'Subscription activated successfully.'];
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.GetpaymentMethod('paystack_secretkey'),
            ])->get('https://api.paystack.co/transaction/verify/'.urlencode((string) $input['reference']));
            $body = $response->json();
            $data = $body['data'] ?? [];
            $metadata = $data['metadata'] ?? [];
            $expectedCurrency = strtoupper((string) ($metadata['currency'] ?? (GetcurrentCurrency() ?: 'USD')));
            $expectedAmount = isset($metadata['amount_minor']) ? (int) $metadata['amount_minor'] : null;

            if (! $response->successful() || ! ($body['status'] ?? false) || ($data['status'] ?? '') !== 'success'
                || (string) ($metadata['user_id'] ?? '') !== (string) $user->id
                || strtolower((string) ($data['customer']['email'] ?? '')) !== strtolower((string) $user->email)
                || strtoupper((string) ($data['currency'] ?? '')) !== $expectedCurrency
                || ($expectedAmount !== null && (int) ($data['amount'] ?? 0) !== $expectedAmount)) {
                return ['ok' => false, 'message' => 'Paystack payment could not be verified for this account.', 'status' => 400];
            }

            $plan = Plan::where('id', (int) ($metadata['plan_id'] ?? 0))->where('status', 1)->first();
            if (! $plan) {
                return ['ok' => false, 'message' => 'The plan associated with this payment is unavailable.', 'status' => 404];
            }

            $subscription = $this->fulfillment->fulfillVerifiedPayment(
                'paystack',
                (string) $input['reference'],
                $user->id,
                'subscription',
                $plan->id,
                (int) $data['amount'],
                strtoupper((string) $data['currency']),
                ! empty($metadata['promotion_id']) ? (int) $metadata['promotion_id'] : null,
                null,
                ! empty($metadata['coupon_reservation']) ? (string) $metadata['coupon_reservation'] : null
            );

            return ['ok' => true, 'data' => ['subscription' => new SubscriptionResource($subscription)], 'message' => 'Subscription activated successfully.'];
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
        $amountMinor = $this->checkoutPricing->toMinorUnits($finalPrice, $currency, $paymentMethod);

        if ($paymentMethod === 'sslcommerz') {
            return $this->createSslcommerzPayPerViewSession($content, $contentType, $finalPrice, $currency, $user);
        }

        if (in_array($paymentMethod, ['stripe', 'razorpay', 'paystack', 'paypal'], true)) {
            return ['ok' => false, 'message' => 'Only SSLCOMMERZ is active for Bangladesh web checkout.', 'status' => 422];
        }

        if ($paymentMethod === 'stripe') {
            try {
                $stripe = new StripeClient(GetpaymentMethod('stripe_secretkey'));
                $checkoutSession = $stripe->checkout->sessions->create([
                    'payment_method_types' => ['card'],
                    'customer_email' => $user->email,
                    'line_items' => [[
                        'price_data' => [
                            'currency' => strtolower($currency),
                            'product_data' => ['name' => 'Pay-Per-View: '.($content->name ?? 'Content')],
                            'unit_amount' => $amountMinor,
                        ],
                        'quantity' => 1,
                    ]],
                    'mode' => 'payment',
                    'metadata' => [
                        'movie_id' => (string) $content->id,
                        'type' => $contentType,
                        'is_ppv' => '1',
                        'user_id' => (string) $user->id,
                    ],
                    'success_url' => "{$frontendUrl}/payment-success?gateway=stripe&session_id={CHECKOUT_SESSION_ID}&is_ppv=1",
                    'cancel_url' => "{$frontendUrl}/movies",
                ]);

                return [
                    'ok' => true,
                    'data' => [
                        'redirect_url' => $checkoutSession->url,
                        'session_id' => $checkoutSession->id,
                    ],
                    'message' => 'Stripe checkout initiated.',
                ];
            } catch (Exception $e) {
                Log::error('Stripe PPV checkout creation failed.', ['exception' => $e::class]);

                return ['ok' => false, 'message' => 'Unable to start payment. Please try again.', 'status' => 502];
            }
        }

        try {
            $razorpayKey = GetpaymentMethod('razorpay_publickey');
            $api = new RazorpayApi($razorpayKey, GetpaymentMethod('razorpay_secretkey'));
            $order = $api->order->create([
                'receipt' => 'ppv_'.bin2hex(random_bytes(12)),
                'amount' => $amountMinor,
                'currency' => $currency,
                'payment_capture' => 1,
                'notes' => [
                    'purchase_type' => 'pay_per_view',
                    'user_id' => (string) $user->id,
                    'content_id' => (string) $content->id,
                    'content_type' => $contentType,
                ],
            ]);

            return [
                'ok' => true,
                'data' => [
                    'key' => $razorpayKey,
                    'amount' => $amountMinor,
                    'currency' => $currency,
                    'name' => config('app.name'),
                    'description' => 'Rental: '.($content->name ?? 'Content'),
                    'order_id' => $order['id'],
                    'prefill' => ['name' => $user->name, 'email' => $user->email, 'contact' => $user->phone ?? ''],
                ],
                'message' => 'Razorpay order created successfully.',
            ];
        } catch (Exception $e) {
            Log::error('Razorpay PPV order creation failed.', ['exception' => $e::class]);

            return ['ok' => false, 'message' => 'Unable to start payment. Please try again.', 'status' => 502];
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    public function verifyPayPerViewPayment(User $user, array $input): array
    {
        $gateway = strtolower((string) $input['gateway']);
        if ($gateway !== 'sslcommerz') {
            return ['ok' => false, 'message' => 'Only Bangladesh SSLCOMMERZ payments can unlock new rentals.', 'status' => 410];
        }

        try {
            if ($gateway === 'sslcommerz') {
                return $this->verifySslcommerzPayment($user, $input, 'pay_per_view');
            }
            if ($gateway === 'stripe') {
                $stripe = new StripeClient(GetpaymentMethod('stripe_secretkey'));
                $session = $stripe->checkout->sessions->retrieve((string) $input['session_id']);
                $metadata = $session->metadata;
                if ($session->payment_status !== 'paid' || (string) ($metadata->is_ppv ?? '') !== '1'
                    || (string) ($metadata->user_id ?? '') !== (string) $user->id
                    || strtoupper((string) $session->currency) !== strtoupper(GetcurrentCurrency() ?: 'USD')) {
                    return ['ok' => false, 'message' => 'Payment is incomplete or does not match this account.', 'status' => 400];
                }

                $contentId = (int) ($metadata->movie_id ?? 0);
                $contentType = (string) ($metadata->type ?? '');
                $content = $this->checkoutPricing->resolveContentModel($contentType, $contentId);
                if (! $content) {
                    return ['ok' => false, 'message' => 'Content associated with this payment was not found.', 'status' => 404];
                }

                $ppv = $this->fulfillment->fulfillVerifiedPayment(
                    'stripe',
                    (string) ($session->payment_intent ?: $session->id),
                    $user->id,
                    'pay_per_view',
                    $content->id,
                    (int) $session->amount_total,
                    strtoupper((string) $session->currency),
                    null,
                    $contentType
                );

                return ['ok' => true, 'data' => ['ppv' => $ppv], 'message' => 'Pay-per-view rental unlocked successfully.'];
            }

            $api = new RazorpayApi(GetpaymentMethod('razorpay_publickey'), GetpaymentMethod('razorpay_secretkey'));
            $api->utility->verifyPaymentSignature([
                'razorpay_order_id' => $input['order_id'],
                'razorpay_payment_id' => $input['payment_id'],
                'razorpay_signature' => $input['signature'],
            ]);
            $order = $api->order->fetch((string) $input['order_id']);
            $notes = $order['notes'] ?? [];
            if ((string) ($notes['user_id'] ?? '') !== (string) $user->id || ($notes['purchase_type'] ?? '') !== 'pay_per_view') {
                return ['ok' => false, 'message' => 'Razorpay order does not belong to this account.', 'status' => 403];
            }

            $contentId = (int) ($notes['content_id'] ?? 0);
            $contentType = (string) ($notes['content_type'] ?? '');
            $content = $this->checkoutPricing->resolveContentModel($contentType, $contentId);
            if (! $content) {
                return ['ok' => false, 'message' => 'Content associated with this order was not found.', 'status' => 404];
            }

            $payment = $api->payment->fetch((string) $input['payment_id']);
            if ($payment->status !== 'captured'
                || (string) ($payment->order_id ?? '') !== (string) $input['order_id']
                || (int) $payment->amount !== (int) ($order['amount'] ?? 0)
                || strtoupper((string) $payment->currency) !== strtoupper((string) ($order['currency'] ?? ''))) {
                return ['ok' => false, 'message' => 'Razorpay payment is not captured for this order.', 'status' => 400];
            }

            $ppv = $this->fulfillment->fulfillVerifiedPayment(
                'razorpay',
                (string) $payment->id,
                $user->id,
                'pay_per_view',
                $content->id,
                (int) $payment->amount,
                strtoupper((string) $payment->currency),
                null,
                $contentType
            );

            return ['ok' => true, 'data' => ['ppv' => $ppv], 'message' => 'Pay-per-view rental unlocked successfully.'];
        } catch (Exception $e) {
            Log::error('PPV payment verification failed.', ['gateway' => $gateway, 'exception' => $e::class]);

            return ['ok' => false, 'message' => 'Payment verification failed. Please contact support if you were charged.', 'status' => 500];
        }
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    private function createStripeSubscriptionSession(
        Plan $plan,
        float $price,
        string $currency,
        User $user,
        ?int $promotionId,
        string $frontendUrl,
        ?string $reservationToken = null
    ): array {
        $stripe = new StripeClient(GetpaymentMethod('stripe_secretkey'));
        $unitAmount = $this->checkoutPricing->toMinorUnits($price, $currency);

        try {
            $session = $stripe->checkout->sessions->create([
                'payment_method_types' => ['card'],
                'customer_email' => $user->email,
                'line_items' => [[
                    'price_data' => [
                        'currency' => strtolower($currency),
                        'product_data' => ['name' => 'Subscription Plan: '.$plan->name],
                        'unit_amount' => $unitAmount,
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'metadata' => [
                    'plan_id' => (string) $plan->id,
                    'promotion_id' => (string) ($promotionId ?? ''),
                    'coupon_reservation' => (string) ($reservationToken ?? ''),
                    'user_id' => (string) $user->id,
                    'amount_minor' => (string) $unitAmount,
                    'currency' => strtoupper($currency),
                ],
                'payment_intent_data' => ['metadata' => [
                    'purchase_type' => 'subscription',
                    'purchase_id' => (string) $plan->id,
                    'plan_id' => (string) $plan->id,
                    'promotion_id' => (string) ($promotionId ?? ''),
                    'coupon_reservation' => (string) ($reservationToken ?? ''),
                    'user_id' => (string) $user->id,
                    'amount_minor' => (string) $unitAmount,
                    'currency' => strtoupper($currency),
                ]],
                'success_url' => "{$frontendUrl}/payment-success?gateway=stripe&session_id={CHECKOUT_SESSION_ID}",
                'cancel_url' => "{$frontendUrl}/pricing",
            ]);

            $this->couponReservations->bind($reservationToken, 'stripe', $session->id);

            return [
                'ok' => true,
                'data' => ['redirect_url' => $session->url, 'session_id' => $session->id],
                'message' => 'Stripe checkout session created successfully.',
            ];
        } catch (Exception) {
            $this->couponReservations->release($reservationToken);
            Log::error('Sensitive or user-provided values omitted from logs');

            return ['ok' => false, 'message' => 'Unable to start payment. Please try again.', 'status' => 502];
        }
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    private function createRazorpaySubscriptionOrder(
        Plan $plan,
        float $price,
        string $currency,
        User $user,
        ?int $promotionId,
        ?string $reservationToken = null
    ): array {
        $razorpayKey = GetpaymentMethod('razorpay_publickey');
        $api = new RazorpayApi($razorpayKey, GetpaymentMethod('razorpay_secretkey'));
        $amountMinor = $this->checkoutPricing->toMinorUnits($price, $currency, 'razorpay');

        try {
            $order = $api->order->create([
                'receipt' => 'sub_'.bin2hex(random_bytes(12)),
                'amount' => $amountMinor,
                'currency' => strtoupper($currency),
                'payment_capture' => 1,
                'notes' => [
                    'purchase_type' => 'subscription',
                    'user_id' => (string) $user->id,
                    'plan_id' => (string) $plan->id,
                    'promotion_id' => (string) ($promotionId ?? ''),
                    'coupon_reservation' => (string) ($reservationToken ?? ''),
                    'amount_minor' => (string) $amountMinor,
                    'currency' => strtoupper($currency),
                ],
            ]);

            $this->couponReservations->bind($reservationToken, 'razorpay', (string) $order['id']);

            return [
                'ok' => true,
                'data' => [
                    'key' => $razorpayKey,
                    'amount' => $amountMinor,
                    'currency' => strtoupper($currency),
                    'name' => config('app.name'),
                    'description' => "Subscription Plan: {$plan->name}",
                    'order_id' => $order['id'],
                    'plan_id' => $plan->id,
                    'promotion_id' => $promotionId,
                    'prefill' => ['name' => $user->name, 'email' => $user->email, 'contact' => $user->phone ?? ''],
                ],
                'message' => 'Razorpay order created successfully.',
            ];
        } catch (Exception $e) {
            $this->couponReservations->release($reservationToken);
            Log::error('Razorpay subscription order creation failed.', ['exception' => $e::class]);

            return ['ok' => false, 'message' => 'Unable to start payment. Please try again.', 'status' => 502];
        }
    }

    /**
     * @return array{ok: true, data: array<string, mixed>, message: string}|array{ok: false, message: string, status: int}
     */
    private function createPaystackSubscriptionTransaction(
        Plan $plan,
        float $price,
        string $currency,
        User $user,
        ?int $promotionId,
        string $frontendUrl,
        ?string $reservationToken = null
    ): array {
        $secretKey = GetpaymentMethod('paystack_secretkey');
        $amountMinor = $this->checkoutPricing->toMinorUnits($price, $currency, 'paystack');
        $callbackUrl = "{$frontendUrl}/payment-success?gateway=paystack&plan_id={$plan->id}";

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$secretKey,
        ])->post('https://api.paystack.co/transaction/initialize', [
            'email' => $user->email,
            'amount' => $amountMinor,
            'currency' => strtoupper($currency),
            'callback_url' => $callbackUrl,
            'metadata' => [
                'purchase_type' => 'subscription',
                'plan_id' => $plan->id,
                'promotion_id' => $promotionId,
                'coupon_reservation' => $reservationToken,
                'user_id' => $user->id,
                'amount_minor' => $amountMinor,
                'currency' => strtoupper($currency),
            ],
        ]);

        $body = $response->json();
        if ($body['status'] ?? false) {
            $this->couponReservations->bind($reservationToken, 'paystack', (string) $body['data']['reference']);

            return [
                'ok' => true,
                'data' => [
                    'redirect_url' => $body['data']['authorization_url'],
                    'reference' => $body['data']['reference'],
                ],
                'message' => 'Paystack checkout initiated.',
            ];
        }

        $this->couponReservations->release($reservationToken);

        return ['ok' => false, 'message' => $body['message'] ?? 'Paystack initiation failed.', 'status' => 400];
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
        $tranId = 'SSLCZ-'.strtoupper(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()));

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

        return ['ok' => true, 'data' => ['ppv' => \Modules\Frontend\Models\PayPerView::query()->find($refreshed->fulfillment_id)], 'message' => 'Pay-per-view rental unlocked successfully.'];
    }
}
