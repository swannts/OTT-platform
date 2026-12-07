<?php

namespace App\Services\Payments;

use App\Models\VerifiedPayment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SslcommerzValidationService
{
    public function __construct(
        private readonly SslcommerzService $sslcommerz,
        private readonly PaymentFulfillmentService $fulfillment,
        private readonly CouponReservationService $couponReservations,
    ) {}

    /**
     * Strict decimal string/numeric to integer minor units without float*100 drift.
     */
    public static function decimalToMinor(string|int|float $amount, int $decimalPlaces = 2): int
    {
        $raw = trim((string) $amount);
        if ($raw === '' || ! is_numeric($raw)) {
            return 0;
        }

        $negative = str_starts_with($raw, '-');
        $raw = ltrim($raw, '+-');
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        $wholeDigits = preg_replace('/\D/', '', $whole) ?: '0';
        $fracDigits = preg_replace('/\D/', '', $fraction) ?: '';

        if ($decimalPlaces <= 0) {
            $minor = (int) $wholeDigits;
        } else {
            $padded = substr(str_pad($fracDigits, $decimalPlaces, '0', STR_PAD_RIGHT), 0, $decimalPlaces);
            $minor = ((int) $wholeDigits * (10 ** $decimalPlaces)) + (int) $padded;
        }

        return $negative ? -$minor : $minor;
    }

    /**
     * Validate a transaction server-to-server (by val_id or tran_id) and fulfill idempotently.
     *
     * @return array{status: string, payment: VerifiedPayment, fulfilled: mixed, message?: string}
     */
    public function validateAndFulfill(string $tranId, ?string $valId = null): array
    {
        $payment = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->where('provider_reference', $tranId)
            ->firstOrFail();

        $sandbox = $this->resolvePaymentSandbox($payment);

        if ($payment->fulfilled_at !== null) {
            return [
                'status' => 'fulfilled',
                'payment' => $payment,
                'fulfilled' => null,
            ];
        }

        $effectiveValId = trim((string) ($valId ?: $payment->val_id ?: ''));
        $validation = $effectiveValId !== ''
            ? $this->sslcommerz->validateTransaction($effectiveValId, $sandbox)
            : $this->extractFirstElement($this->sslcommerz->queryByTranId($tranId, $sandbox));

        return $this->processProviderPayload($payment, $validation, $effectiveValId);
    }

    /**
     * Authoritatively reconcile a provider payload against a VerifiedPayment record.
     *
     * @param  array<string, mixed>  $validation
     * @return array{status: string, payment: VerifiedPayment, fulfilled: mixed, message?: string}
     */
    public function processProviderPayload(VerifiedPayment $payment, array $validation, string $valId = ''): array
    {
        $tranId = (string) $payment->provider_reference;
        $providerStatus = strtoupper(trim((string) ($validation['status'] ?? '')));
        $validatedTranId = trim((string) ($validation['tran_id'] ?? ''));

        if (in_array($providerStatus, ['FAILED', 'CANCELLED', 'EXPIRED', 'UNATTEMPTED'], true)) {
            $mapped = $providerStatus === 'CANCELLED' ? 'cancelled' : 'failed';
            $this->markNonFulfilledState($payment, $mapped, (string) ($validation['error'] ?? $providerStatus));

            return [
                'status' => $mapped,
                'payment' => $payment->fresh(),
                'fulfilled' => null,
                'message' => "SSLCOMMERZ reported transaction {$mapped}.",
            ];
        }

        if (! in_array($providerStatus, ['VALID', 'VALIDATED'], true) || $validatedTranId !== $tranId) {
            throw new RuntimeException('SSLCOMMERZ validation did not confirm a valid matching transaction.');
        }

        $currency = strtoupper(trim((string) ($validation['currency_type'] ?? $validation['currency'] ?? 'BDT')));
        $amountMinor = self::decimalToMinor((string) ($validation['currency_amount'] ?? $validation['amount'] ?? '0'));
        $riskLevel = isset($validation['risk_level']) ? (int) $validation['risk_level'] : 0;
        $bankTranId = trim((string) ($validation['bank_tran_id'] ?? ''));
        $resolvedValId = $valId !== '' ? $valId : trim((string) ($validation['val_id'] ?? ''));

        $locked = DB::transaction(function () use ($payment, $resolvedValId, $bankTranId, $riskLevel, $validation, $amountMinor, $currency): VerifiedPayment {
            $row = VerifiedPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($row->fulfilled_at !== null) {
                return $row;
            }

            if ((int) $row->amount_minor !== $amountMinor || strtoupper((string) $row->currency) !== $currency) {
                throw new RuntimeException('SSLCOMMERZ validated amount or currency does not match server record.');
            }

            $nextStatus = $riskLevel >= 1 ? 'risk_held' : 'verified';
            $row->forceFill([
                'val_id' => $resolvedValId !== '' ? $resolvedValId : $row->val_id,
                'bank_tran_id' => $bankTranId !== '' ? $bankTranId : $row->bank_tran_id,
                'risk_level' => $riskLevel,
                'card_type' => isset($validation['card_type']) ? substr((string) $validation['card_type'], 0, 64) : $row->card_type,
                'gateway_metadata' => array_merge($row->gateway_metadata ?? [], [
                    'status' => $nextStatus,
                    'validated_status' => $providerStatus,
                    'risk_title' => $validation['risk_title'] ?? null,
                    'tran_date' => $validation['tran_date'] ?? null,
                ]),
            ])->save();

            return $row;
        }, 3);

        if ($locked->fulfilled_at !== null) {
            return ['status' => 'fulfilled', 'payment' => $locked, 'fulfilled' => null];
        }

        if ($riskLevel >= 1) {
            return [
                'status' => 'risk_held',
                'payment' => $locked,
                'fulfilled' => null,
                'message' => 'Payment is held for risk verification before activation.',
            ];
        }

        $meta = $locked->gateway_metadata ?? [];
        $fulfilled = $this->fulfillment->fulfillVerifiedPayment(
            'sslcommerz',
            $tranId,
            (int) $locked->user_id,
            (string) $locked->purchase_type,
            (int) $locked->purchase_id,
            (int) $locked->amount_minor,
            strtoupper((string) $locked->currency),
            ! empty($meta['promotion_id']) ? (int) $meta['promotion_id'] : null,
            (string) ($meta['content_type'] ?? ''),
            ! empty($meta['coupon_reservation']) ? (string) $meta['coupon_reservation'] : null
        );

        $locked->forceFill([
            'gateway_metadata' => array_merge($locked->gateway_metadata ?? [], [
                'status' => 'fulfilled',
            ]),
        ])->save();

        return [
            'status' => 'fulfilled',
            'payment' => $locked->fresh(),
            'fulfilled' => $fulfilled,
        ];
    }

    /**
     * Query provider before marking a payment failed/cancelled so forged public callbacks cannot downgrade state.
     */
    public function verifyAndMarkFailureOrCancel(string $tranId, string $reportedStatus, string $reason): string
    {
        $payment = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->where('provider_reference', $tranId)
            ->first();

        if (! $payment) {
            return $reportedStatus;
        }

        if ($payment->fulfilled_at !== null) {
            return 'fulfilled';
        }

        try {
            $sandbox = $this->resolvePaymentSandbox($payment);
            $payload = $this->extractFirstElement($this->sslcommerz->queryByTranId($tranId, $sandbox));
            $providerStatus = strtoupper(trim((string) ($payload['status'] ?? '')));

            if (in_array($providerStatus, ['VALID', 'VALIDATED'], true)) {
                $result = $this->processProviderPayload($payment, $payload);

                return $result['status'];
            }

            if (in_array($providerStatus, ['FAILED', 'CANCELLED', 'EXPIRED', 'UNATTEMPTED'], true)) {
                $finalState = $providerStatus === 'CANCELLED' ? 'cancelled' : 'failed';
                $this->markNonFulfilledState($payment, $finalState, $reason);

                return $finalState;
            }
        } catch (\Throwable) {
            // Provider unreachable: do NOT release coupon or finalize failure; leave pending for recovery.
        }

        DB::transaction(function () use ($payment, $reportedStatus): void {
            $locked = VerifiedPayment::query()->lockForUpdate()->find($payment->id);
            if (! $locked || $locked->fulfilled_at !== null) {
                return;
            }
            $meta = $locked->gateway_metadata ?? [];
            if (in_array($meta['status'] ?? '', ['verified', 'risk_held', 'fulfilled'], true)) {
                return;
            }
            $locked->forceFill([
                'gateway_metadata' => array_merge($meta, [
                    'status' => 'pending_verification',
                    'reported_callback_status' => $reportedStatus,
                ]),
            ])->save();
        }, 3);

        return 'pending';
    }

    public function resolvePaymentSandbox(VerifiedPayment $payment): ?bool
    {
        $meta = $payment->gateway_metadata ?? [];

        return array_key_exists('sandbox', $meta) ? (bool) $meta['sandbox'] : null;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    public function extractFirstElement(array $response): array
    {
        if (isset($response['element']) && is_array($response['element']) && isset($response['element'][0])) {
            return (array) $response['element'][0];
        }

        return $response;
    }

    private function markNonFulfilledState(VerifiedPayment $payment, string $status, string $reason): void
    {
        $reservationToken = null;
        DB::transaction(function () use ($payment, $status, $reason, &$reservationToken): void {
            $locked = VerifiedPayment::query()->lockForUpdate()->find($payment->id);
            if (! $locked || $locked->fulfilled_at !== null) {
                return;
            }

            $meta = $locked->gateway_metadata ?? [];
            if (in_array($meta['status'] ?? '', ['verified', 'risk_held', 'fulfilled'], true)) {
                return;
            }

            $reservationToken = $meta['coupon_reservation'] ?? null;
            $locked->forceFill([
                'gateway_metadata' => array_merge($meta, [
                    'status' => $status,
                    'failure_reason' => substr($reason, 0, 500),
                ]),
            ])->save();
        }, 3);

        if (is_string($reservationToken) && $reservationToken !== '') {
            $this->couponReservations->release($reservationToken);
        }
    }
}
