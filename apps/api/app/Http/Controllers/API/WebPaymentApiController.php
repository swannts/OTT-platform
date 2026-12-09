<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Payments\CalculatePayPerViewPriceRequest;
use App\Http\Requests\API\Payments\CalculateSubscriptionPriceRequest;
use App\Http\Requests\API\Payments\CreateMobilePaymentIntentRequest;
use App\Http\Requests\API\Payments\DecryptPaymentUrlRequest;
use App\Http\Requests\API\Payments\GetPlansRequest;
use App\Http\Requests\API\Payments\GetTrialEligibilityRequest;
use App\Http\Requests\API\Payments\PaymentWebhookRequest;
use App\Http\Requests\API\Payments\ProcessPayPerViewPaymentRequest;
use App\Http\Requests\API\Payments\ProcessSubscriptionPaymentRequest;
use App\Http\Requests\API\Payments\UserSubscriptionRequest;
use App\Http\Requests\API\Payments\ValidateCouponRequest;
use App\Http\Requests\API\Payments\VerifyMobilePaymentIntentRequest;
use App\Http\Requests\API\Payments\VerifyPayPerViewPaymentRequest;
use App\Http\Requests\API\Payments\VerifySubscriptionPaymentRequest;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Models\VerifiedPayment;
use App\Services\Payments\CheckoutPricingService;
use App\Services\Payments\CouponReservationService;
use App\Services\Payments\PaymentFulfillmentService;
use App\Services\Payments\PaymentGatewayCheckoutService;
use App\Services\Payments\ProviderWebhookService;
use App\Services\Payments\TrialEligibilityService;
use App\Services\Payments\TrialEnrollmentService;
use App\Support\Playback\TrustedCountryResolver;
use Carbon\Carbon;
use Exception;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Coupon\Models\Coupon;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Frontend\Models\PayPerView;
use Modules\Frontend\Models\PayperviewTransaction;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Models\SubscriptionTransactions;
use Modules\Subscriptions\Services\PlanPricingService;
use Modules\Subscriptions\Trait\SubscriptionTrait;
use Modules\Subscriptions\Transformers\PlanResource;
use Modules\Subscriptions\Transformers\SubscriptionResource;
use Modules\Tax\Models\Tax;
use Modules\Video\Models\Video;
use Stripe\StripeClient;
use Stripe\Webhook;

class WebPaymentApiController extends Controller
{
    use SubscriptionTrait;

    public function __construct(
        private readonly PlanPricingService $planPricing,
        private readonly CheckoutPricingService $checkoutPricing,
        private readonly CouponReservationService $couponReservations,
        private readonly PaymentFulfillmentService $fulfillment,
        private readonly PaymentGatewayCheckoutService $gatewayCheckout,
        private readonly ProviderWebhookService $providerWebhooks,
        private readonly TrialEligibilityService $trialEligibility,
    ) {
    }

    /**
     * Get all active subscription plans with full limitations and pricing
     */
    public function getPlans(GetPlansRequest $request)
    {
        $plans = Plan::with(['planLimitation', 'regionalPrices'])
            ->where('status', 1)
            ->orderBy('level', 'asc')
            ->get();

        $plans->each(function (Plan $plan) use ($request): void {
            $resolved = $this->planPricing->resolve($plan, $request);
            $plan->setAttribute('display_price', $resolved['amount']);
            $plan->setAttribute('display_total_price', $resolved['discounted_amount']);
            $plan->setAttribute('display_currency', $resolved['currency']);
            $plan->setAttribute('pricing_country', $resolved['country_code']);
        });

        return ApiResponse::success(PlanResource::collection($plans), 'Plans retrieved successfully', 200);
    }

    public function getTrialEligibility(GetTrialEligibilityRequest $request)
    {
        $plan = Plan::findByRouteIdentifier($request->input('plan_id'));
        if ($plan && (int) $plan->status !== 1) {
            $plan = null;
        }
        if (! $plan) {
            return ApiResponse::error('Selected plan is invalid or inactive.', 404);
        }

        $countryCode = $request->filled('country_code')
            ? strtoupper(trim((string) $request->input('country_code')))
            : null;

        return ApiResponse::success(
            $this->resolveTrialEligibility($request->user(), $plan, $request, $countryCode),
            'Trial eligibility evaluated.',
            200
        );
    }

    public function createTrialEnrollment(UserSubscriptionRequest $request, TrialEnrollmentService $enrollments)
    {
        return ApiResponse::error(
            'International SetupIntent trial enrollment is disabled for Bangladesh checkout. Eligible users can start a free trial without storing a card.',
            422
        );
    }

    /**
     * Calculate subscription price, applying discount, coupon, and taxes
     */
    public function calculateSubscriptionPrice(CalculateSubscriptionPriceRequest $request)
    {
        $plan = Plan::findByRouteIdentifier($request->input('plan_id'));
        $plan?->load('planLimitation');
        if ($plan && (int) $plan->status !== 1) {
            $plan = null;
        }
        if (! $plan) {
            return ApiResponse::error('Selected plan is invalid or inactive.', 404);
        }

        $user = $request->user('sanctum') ?? $request->user();
        $result = $this->checkoutPricing->calculateSubscription($plan, $request, $user?->id ?? Auth::id());
        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        $data = $result['data'];
        if ($user instanceof User) {
            $data['trial_eligibility'] = $this->resolveTrialEligibility($user, $plan, $request);
        }

        return ApiResponse::success($data, 'Price calculated successfully', 200);
    }

    /** Create a Stripe PaymentIntent for the authenticated mobile checkout. */
    public function createMobilePaymentIntent(CreateMobilePaymentIntentRequest $request)
    {
        $result = $this->gatewayCheckout->createMobilePaymentIntent(Auth::user(), $request);
        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        return ApiResponse::success($result['data'], $result['message'], 200);
    }

    /** Verify Stripe directly on the server and fulfill a mobile purchase once. */
    public function verifyMobilePaymentIntent(VerifyMobilePaymentIntentRequest $request)
    {
        $result = $this->gatewayCheckout->verifyMobilePaymentIntent(Auth::user(), (string) $request->payment_intent_id);
        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        return ApiResponse::success($result['data'], $result['message'], 200);
    }

    /** Receive provider-confirmed Stripe payments even if the client disconnects. */
    public function stripeWebhook(PaymentWebhookRequest $request)
    {
        $secret = (string) config('services.stripe.webhook_secret', env('STRIPE_WEBHOOK_SECRET', ''));
        if ($secret === '') {
            return ApiResponse::error('Stripe webhook is not configured.', 503);
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                $secret
            );
        } catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $e) {
            return ApiResponse::error('Invalid Stripe webhook signature or payload.', 400);
        }

        $stripeObject = $event->data->object;
        $stripeData = $stripeObject->toArray();
        $providerReference = (string) ($stripeData['payment_intent'] ?? $stripeData['id'] ?? '');
        $eventId = (string) $event->id;
        if (! $this->providerWebhooks->beginEvent('stripe', $eventId, (string) $event->type, $providerReference, $request->getContent())) {
            return response()->json(['received' => true, 'duplicate' => true], 200);
        }

        try {
            $object = $event->data->object;
            if ($event->type === 'payment_intent.succeeded') {
                $payment = $object->toArray();
                $this->providerWebhooks->fulfillStripeWebhookPayment($payment, (string) $payment['id'], (int) ($payment['amount_received'] ?? $payment['amount'] ?? 0));
            } elseif (in_array($event->type, ['checkout.session.expired', 'payment_intent.canceled'], true)) {
                $this->releaseCouponReservation((string) ($object->metadata->coupon_reservation ?? '') ?: null);
            } elseif (in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
                $session = $object->toArray();
                if (($session['payment_status'] ?? '') === 'paid' && ($session['mode'] ?? '') === 'payment') {
                    $paymentReference = $session['payment_intent'] ?? $session['id'] ?? null;
                    if (is_array($paymentReference)) {
                        $paymentReference = $paymentReference['id'] ?? null;
                    }
                    if (!is_string($paymentReference) || $paymentReference === '') {
                        throw new \RuntimeException('Stripe checkout session has no payment reference.');
                    }

                    $metadata = $session['metadata'] ?? [];
                    if (($metadata['is_ppv'] ?? '') === '1') {
                        $metadata['purchase_type'] = 'pay_per_view';
                        $metadata['purchase_id'] = $metadata['movie_id'] ?? 0;
                        $metadata['content_type'] = $metadata['type'] ?? '';
                    } else {
                        $metadata['purchase_type'] = 'subscription';
                        $metadata['purchase_id'] = $metadata['plan_id'] ?? 0;
                    }
                    $this->providerWebhooks->fulfillStripeWebhookPayment([
                        'metadata' => $metadata,
                        'currency' => $session['currency'] ?? '',
                    ], $paymentReference, (int) ($session['amount_total'] ?? 0));
                }
            } elseif (in_array($event->type, ['refund.created', 'refund.updated', 'refund.failed'], true)) {
                $this->providerWebhooks->syncStripeRefundEvent($event->type, $object->toArray());
            } elseif (in_array($event->type, ['charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed'], true)) {
                $this->providerWebhooks->syncStripeDisputeEvent($event->type, $object->toArray());
            }

            $this->providerWebhooks->finishEvent('stripe', $eventId, 'processed');
            return response()->json(['received' => true], 200);
        } catch (Exception $e) {
            $this->providerWebhooks->finishEvent('stripe', $eventId, 'failed', $e::class);
            Log::error('Stripe webhook fulfillment failed.', [
                'event_id' => $event->id,
                'event_type' => $event->type,
                'exception' => $e::class,
            ]);
            return ApiResponse::error('Stripe webhook processing failed.', 500);
        }
    }

    /** Receive captured Razorpay payments using their signed raw request body. */
    public function razorpayWebhook(PaymentWebhookRequest $request)
    {
        $secret = (string) config('services.razorpay.webhook_secret', '');
        $signature = (string) $request->header('X-Razorpay-Signature');
        $payload = $request->getContent();
        if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) {
            return ApiResponse::error('Invalid Razorpay webhook signature.', 400);
        }

        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $eventType = (string) ($event['event'] ?? 'unknown');
            $entityForReference = $event['payload']['payment']['entity']
                ?? $event['payload']['refund']['entity']
                ?? $event['payload']['dispute']['entity'] ?? [];
            $eventId = (string) $request->header('X-Razorpay-Event-Id', hash('sha256', $payload));
            if (! $this->providerWebhooks->beginEvent('razorpay', $eventId, $eventType, (string) ($entityForReference['id'] ?? ''), $payload)) {
                return response()->json(['received' => true, 'duplicate' => true], 200);
            }
            if (($event['event'] ?? '') === 'payment.failed') {
                $entity = $event['payload']['payment']['entity'] ?? [];
                $orderId = (string) ($entity['order_id'] ?? '');
                if ($orderId !== '') {
                    $api = new \Razorpay\Api\Api(GetpaymentMethod('razorpay_publickey'), GetpaymentMethod('razorpay_secretkey'));
                    $order = $api->order->fetch($orderId);
                    $notes = $order['notes'] ?? [];
                    $this->releaseCouponReservation(!empty($notes['coupon_reservation']) ? (string) $notes['coupon_reservation'] : null);
                }
                $this->providerWebhooks->finishEvent('razorpay', $eventId, 'processed');
                return response()->json(['received' => true], 200);
            }
            if (($event['event'] ?? '') !== 'payment.captured') {
                $this->providerWebhooks->syncRazorpayFinanceEvent($eventType, $event);
                $this->providerWebhooks->finishEvent('razorpay', $eventId, 'processed');
                return response()->json(['received' => true], 200);
            }

            $entity = $event['payload']['payment']['entity'] ?? [];
            $paymentId = (string) ($entity['id'] ?? '');
            $orderId = (string) ($entity['order_id'] ?? '');
            if ($paymentId === '' || $orderId === '') {
                throw new \RuntimeException('Razorpay capture event is missing its payment or order ID.');
            }

            $api = new \Razorpay\Api\Api(GetpaymentMethod('razorpay_publickey'), GetpaymentMethod('razorpay_secretkey'));
            $payment = $api->payment->fetch($paymentId);
            $order = $api->order->fetch($orderId);
            $notes = $order['notes'] ?? [];
            if ($payment->status !== 'captured'
                || (string) ($payment->order_id ?? '') !== $orderId
                || (int) $payment->amount !== (int) ($order['amount'] ?? 0)
                || strtoupper((string) $payment->currency) !== strtoupper((string) ($order['currency'] ?? ''))
                || (isset($notes['amount_minor']) && (int) $notes['amount_minor'] !== (int) ($order['amount'] ?? 0))
                || (isset($notes['currency']) && strtoupper((string) $notes['currency']) !== strtoupper((string) ($order['currency'] ?? '')))
                || !ctype_digit((string) ($notes['user_id'] ?? ''))) {
                throw new \RuntimeException('Razorpay payment does not match its captured order.');
            }

            $userId = (int) $notes['user_id'];
            $purchaseType = (string) ($notes['purchase_type'] ?? '');
            if ($purchaseType === 'subscription') {
                $purchaseId = (int) ($notes['plan_id'] ?? 0);
                $promotionId = !empty($notes['promotion_id']) ? (int) $notes['promotion_id'] : null;
                $contentType = null;
            } elseif ($purchaseType === 'pay_per_view') {
                $purchaseId = (int) ($notes['content_id'] ?? 0);
                $promotionId = null;
                $contentType = (string) ($notes['content_type'] ?? '');
            } else {
                throw new \RuntimeException('Razorpay order has an unsupported purchase type.');
            }

            if ($purchaseId <= 0) {
                throw new \RuntimeException('Razorpay order has no valid purchase ID.');
            }

            $this->fulfillVerifiedPayment(
                'razorpay', $paymentId, $userId, $purchaseType, $purchaseId,
                (int) $payment->amount, strtoupper((string) $payment->currency), $promotionId, $contentType,
                !empty($notes['coupon_reservation']) ? (string) $notes['coupon_reservation'] : null
            );

            $this->providerWebhooks->finishEvent('razorpay', $eventId, 'processed');
            return response()->json(['received' => true], 200);
        } catch (Exception $e) {
            if (isset($eventId)) {
                $this->providerWebhooks->finishEvent('razorpay', $eventId, 'failed', $e::class);
            }
            Log::error('Razorpay webhook fulfillment failed.', ['exception' => $e::class]);
            return ApiResponse::error('Razorpay webhook processing failed.', 500);
        }
    }

    /** Verify provider signature, confirm through Paystack, then fulfill once. */
    public function paystackWebhook(PaymentWebhookRequest $request)
    {
        $payload = $request->getContent();
        $secret = (string) GetpaymentMethod('paystack_secretkey');
        $signature = (string) $request->header('x-paystack-signature');
        if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha512', $payload, $secret), $signature)) {
            return ApiResponse::error('Invalid Paystack webhook signature.', 400);
        }

        $eventId = null;
        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $type = (string) ($event['event'] ?? 'unknown');
            $data = $event['data'] ?? [];
            $reference = (string) ($data['reference'] ?? $data['transaction']['reference'] ?? '');
            $eventId = $type.':'.(string) (($data['id'] ?? '') ?: ($reference ?: hash('sha256', $payload)));
            if (! $this->providerWebhooks->beginEvent('paystack', $eventId, $type, $reference, $payload)) {
                return response()->json(['received' => true, 'duplicate' => true], 200);
            }

            if ($type === 'charge.success') {
                $this->providerWebhooks->fulfillPaystackWebhookPayment($data);
            } elseif (in_array($type, ['refund.pending', 'refund.processing', 'refund.processed', 'refund.failed', 'refund.needs-attention'], true)) {
                $this->providerWebhooks->syncPaystackRefundEvent($type, $data);
            } elseif (in_array($type, ['charge.dispute.create', 'charge.dispute.remind', 'charge.dispute.resolve'], true)) {
                $this->providerWebhooks->syncPaystackDisputeEvent($type, $data);
            }

            $this->providerWebhooks->finishEvent('paystack', $eventId, 'processed');
            return response()->json(['received' => true], 200);
        } catch (Exception $e) {
            if ($eventId) {
                $this->providerWebhooks->finishEvent('paystack', $eventId, 'failed', $e::class);
            }
            Log::error('Paystack webhook processing failed.', ['exception' => $e::class]);
            return ApiResponse::error('Paystack webhook processing failed.', 500);
        }
    }

    /** Reconcile the signed-in user's app-store entitlement against RevenueCat. */
    public function syncInAppPurchaseSubscription()
    {
        $user = Auth::user();
        if (!$user) {
            return ApiResponse::error('Authentication is required.', 401);
        }

        try {
            $result = $this->providerWebhooks->syncRevenueCatSubscription($user);
            return ApiResponse::success($result, 'In-app subscription status synchronized.', 200);
        } catch (Exception $e) {
            Log::error('RevenueCat subscription synchronization failed.', ['exception' => $e::class, 'user_id' => $user->id]);
            return ApiResponse::error('Unable to verify the current store subscription.', 502);
        }
    }

    /** Verify and reconcile RevenueCat lifecycle events using the raw body HMAC. */
    public function revenueCatWebhook(PaymentWebhookRequest $request)
    {
        $secret = (string) config('services.revenuecat.webhook_secret', '');
        $header = (string) $request->header('X-RevenueCat-Webhook-Signature');
        $parts = [];
        foreach (explode(',', $header) as $part) {
            if (str_contains($part, '=')) {
                [$key, $value] = explode('=', $part, 2);
                $parts[trim($key)] = trim($value);
            }
        }

        $timestamp = $parts['t'] ?? '';
        $signature = $parts['v1'] ?? '';
        if ($secret === '' || !ctype_digit($timestamp) || $signature === ''
            || abs(time() - (int) $timestamp) > 300
            || !hash_equals(hash_hmac('sha256', $timestamp . '.' . $request->getContent(), $secret), $signature)) {
            return ApiResponse::error('Invalid RevenueCat webhook signature.', 401);
        }

        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ApiResponse::error('Invalid RevenueCat webhook payload.', 400);
        }

        $event = $payload['event'] ?? [];
        $eventId = (string) ($event['id'] ?? '');
        $eventType = (string) ($event['type'] ?? '');
        if ($eventId === '') {
            return ApiResponse::error('RevenueCat webhook event ID is required.', 400);
        }

        $providerReference = (string) ($event['transaction_id'] ?? $event['original_transaction_id'] ?? '');
        if (! $this->providerWebhooks->beginEvent('revenuecat', $eventId, $eventType ?: 'unknown', $providerReference, $request->getContent())) {
            return response()->json(['received' => true, 'duplicate' => true], 200);
        }

        try {
            if (!in_array($eventType, [
                'INITIAL_PURCHASE', 'RENEWAL', 'UNCANCELLATION', 'PRODUCT_CHANGE',
                'CANCELLATION', 'EXPIRATION', 'REFUND', 'REFUND_REVERSED',
                'SUBSCRIPTION_EXTENDED', 'TRANSFER',
            ], true)) {
                $this->providerWebhooks->finishEvent('revenuecat', $eventId, 'processed');
                return response()->json(['received' => true], 200);
            }

            $candidateIds = array_values(array_unique(array_filter(array_merge(
                [(string) ($event['app_user_id'] ?? '')],
                is_array($event['aliases'] ?? null) ? $event['aliases'] : [],
                is_array($event['transferred_from'] ?? null) ? $event['transferred_from'] : [],
                is_array($event['transferred_to'] ?? null) ? $event['transferred_to'] : []
            ), static fn ($value) => is_string($value) && $value !== '')));

            $users = User::query()
                ->whereIn('id', array_values(array_filter($candidateIds, 'ctype_digit')))
                ->orWhereIn('email', $candidateIds)
                ->get()
                ->unique('id');

            foreach ($users as $user) {
                $this->providerWebhooks->syncRevenueCatSubscription($user);
            }

            $this->providerWebhooks->finishEvent('revenuecat', $eventId, 'processed');
            return response()->json(['received' => true], 200);
        } catch (Exception $e) {
            $this->providerWebhooks->finishEvent('revenuecat', $eventId, 'failed', $e::class);
            Log::error('RevenueCat webhook reconciliation failed.', ['event_id' => $eventId, 'exception' => $e::class]);
            return ApiResponse::error('RevenueCat webhook processing failed.', 500);
        }
    }

    /**
     * Validate a coupon code for subscription plan or content
     */
    public function validateCoupon(ValidateCouponRequest $request)
    {
        $coupon = $this->couponReservations->findActiveCouponByCode($request->coupon_code);

        if (! $coupon) {
            return ApiResponse::error('Invalid or expired coupon code.', 404);
        }
        if (! $this->couponReservations->isUsageAvailable($coupon, Auth::id())) {
            return ApiResponse::error('This coupon has reached its redemption limit.', 422);
        }

        // If plan_id is provided, verify mapping
        if ($request->filled('plan_id')) {
            $plan = Plan::findByRouteIdentifier($request->input('plan_id'));
            $planValid = $coupon->CouponPlanMappings()
                ->where('subscription_plan_id', $plan?->id ?? 0)
                ->exists() && $plan !== null;

            if (! $planValid) {
                return ApiResponse::error('This coupon is not applicable to the selected subscription plan.', 422);
            }
        }

        return ApiResponse::success([
            'id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'discount' => (float) $coupon->discount,
            'discount_type' => $coupon->discount_type,
            'expire_date' => $coupon->expire_date,
        ], 'Coupon is valid.', 200);
    }

    /**
     * Process subscription payment and initiate gateway checkout session
     */
    public function processSubscriptionPayment(ProcessSubscriptionPaymentRequest $request)
    {
        $user = Auth::user();
        $plan = Plan::findByRouteIdentifier($request->input('plan_id'));
        if ($plan && (int) $plan->status !== 1) {
            $plan = null;
        }
        if (! $plan) {
            return ApiResponse::error('Invalid or inactive plan.', 404);
        }

        $useTrial = $request->has('use_trial') ? $request->boolean('use_trial') : true;
        $enrollTrialOnly = $request->boolean('enroll_trial_only');
        if ($useTrial) {
            $countryCode = app(TrustedCountryResolver::class)->resolve($request);
            $eligibility = $this->trialEligibility->evaluate($user, $plan, $countryCode, false);

            if ($eligibility['eligible']) {
                $trial = $this->fulfillment->startEligibleTrial($user, $plan, $countryCode, false, null);
                if ($trial) {
                    return ApiResponse::success([
                        'success' => true,
                        'is_trial' => true,
                        'trial_days' => (int) ($trial->duration ?: $eligibility['trial_days']),
                        'subscription' => new SubscriptionResource($trial),
                    ], 'Free trial activated successfully.', 200);
                }
            } elseif ($enrollTrialOnly || (float) ($plan->price ?? 0) <= 0) {
                return ApiResponse::error(
                    $eligibility['reason'] ?? 'This account is not eligible for a free trial.',
                    422
                );
            }
        }

        $pricing = $this->checkoutPricing->calculateSubscription($plan, $request, (int) $user->id);
        if (! $pricing['ok']) {
            return ApiResponse::error($pricing['message'], 400);
        }

        $calcData = $pricing['data'];
        $finalPrice = (float) $calcData['total_amount'];
        $promotionId = $calcData['coupon']['id'] ?? null;
        $paymentMethod = strtolower((string) $request->payment_method);
        if (! in_array($paymentMethod, ['sslcommerz', 'free'], true)) {
            return ApiResponse::error('Only SSLCOMMERZ is active for Bangladesh web checkout.', 422);
        }
        $couponReservationToken = null;
        if ($promotionId) {
            try {
                $couponReservationToken = $this->reserveCouponForCheckout((int) $promotionId, (int) $user->id);
            } catch (\RuntimeException $exception) {
                return ApiResponse::error($exception->getMessage(), 409);
            }
        }

        if ($paymentMethod === 'free' && $finalPrice > 0) {
            $this->releaseCouponReservation($couponReservationToken);
            return ApiResponse::error('This plan is not eligible for free checkout.', 422);
        }

        // If amount is 0, activate plan immediately
        if ($finalPrice <= 0) {
            $subscription = DB::transaction(function () use ($user, $plan, $promotionId, $couponReservationToken, $calcData) {
                $subscription = $this->activateUserSubscription(
                    $user->id, $plan, 0, 'free', 'FREE-' . strtoupper(\Illuminate\Support\Str::uuid()),
                    $promotionId, strtoupper((string) $calcData['currency'])
                );
                if ($promotionId) $this->consumeCouponReservation($couponReservationToken, (int) $promotionId, (int) $user->id, (int) $subscription->id);
                return $subscription;
            });

            return ApiResponse::success([
                'success' => true,
                'is_free' => true,
                'subscription' => new SubscriptionResource($subscription),
            ], 'Subscription activated successfully.', 200);
        }

        // Determine frontend callback URL
        $frontendUrl = rtrim((string) env('FRONTEND_URL', env('APP_URL')), '/');
        $currency = strtoupper((string) $calcData['currency']);

        $result = $this->gatewayCheckout->createSubscriptionSession(
            $paymentMethod,
            $plan,
            $finalPrice,
            $currency,
            $user,
            $promotionId,
            $frontendUrl,
            $couponReservationToken
        );

        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        return ApiResponse::success($result['data'], $result['message'], 200);
    }

    /**
     * Verify completed gateway payment and activate subscription
     */
    public function verifySubscriptionPayment(VerifySubscriptionPaymentRequest $request)
    {
        $result = $this->gatewayCheckout->verifySubscriptionPayment(Auth::user(), $request->validated());
        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        return ApiResponse::success($result['data'], $result['message'], 200);
    }

    /**
     * Get the authenticated user's current active subscription details
     */
    public function getUserSubscription(UserSubscriptionRequest $request)
    {
        $user = Auth::user();
        $subscription = Subscription::with(['plan.planLimitation.limitation_data', 'subscription_transaction'])
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (! $subscription) {
            return ApiResponse::success([
                'has_active_subscription' => false,
                'subscription' => null,
            ], 'No active subscription found.', 200);
        }

        $now = Carbon::now();
        $endDate = Carbon::parse($subscription->end_date);
        $daysLeft = (int) max(0, ceil($now->diffInRealHours($endDate, false) / 24));

        return ApiResponse::success([
            'has_active_subscription' => true,
            'days_left' => $daysLeft,
            'is_expired' => $endDate->isPast(),
            'subscription' => new SubscriptionResource($subscription),
        ], 'Active subscription retrieved successfully.', 200);
    }

    /**
     * Cancel the user's active subscription
     */
    public function cancelSubscription(UserSubscriptionRequest $request)
    {
        $user = Auth::user();
        $subscription = Subscription::where('user_id', $user->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (! $subscription) {
            return ApiResponse::error('No active subscription found to cancel.', 404);
        }

        $cancellationService = app(\App\Services\Payments\SubscriptionCancellationService::class);
        $providerSync = $cancellationService->syncProviderCancelAtPeriodEnd($subscription);

        DB::transaction(function () use ($subscription): void {
            $locked = Subscription::query()->lockForUpdate()->find($subscription->id);
            if (! $locked || $locked->status !== 'active') {
                return;
            }

            if (Schema::hasColumn('subscriptions', 'cancel_at_period_end')) {
                $locked->forceFill([
                    'cancel_at_period_end' => true,
                    'cancelled_at' => now(),
                ])->save();
            } else {
                $locked->update(['status' => 'inactive']);
            }
        });
        $userId = (int) $user->id;
        DB::afterCommit(static fn () => \App\Services\Cache\SubscriptionEntitlementCache::invalidateFor($userId));

        return ApiResponse::success(['provider_sync' => $providerSync], 'Subscription cancellation scheduled for period end.', 200);
    }

    /**
     * Get user billing and transaction history
     */
    public function getBillingHistory(UserSubscriptionRequest $request)
    {
        $user = Auth::user();
        $payments = VerifiedPayment::query()->where('user_id', $user->id)
            ->where('purchase_type', 'subscription')->whereNotNull('fulfilled_at')->latest('id')->get();
        $subscriptions = collect();
        foreach ($payments as $payment) {
            $sub = Subscription::query()->with('plan')->where('user_id', $user->id)->find($payment->fulfillment_id);
            if (! $sub) {
                continue;
            }
            $transaction = SubscriptionTransactions::query()->where('user_id', $user->id)
                ->where('transaction_id', $payment->provider_reference)->where('payment_type', $payment->gateway)->first();
            $period = DB::table('subscription_entitlement_periods')->where('verified_payment_id', $payment->id)->first();
            $refunded = DB::table('refund_requests')->where('verified_payment_id', $payment->id)->where('status', 'succeeded')->exists();
            $subscriptions->push([
                'id' => 'payment-'.$payment->id,
                'type' => 'subscription',
                'plan_name' => $sub->plan?->name ?? $sub->name ?? 'Standard Plan',
                'amount' => $transaction?->amount ?? ((int) $payment->amount_minor / $this->currencyMultiplierForBilling((string) $payment->currency)),
                'currency' => strtoupper((string) ($transaction?->currency_code ?? $payment->currency)),
                'start_date' => $period->period_start_at ?? $transaction?->created_at ?? $sub->start_date,
                'end_date' => $period->period_end_at ?? $sub->end_date,
                'status' => $refunded ? 'refunded' : ($transaction?->payment_status ?? 'paid'),
                'payment_type' => $payment->gateway,
                'invoice_id' => $payment->id,
                'transaction_id' => $payment->provider_reference,
                'entitlement_start' => $period->period_start_at ?? null,
                'entitlement_end' => $period->period_end_at ?? null,
            ]);
        }

        $legacyTransactions = SubscriptionTransactions::query()->with(['subscription.plan'])
            ->where('user_id', $user->id)->whereNull('deleted_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('verified_payments as p')
                    ->whereColumn('p.user_id', 'subscriptions_transactions.user_id')
                    ->whereColumn('p.gateway', 'subscriptions_transactions.payment_type')
                    ->whereColumn('p.provider_reference', 'subscriptions_transactions.transaction_id')
                    ->where('p.purchase_type', 'subscription')->whereNotNull('p.fulfilled_at');
            })->latest('id')->get();
        foreach ($legacyTransactions as $transaction) {
            $sub = $transaction->subscription;
            if (! $sub) continue;
            $subscriptions->push([
                'id' => 'legacy-'.$transaction->id, 'type' => 'subscription',
                'plan_name' => $sub->plan?->name ?? $sub->name ?? 'Standard Plan',
                'amount' => $transaction->amount ?? 0,
                'currency' => strtoupper((string) ($transaction->currency_code ?: GetcurrentCurrency() ?: config('sslcommerz.currency', 'BDT'))),
                'start_date' => $transaction->created_at ?? $sub->start_date, 'end_date' => $sub->end_date,
                'status' => $transaction->payment_status ?? $sub->status,
                'payment_type' => $transaction->payment_type ?? 'online', 'invoice_id' => $sub->id,
            ]);
        }

        $subscriptions = $subscriptions->merge(Subscription::query()->with('plan')
            ->where('user_id', $user->id)->whereDoesntHave('subscription_transactions')->latest('id')->get()
            ->map(fn ($sub) => [
                'id' => 'subscription-'.$sub->id, 'type' => 'subscription', 'plan_name' => $sub->plan?->name ?? $sub->name ?? 'Standard Plan',
                'amount' => $sub->total_amount ?? 0,
                'currency' => strtoupper((string) (GetcurrentCurrency() ?: config('sslcommerz.currency', 'BDT'))),
                'start_date' => $sub->start_date, 'end_date' => $sub->end_date, 'status' => $sub->status,
                'payment_type' => 'trial', 'invoice_id' => $sub->id,
            ]));

        $ppv = PayperviewTransaction::where('user_id', $user->id)
            ->latest('id')
            ->get()
            ->map(function ($tx) {
                return [
                    'id' => $tx->id,
                    'type' => 'pay_per_view',
                    'content_name' => $tx->entertainment?->name ?? 'Movie Rental',
                    'amount' => $tx->amount ?? 0,
                    'currency' => strtoupper((string) (GetcurrentCurrency() ?: config('sslcommerz.currency', 'BDT'))),
                    'date' => $tx->created_at?->format('Y-m-d H:i:s'),
                    'status' => 'paid',
                    'payment_type' => $tx->payment_type ?? 'online',
                    'invoice_id' => $tx->id,
                ];
            });

        return ApiResponse::success([
            'subscriptions' => $subscriptions->sortByDesc('start_date')->values(),
            'pay_per_view' => $ppv,
        ], 'Billing history retrieved successfully.', 200);
    }

    /**
     * Calculate Pay-Per-View rental price for content
     */
    public function calculatePayPerViewPrice(CalculatePayPerViewPriceRequest $request)
    {
        $content = $this->checkoutPricing->resolveContentModel($request->type, (int) $request->movie_id);
        if (! $content) {
            return ApiResponse::error('Content not found.', 404);
        }

        return ApiResponse::success(
            $this->checkoutPricing->calculatePayPerView($content, $request->type),
            'Pay-per-view price calculated successfully.',
            200
        );
    }

    /**
     * Process Pay-Per-View checkout session
     */
    public function processPayPerViewPayment(ProcessPayPerViewPaymentRequest $request)
    {
        $user = Auth::user();
        $content = $this->checkoutPricing->resolveContentModel($request->type, (int) $request->movie_id);
        if (! $content) {
            return ApiResponse::error('Content not found.', 404);
        }

        $priceData = $this->checkoutPricing->calculatePayPerView($content, $request->type);
        $finalPrice = (float) $priceData['total_amount'];
        $currency = strtoupper($priceData['currency'] ?? GetcurrentCurrency() ?: 'USD');
        $paymentMethod = strtolower((string) $request->payment_method);
        if (! in_array($paymentMethod, ['sslcommerz', 'free'], true)) {
            return ApiResponse::error('Only SSLCOMMERZ is active for Bangladesh web checkout.', 422);
        }

        if ($paymentMethod === 'free' && $finalPrice > 0) {
            return ApiResponse::error('This content is not eligible for free checkout.', 422);
        }
        if ($finalPrice <= 0) {
            $ppv = $this->activatePayPerViewAccess($user->id, $content, $request->type, 0, 'free', 'FREE-' . bin2hex(random_bytes(12)));
            return ApiResponse::success(['success' => true, 'ppv' => $ppv], 'Content rented successfully.', 200);
        }

        $frontendUrl = rtrim((string) env('FRONTEND_URL', env('APP_URL')), '/');
        $result = $this->gatewayCheckout->createPayPerViewSession(
            $paymentMethod,
            $content,
            $request->type,
            $finalPrice,
            $currency,
            $user,
            $frontendUrl
        );

        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        return ApiResponse::success($result['data'], $result['message'], 200);
    }

    /** Verify and fulfill a PPV purchase from the provider record. */
    public function verifyPayPerViewPayment(VerifyPayPerViewPaymentRequest $request)
    {
        $result = $this->gatewayCheckout->verifyPayPerViewPayment(Auth::user(), $request->validated());
        if (! $result['ok']) {
            return ApiResponse::error($result['message'], $result['status']);
        }

        return ApiResponse::success($result['data'], $result['message'], 200);
    }

    /**
     * Decrypt protected video stream URL for authorized player sessions
     */
    public function decryptUrl(DecryptPaymentUrlRequest $request)
    {
        try {
            $decrypted = Crypt::decryptString($request->validated('encrypted_url'));
            return ApiResponse::success(['url' => $decrypted], 'URL decrypted successfully.', 200);
        } catch (Exception $e) {
            return ApiResponse::error('Invalid or corrupted encrypted URL.', 400);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Internal Helper Methods
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Evaluate trial eligibility with and without a verified payment method.
     *
     * @return array<string, mixed>
     */
    private function resolveTrialEligibility(User $user, Plan $plan, FormRequest $request, ?string $countryCode = null): array
    {
        $resolvedCountry = $countryCode ?: app(TrustedCountryResolver::class)->resolve($request);
        $withMethod = $this->trialEligibility->evaluate($user, $plan, $resolvedCountry, true);
        $withoutMethod = $this->trialEligibility->evaluate($user, $plan, $resolvedCountry, false);

        return [
            'eligible' => (bool) $withMethod['eligible'],
            'trial_days' => (int) $withMethod['trial_days'],
            'requires_payment_method' => (bool) ($withMethod['requires_payment_method'] || ($withMethod['eligible'] && ! $withoutMethod['eligible'])),
            'reason' => $withMethod['eligible'] ? $withoutMethod['reason'] : $withMethod['reason'],
            'policy_id' => $withMethod['policy_id'],
            'can_purchase_paid' => (float) ($plan->price ?? 0) > 0,
        ];
    }

    private function reserveCouponForCheckout(int $couponId, int $userId): string
    {
        return $this->couponReservations->reserve($couponId, $userId);
    }

    private function releaseCouponReservation(?string $token): void
    {
        $this->couponReservations->release($token);
    }

    private function consumeCouponReservation(?string $token, int $couponId, int $userId, int $subscriptionId): void
    {
        $this->couponReservations->consume($token, $couponId, $userId, $subscriptionId);
    }

    private function activateUserSubscription(int $userId, Plan $plan, float $amount, string $paymentType, string $transactionId, ?int $promotionId = null, string $currency = 'USD'): Subscription
    {
        return $this->fulfillment->activateUserSubscription($userId, $plan, $amount, $paymentType, $transactionId, $promotionId, $currency);
    }

    private function startEligibleTrial(User $user, Plan $plan, ?string $countryCode = null, bool $hasPaymentMethod = false): ?Subscription
    {
        return $this->fulfillment->startEligibleTrial($user, $plan, $countryCode, $hasPaymentMethod);
    }

    private function activatePayPerViewAccess(int $userId, $content, string $type, float $amount, string $paymentType, string $transactionId): PayPerView
    {
        return $this->fulfillment->activatePayPerViewAccess($userId, $content, $type, $amount, $paymentType, $transactionId);
    }

    private function currencyMultiplierForBilling(string $currency): int
    {
        return in_array(strtoupper($currency), ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) ? 1 : 100;
    }
}
