<?php

namespace App\Services\Finance;

use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
            $amountMatches = $providerAmount === (int) $payment->amount_minor;
            $currencyMatches = strtoupper($providerCurrency) === strtoupper($payment->currency);
            $localRefunded = (int) RefundRequest::query()->where('verified_payment_id', $payment->id)
                ->whereIn('status', ['processing', 'succeeded'])->sum('amount_minor');
            $refundMatches = $providerRefunded === null ? null : $providerRefunded === $localRefunded;
            $result = $statusMatches && $amountMatches && $currencyMatches && ($refundMatches ?? true) ? 'matched' : 'mismatch';

            $runId = Schema::hasTable('payment_reconciliation_runs')
                ? DB::table('payment_reconciliation_runs')->insertGetId([
                    'verified_payment_id' => $payment->id,
                    'performed_by' => $performedBy,
                    'provider_status' => substr($providerStatus, 0, 32),
                    'provider_amount_minor' => $providerAmount,
                    'provider_currency' => strtoupper(substr($providerCurrency, 0, 3)),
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
                'provider_status' => $providerStatus,
                'provider_amount_minor' => $providerAmount,
                'provider_currency' => strtoupper($providerCurrency),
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

        throw new RuntimeException('This payment provider cannot be reconciled through the configured API.');
    }

    private function fetchPaystackRefundTotal(string $secret, string $reference): ?int
    {
        $response = Http::withToken($secret)
            ->timeout(10)
            ->get('https://api.paystack.co/refund', ['transaction' => $reference]);

        if (! $response->successful() || ! ($response->json('status') ?? false)) {
            return null;
        }

        $refunds = $response->json('data', []);
        if (! is_array($refunds)) {
            return null;
        }

        $total = 0;
        foreach ($refunds as $refund) {
            if (! is_array($refund)) {
                continue;
            }
            $status = strtolower((string) ($refund['status'] ?? ''));
            if (in_array($status, ['failed', 'reversed'], true)) {
                continue;
            }
            $total += (int) ($refund['amount'] ?? 0);
        }

        return $total;
    }

    public function providerPaymentSucceeded(string $gateway, string $status): bool
    {
        $status = strtolower($status);

        return match ($gateway) {
            'stripe' => $status === 'succeeded',
            'razorpay' => $status === 'captured',
            'paystack' => $status === 'success',
            default => false,
        };
    }
}
