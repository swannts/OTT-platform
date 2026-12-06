<?php

namespace App\Services\Payments;

use App\Models\VerifiedPayment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Models\SubscriptionTransactions;
use Razorpay\Api\Api as RazorpayApi;
use Stripe\StripeClient;

class SubscriptionCancellationService
{
    /**
     * Synchronize cancel-at-period-end with the external payment provider (outside any DB lock).
     *
     * @return array{mode: string, provider: ?string, external_id: ?string}
     */
    public function syncProviderCancelAtPeriodEnd(Subscription $subscription): array
    {
        $verifiedPayment = null;
        if (Schema::hasTable('verified_payments')) {
            $verifiedPayment = VerifiedPayment::query()
                ->where('fulfillment_type', 'subscription')
                ->where('fulfillment_id', (int) $subscription->id)
                ->latest('id')
                ->first();
        }

        $legacyTx = SubscriptionTransactions::query()
            ->where('subscriptions_id', $subscription->id)
            ->latest('id')
            ->first();

        $gateway = strtolower(trim((string) ($verifiedPayment?->gateway ?? $legacyTx?->payment_type ?? '')));
        $reference = trim((string) ($verifiedPayment?->provider_reference ?? $legacyTx?->transaction_id ?? ''));

        if ($gateway === '' || $reference === '') {
            return ['mode' => 'local_only', 'provider' => $gateway !== '' ? $gateway : null, 'external_id' => null];
        }

        if (in_array($gateway, ['revenuecat', 'in_app_purchase', 'apple_iap', 'google_play'], true)) {
            abort(422, 'In-app purchase subscriptions must be cancelled in the customer Apple App Store or Google Play account.');
        }

        if ($gateway === 'stripe') {
            if (! str_starts_with($reference, 'sub_')) {
                return ['mode' => 'local_only', 'provider' => 'stripe', 'external_id' => $reference];
            }

            $secret = trim((string) (config('services.stripe.secret') ?: env('STRIPE_SECRET', '')));
            abort_if($secret === '', 422, 'Stripe credentials are not configured to confirm subscription cancellation.');

            try {
                (new StripeClient($secret))->subscriptions->update($reference, ['cancel_at_period_end' => true]);
            } catch (\Throwable) {
                abort(502, 'Stripe failed to confirm cancel-at-period-end.');
            }

            return ['mode' => 'provider_synced', 'provider' => 'stripe', 'external_id' => $reference];
        }

        if ($gateway === 'razorpay') {
            if (! str_starts_with($reference, 'sub_')) {
                return ['mode' => 'local_only', 'provider' => 'razorpay', 'external_id' => $reference];
            }

            $key = trim((string) (config('services.razorpay.key') ?: env('RAZORPAY_KEY', '')));
            $secret = trim((string) (config('services.razorpay.secret') ?: env('RAZORPAY_SECRET', '')));
            abort_if($key === '' || $secret === '', 422, 'Razorpay credentials are not configured to confirm subscription cancellation.');

            try {
                (new RazorpayApi($key, $secret))->subscription->fetch($reference)->cancel(['cancel_at_cycle_end' => 1]);
            } catch (\Throwable) {
                abort(502, 'Razorpay failed to confirm cancel-at-period-end.');
            }

            return ['mode' => 'provider_synced', 'provider' => 'razorpay', 'external_id' => $reference];
        }

        if ($gateway === 'paystack') {
            if (! str_starts_with(strtoupper($reference), 'SUB_')) {
                return ['mode' => 'local_only', 'provider' => 'paystack', 'external_id' => $reference];
            }

            $secret = trim((string) (config('services.paystack.secret_key') ?: env('PAYSTACK_SECRET_KEY', '')));
            abort_if($secret === '', 422, 'Paystack credentials are not configured to confirm subscription cancellation.');

            $lookup = Http::withToken($secret)
                ->acceptJson()
                ->timeout(10)
                ->get('https://api.paystack.co/subscription/'.rawurlencode($reference));

            $token = $lookup->successful() ? (string) ($lookup->json('data.email_token') ?? '') : '';
            abort_if($token === '', 422, 'Paystack email_token is unavailable; cannot confirm subscription disable.');

            $disable = Http::withToken($secret)
                ->acceptJson()
                ->timeout(10)
                ->post('https://api.paystack.co/subscription/disable', [
                    'code' => $reference,
                    'token' => $token,
                ]);

            abort_unless($disable->successful(), 502, 'Paystack failed to confirm subscription disable.');

            return ['mode' => 'provider_synced', 'provider' => 'paystack', 'external_id' => $reference];
        }

        return ['mode' => 'local_only', 'provider' => $gateway, 'external_id' => $reference];
    }

    /**
     * Verify a Stripe SetupIntent for trials that require a verified payment method.
     */
    public function verifyTrialPaymentMethod(?string $setupIntentId, int $userId): bool
    {
        $id = trim((string) $setupIntentId);
        if ($id === '' || ! str_starts_with($id, 'seti_')) {
            return false;
        }

        $secret = trim((string) (config('services.stripe.secret') ?: env('STRIPE_SECRET', '')));
        if ($secret === '') {
            return false;
        }

        try {
            $intent = (new StripeClient($secret))->setupIntents->retrieve($id);
            $metaUserId = (string) ($intent->metadata['user_id'] ?? '');
            if ($metaUserId !== '' && $metaUserId !== (string) $userId) {
                return false;
            }

            return ($intent->status ?? '') === 'succeeded' && ! empty($intent->payment_method);
        } catch (\Throwable) {
            return false;
        }
    }
}
