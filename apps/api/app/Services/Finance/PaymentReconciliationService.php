<?php

namespace App\Services\Finance;

use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Frontend\Models\PayPerView;
use Modules\Subscriptions\Models\Subscription;
use RuntimeException;
use Stripe\StripeClient;

class PaymentReconciliationService
{
    /**
     * Reconcile a single VerifiedPayment against its configured provider API and record a run row.
     *
     * @return array<string, mixed>
     */
    public function reconcile(VerifiedPayment $payment, ?int $performedBy = null): array
    {
        try {
            [$providerStatus, $providerAmount, $providerCurrency, $providerRefunded] = $this->fetchProviderPayment($payment);
            $statusMatches = $this->providerPaymentSucceeded($payment->gateway, $providerStatus);
            $amountMatches = $providerAmount === null ? null : $providerAmount === (int) $payment->amount_minor;
            $currencyMatches = $providerCurrency === null ? null : strtoupper($providerCurrency) === strtoupper($payment->currency);
            $localRefunded = (int) RefundRequest::query()->where('verified_payment_id', $payment->id)
                ->whereIn('status', ['processing', 'succeeded'])->sum('amount_minor');
            $refundMatches = $providerRefunded === null ? null : $providerRefunded === $localRefunded;
            $fulfilledLocally = $this->localFulfillmentExists($payment);
            $unfulfilledLocally = $statusMatches && ! $fulfilledLocally;

            $discrepancy = null;
            if ($unfulfilledLocally) {
                $result = 'mismatch';
                $discrepancy = 'unfulfilled_locally';
            } elseif (strtolower($providerStatus) === 'unknown' || $providerAmount === null || $providerCurrency === null || $providerRefunded === null) {
                $result = 'unknown';
                $discrepancy = match (true) {
                    strtolower($providerStatus) === 'unknown' => 'unknown_provider_status',
                    $providerAmount === null || $providerCurrency === null => 'unverified_provider_amount',
                    default => 'unknown_refund_state',
                };
            } elseif (! $statusMatches) {
                $result = 'mismatch';
                $discrepancy = 'status_mismatch';
            } elseif ($amountMatches === false) {
                $result = 'mismatch';
                $discrepancy = 'amount_mismatch';
            } elseif ($currencyMatches === false) {
                $result = 'mismatch';
                $discrepancy = 'currency_mismatch';
            } elseif ($refundMatches === false) {
                $result = 'mismatch';
                $discrepancy = 'refund_mismatch';
            } else {
                $result = 'matched';
            }

            $runId = Schema::hasTable('payment_reconciliation_runs')
                ? DB::table('payment_reconciliation_runs')->insertGetId([
                    'verified_payment_id' => $payment->id,
                    'performed_by' => $performedBy,
                    'provider_status' => substr($providerStatus, 0, 32),
                    'provider_amount_minor' => $providerAmount,
                    'provider_currency' => $providerCurrency !== null ? strtoupper(substr($providerCurrency, 0, 3)) : null,
                    'provider_refunded_minor' => $providerRefunded,
                    'local_refunded_minor' => $localRefunded,
                    'amount_matches' => $amountMatches,
                    'currency_matches' => $currencyMatches,
                    'status_matches' => $statusMatches,
                    'refunds_match' => $refundMatches,
                    'result' => $result,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                : null;

            return [
                'run_id' => $runId,
                'verified_payment_id' => $payment->id,
                'result' => $result,
                'discrepancy' => $discrepancy,
                'fulfilled_locally' => $fulfilledLocally,
                'provider_status' => $providerStatus,
                'provider_amount_minor' => $providerAmount,
                'provider_currency' => $providerCurrency !== null ? strtoupper($providerCurrency) : null,
                'local_amount_minor' => (int) $payment->amount_minor,
                'local_currency' => strtoupper($payment->currency),
                'provider_refunded_minor' => $providerRefunded,
                'local_refunded_minor' => $localRefunded,
                'refunds_match' => $refundMatches,
            ];
        } catch (\Throwable $exception) {
            Log::warning('Provider payment reconciliation failed.', [
                'payment_id' => $payment->id,
                'gateway' => $payment->gateway,
                'exception' => $exception::class,
            ]);

            $runId = Schema::hasTable('payment_reconciliation_runs')
                ? DB::table('payment_reconciliation_runs')->insertGetId([
                    'verified_payment_id' => $payment->id,
                    'performed_by' => $performedBy,
                    'result' => 'unavailable',
                    'failure_code' => $exception::class,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                : null;

            return [
                'run_id' => $runId,
                'verified_payment_id' => $payment->id,
                'result' => 'unavailable',
                'failure_code' => $exception::class,
                'message' => 'Provider reconciliation could not be completed.',
            ];
        }
    }

    /**
     * Fetch authoritative payment & refund state from the configured gateway API.
     *
     * @return array{0: string, 1: int, 2: string, 3: ?int}
     */
    public function fetchProviderPayment(VerifiedPayment $payment): array
    {
        if ($payment->gateway === 'stripe') {
            $secret = trim((string) GetpaymentMethod('stripe_secretkey'));
            if ($secret === '') {
                throw new RuntimeException('Stripe credentials are not configured.');
            }
            $stripe = new StripeClient($secret);
            $intent = $stripe->paymentIntents->retrieve($payment->provider_reference, ['expand' => ['latest_charge']]);
            $latestCharge = $intent->latest_charge;
            $refundAmount = is_object($latestCharge) ? (int) ($latestCharge->amount_refunded ?? 0) : null;

            return [$intent->status, (int) ($intent->amount_received ?: $intent->amount), strtoupper((string) $intent->currency), $refundAmount];
        }

        if ($payment->gateway === 'razorpay') {
            $publicKey = trim((string) GetpaymentMethod('razorpay_publickey'));
            $secret = trim((string) GetpaymentMethod('razorpay_secretkey'));
            if ($publicKey === '' || $secret === '') {
                throw new RuntimeException('Razorpay credentials are not configured.');
            }
            $api = new \Razorpay\Api\Api($publicKey, $secret);
            $data = $api->payment->fetch($payment->provider_reference);

            return [(string) $data->status, (int) $data->amount, strtoupper((string) $data->currency), (int) ($data->amount_refunded ?? 0)];
        }

        if ($payment->gateway === 'paystack') {
            $secret = trim((string) GetpaymentMethod('paystack_secretkey'));
            if ($secret === '') {
                throw new RuntimeException('Paystack credentials are not configured.');
            }
            $response = Http::withToken($secret)
                ->timeout(10)
                ->get('https://api.paystack.co/transaction/verify/'.rawurlencode($payment->provider_reference));
            if (! $response->successful() || ! ($response->json('status') ?? false)) {
                throw new RuntimeException('Paystack verification failed.');
            }
            $data = $response->json('data', []);
            $providerRefunded = $this->fetchPaystackRefundTotal($secret, $payment->provider_reference);

            return [
                (string) ($data['status'] ?? 'unknown'),
                (int) ($data['amount'] ?? 0),
                strtoupper((string) ($data['currency'] ?? '')),
                $providerRefunded,
            ];
        }

        if ($payment->gateway === 'sslcommerz') {
            $validator = app(\App\Services\Payments\SslcommerzValidationService::class);
            $sandbox = $validator->resolvePaymentSandbox($payment);
            $storeId = $validator->resolvePaymentStoreId($payment);
            $data = app(\App\Services\Payments\SslcommerzService::class)->queryByTranId($payment->provider_reference, $sandbox, $storeId);
            $data = $validator->extractFirstElement($data);
            $status = strtoupper((string) ($data['status'] ?? 'UNKNOWN'));
            $currency = strtoupper(trim((string) ($data['currency_type'] ?? $data['currency'] ?? '')));
            $rawAmount = $data['currency_amount'] ?? $data['amount'] ?? null;
            $amountMinor = ($rawAmount !== null && $rawAmount !== '')
                ? \App\Services\Payments\SslcommerzValidationService::decimalToMinor((string) $rawAmount)
                : null;
            $refundedMinor = (isset($data['refund_amount']) && $data['refund_amount'] !== '')
                ? \App\Services\Payments\SslcommerzValidationService::decimalToMinor((string) $data['refund_amount'])
                : null;

            return [$status, $amountMinor, $currency !== '' ? $currency : null, $refundedMinor];
        }

        if ($payment->gateway === 'revenuecat') {
            return $this->fetchRevenueCatPayment($payment);
        }

        throw new RuntimeException('This payment provider cannot be reconciled through the configured API.');
    }

    /**
     * @return array{0: string, 1: ?int, 2: ?string, 3: ?int}
     */
    private function fetchRevenueCatPayment(VerifiedPayment $payment): array
    {
        $secret = trim((string) (config('services.revenuecat.secret_key') ?: config('services.revenuecat.api_key') ?: env('REVENUECAT_SECRET_KEY', '')));
        if ($secret === '') {
            throw new RuntimeException('RevenueCat secret key is not configured.');
        }

        $response = Http::withToken($secret)
            ->acceptJson()
            ->timeout(10)
            ->get('https://api.revenuecat.com/v1/subscribers/'.rawurlencode((string) $payment->user_id));

        if (! $response->successful()) {
            throw new RuntimeException('RevenueCat subscriber lookup failed.');
        }

        $subscriber = $response->json('subscriber');
        if (! is_array($subscriber) || $subscriber === []) {
            return ['unknown', null, null, null];
        }

        $subscriptions = is_array($subscriber['subscriptions'] ?? null) ? $subscriber['subscriptions'] : [];
        $nonSubscriptions = is_array($subscriber['non_subscriptions'] ?? null) ? $subscriber['non_subscriptions'] : [];

        foreach ($subscriptions as $sub) {
            if (! is_array($sub)) {
                continue;
            }
            if ((string) ($sub['store_transaction_id'] ?? '') === $payment->provider_reference) {
                [$rcAmount, $rcCurrency] = $this->extractRevenueCatMoney($sub);
                if (! empty($sub['refunded_at'])) {
                    return ['refunded', $rcAmount, $rcCurrency, $rcAmount];
                }
                $expiresAt = ! empty($sub['expires_date']) ? Carbon::parse($sub['expires_date']) : null;
                $status = ($expiresAt === null || $expiresAt->isFuture()) ? 'active' : 'paid_expired';

                return [$status, $rcAmount, $rcCurrency, 0];
            }
        }

        foreach ($nonSubscriptions as $purchases) {
            if (! is_array($purchases)) {
                continue;
            }
            foreach ($purchases as $purchase) {
                if (! is_array($purchase)) {
                    continue;
                }
                $matchesTx = (string) ($purchase['store_transaction_id'] ?? '') === $payment->provider_reference
                    || (string) ($purchase['id'] ?? '') === $payment->provider_reference;
                if ($matchesTx) {
                    [$rcAmount, $rcCurrency] = $this->extractRevenueCatMoney($purchase);
                    if (! empty($purchase['refunded_at'])) {
                        return ['refunded', $rcAmount, $rcCurrency, $rcAmount];
                    }

                    return ['active', $rcAmount, $rcCurrency, 0];
                }
            }
        }

        return ['unknown', null, null, null];
    }

    /**
     * @param  array<string, mixed>  $tx
     * @return array{0: ?int, 1: ?string}
     */
    private function extractRevenueCatMoney(array $tx): array
    {
        $price = $tx['price_in_purchased_currency'] ?? ($tx['price']['amount'] ?? null);
        $currency = $tx['currency'] ?? ($tx['price']['currency'] ?? null);
        $amountMinor = is_numeric($price) ? (int) round(((float) $price) * 100) : null;
        $currencyCode = is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : null;

        return [$amountMinor, $currencyCode];
    }

    private function localFulfillmentExists(VerifiedPayment $payment): bool
    {
        if (! $payment->fulfilled_at || ! $payment->fulfillment_type || ! $payment->fulfillment_id) {
            return false;
        }

        return match ($payment->fulfillment_type) {
            'subscription' => Subscription::query()->whereKey($payment->fulfillment_id)->exists(),
            'pay_per_view' => PayPerView::query()->whereKey($payment->fulfillment_id)->exists(),
            default => false,
        };
    }

    private function fetchPaystackRefundTotal(string $secret, string $reference): ?int
    {
        $total = 0;
        $page = 1;
        $maxPages = 50;

        do {
            $response = Http::withToken($secret)
                ->timeout(10)
                ->get('https://api.paystack.co/refund', [
                    'transaction' => $reference,
                    'page' => $page,
                    'perPage' => 100,
                ]);

            if (! $response->successful() || ! ($response->json('status') ?? false)) {
                return null;
            }

            $refunds = $response->json('data', []);
            if (! is_array($refunds)) {
                return null;
            }

            foreach ($refunds as $refund) {
                if (! is_array($refund)) {
                    continue;
                }
                $status = strtolower((string) ($refund['status'] ?? ''));
                if (! in_array($status, ['processed', 'success'], true)) {
                    continue;
                }
                $total += (int) ($refund['amount'] ?? 0);
            }

            $pageCount = max(1, (int) ($response->json('meta.pageCount') ?? 1));
            $page++;
        } while ($page <= $pageCount && $page <= $maxPages);

        return $total;
    }

    public function providerPaymentSucceeded(string $gateway, string $status): bool
    {
        $status = strtolower($status);

        return match ($gateway) {
            'stripe' => $status === 'succeeded',
            'razorpay' => $status === 'captured',
            'paystack' => $status === 'success',
            'sslcommerz' => in_array($status, ['valid', 'validated'], true),
            'revenuecat' => in_array($status, ['active', 'paid_expired', 'succeeded'], true),
            default => false,
        };
    }
}
