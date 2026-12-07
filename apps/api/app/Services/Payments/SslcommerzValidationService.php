<?php

namespace App\Services\Payments;

use App\Models\VerifiedPayment;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class SslcommerzValidationService
{
    public const STATE_INITIATED = 'initiated';
    public const STATE_PENDING = 'pending';
    public const STATE_PENDING_VERIFICATION = 'pending_verification';
    public const STATE_VERIFIED = 'verified';
    public const STATE_RISK_HELD = 'risk_held';
    public const STATE_RISK_REJECTED = 'risk_rejected';
    public const STATE_FULFILLED = 'fulfilled';
    public const STATE_FAILED = 'failed';
    public const STATE_CANCELLED = 'cancelled';
    public const STATE_REFUNDED = 'refunded';
    public const STATE_RECOVERY_EXHAUSTED = 'recovery_exhausted';

    public const TERMINAL_STATES = [
        self::STATE_FULFILLED,
        self::STATE_FAILED,
        self::STATE_CANCELLED,
        self::STATE_RISK_REJECTED,
        self::STATE_REFUNDED,
    ];

    public const NON_OVERRIDABLE_STATES = [
        self::STATE_VERIFIED,
        self::STATE_RISK_HELD,
        self::STATE_RISK_REJECTED,
        self::STATE_FULFILLED,
        self::STATE_REFUNDED,
    ];
    public function __construct(
        private readonly SslcommerzService $sslcommerz,
        private readonly PaymentFulfillmentService $fulfillment,
        private readonly CouponReservationService $couponReservations,
    ) {}

    /**
     * Strict decimal string/numeric to integer minor units without float*100 drift.
     * Rejects malformed numbers, scientific notation, invalid negative amounts, and unsupported precision.
     */
    public static function decimalToMinor(string|int|float $amount, int $decimalPlaces = 2, bool $allowNegative = false): int
    {
        if (is_float($amount) && ! is_finite($amount)) {
            throw new InvalidArgumentException('Amount must be a finite number.');
        }

        $raw = is_float($amount)
            ? number_format($amount, $decimalPlaces, '.', '')
            : trim((string) $amount);

        if ($raw === '' || preg_match('/[eE]/', $raw) === 1) {
            throw new InvalidArgumentException('Malformed or scientific-notation decimal amount.');
        }

        $pattern = $allowNegative
            ? '/^-?(?:0|[1-9]\d*)(?:\.(\d+))?$/'
            : '/^(?:0|[1-9]\d*)(?:\.(\d+))?$/';

        if (preg_match($pattern, $raw, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid decimal amount format.');
        }

        $fraction = $matches[1] ?? '';
        if (strlen($fraction) > $decimalPlaces) {
            throw new InvalidArgumentException("Amount exceeds supported precision of {$decimalPlaces} decimal places.");
        }

        $negative = str_starts_with($raw, '-');
        $unsigned = ltrim($raw, '-');
        [$whole, $frac] = array_pad(explode('.', $unsigned, 2), 2, '');

        if ($decimalPlaces <= 0) {
            $minor = (int) $whole;
        } else {
            $padded = str_pad($frac, $decimalPlaces, '0', STR_PAD_RIGHT);
            $minor = ((int) $whole * (10 ** $decimalPlaces)) + (int) $padded;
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
        return DB::transaction(function () use ($tranId, $valId): array {
            $payment = VerifiedPayment::query()
                ->where('gateway', 'sslcommerz')
                ->where('provider_reference', $tranId)
                ->lockForUpdate()
                ->firstOrFail();

            $currentStatus = (string) ($payment->gateway_metadata['status'] ?? self::STATE_PENDING);
            if ($payment->fulfilled_at !== null || in_array($currentStatus, [self::STATE_FULFILLED, self::STATE_REFUNDED], true)) {
                return [
                    'status' => $currentStatus === self::STATE_REFUNDED ? self::STATE_REFUNDED : self::STATE_FULFILLED,
                    'payment' => $payment,
                    'fulfilled' => null,
                ];
            }
            if ($currentStatus === self::STATE_RISK_REJECTED) {
                return [
                    'status' => self::STATE_RISK_REJECTED,
                    'payment' => $payment,
                    'fulfilled' => null,
                    'message' => 'Payment was risk-rejected and requires authorized administrative resolution.',
                ];
            }

            $sandbox = $this->resolvePaymentSandbox($payment);
            $storeId = $this->resolvePaymentStoreId($payment);
            $effectiveValId = trim((string) ($valId ?: $payment->val_id ?: ''));
            $validation = $effectiveValId !== ''
                ? $this->sslcommerz->validateTransaction($effectiveValId, $sandbox, $storeId)
                : $this->extractFirstElement($this->sslcommerz->queryByTranId($tranId, $sandbox, $storeId));

            return $this->processProviderPayload($payment, $validation, $effectiveValId);
        }, 3);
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

        if ($validatedTranId !== '' && $validatedTranId !== $tranId) {
            throw new RuntimeException('SSLCOMMERZ response transaction ID does not match expected payment.');
        }

        if ($providerStatus === 'UNATTEMPTED') {
            $this->markPendingState($payment, 'Customer has not completed SSLCOMMERZ checkout yet.');

            return [
                'status' => self::STATE_PENDING,
                'payment' => $payment->fresh(),
                'fulfilled' => null,
                'message' => 'SSLCOMMERZ checkout has not been attempted yet.',
            ];
        }

        if (in_array($providerStatus, ['FAILED', 'CANCELLED', 'EXPIRED'], true)) {
            if ($validatedTranId !== $tranId) {
                throw new RuntimeException('SSLCOMMERZ failure/cancellation response missing matching tran_id.');
            }
            $mapped = $providerStatus === 'CANCELLED' ? self::STATE_CANCELLED : self::STATE_FAILED;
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

        $currency = strtoupper(trim((string) ($validation['currency_type'] ?? $validation['currency'] ?? '')));
        $rawAmount = $validation['currency_amount'] ?? $validation['amount'] ?? null;
        if ($currency === '' || $rawAmount === null || $rawAmount === '') {
            throw new RuntimeException('SSLCOMMERZ validation response is missing authoritative amount or currency.');
        }

        $amountMinor = self::decimalToMinor((string) $rawAmount);
        $riskLevel = isset($validation['risk_level']) ? (int) $validation['risk_level'] : 0;
        $bankTranId = trim((string) ($validation['bank_tran_id'] ?? ''));
        $resolvedValId = $valId !== '' ? $valId : trim((string) ($validation['val_id'] ?? ''));

        return DB::transaction(function () use ($payment, $tranId, $resolvedValId, $bankTranId, $riskLevel, $validation, $amountMinor, $currency, $providerStatus): array {
            $row = VerifiedPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $meta = is_array($row->gateway_metadata) ? $row->gateway_metadata : [];
            $existingStatus = (string) ($meta['status'] ?? self::STATE_PENDING);

            if ($row->fulfilled_at !== null || in_array($existingStatus, [self::STATE_FULFILLED, self::STATE_REFUNDED], true)) {
                return [
                    'status' => $existingStatus === self::STATE_REFUNDED ? self::STATE_REFUNDED : self::STATE_FULFILLED,
                    'payment' => $row,
                    'fulfilled' => null,
                ];
            }

            if ($existingStatus === self::STATE_RISK_REJECTED) {
                $row->forceFill([
                    'val_id' => $resolvedValId !== '' ? $resolvedValId : $row->val_id,
                    'bank_tran_id' => $bankTranId !== '' ? $bankTranId : $row->bank_tran_id,
                    'gateway_metadata' => array_merge($meta, [
                        'late_provider_valid_after_risk_reject' => true,
                        'late_provider_validated_at' => now()->toIso8601String(),
                    ]),
                ])->save();

                return [
                    'status' => self::STATE_RISK_REJECTED,
                    'payment' => $row->fresh(),
                    'fulfilled' => null,
                    'message' => 'Transaction was risk-rejected and cannot be automatically fulfilled.',
                ];
            }

            if ((int) $row->amount_minor !== $amountMinor || strtoupper((string) $row->currency) !== $currency) {
                throw new RuntimeException('SSLCOMMERZ validated amount or currency does not match server record.');
            }

            $nextStatus = $riskLevel >= 1 ? self::STATE_RISK_HELD : self::STATE_VERIFIED;
            $updatedMeta = array_merge($meta, [
                'status' => $nextStatus,
                'validated_status' => $providerStatus,
                'risk_title' => $validation['risk_title'] ?? null,
                'tran_date' => $validation['tran_date'] ?? null,
            ]);

            $row->forceFill([
                'val_id' => $resolvedValId !== '' ? $resolvedValId : $row->val_id,
                'bank_tran_id' => $bankTranId !== '' ? $bankTranId : $row->bank_tran_id,
                'risk_level' => $riskLevel,
                'card_type' => isset($validation['card_type']) ? substr((string) $validation['card_type'], 0, 64) : $row->card_type,
                'gateway_metadata' => $updatedMeta,
            ])->save();

            if ($riskLevel >= 1) {
                return [
                    'status' => self::STATE_RISK_HELD,
                    'payment' => $row->fresh(),
                    'fulfilled' => null,
                    'message' => 'Payment is held for risk verification before activation.',
                ];
            }

            $fulfilled = $this->fulfillment->fulfillVerifiedPayment(
                'sslcommerz',
                $tranId,
                (int) $row->user_id,
                (string) $row->purchase_type,
                (int) $row->purchase_id,
                (int) $row->amount_minor,
                strtoupper((string) $row->currency),
                ! empty($updatedMeta['promotion_id']) ? (int) $updatedMeta['promotion_id'] : null,
                (string) ($updatedMeta['content_type'] ?? ''),
                ! empty($updatedMeta['coupon_reservation']) ? (string) $updatedMeta['coupon_reservation'] : null
            );

            $row->refresh();
            $row->forceFill([
                'gateway_metadata' => array_merge($row->gateway_metadata ?? $updatedMeta, [
                    'status' => self::STATE_FULFILLED,
                ]),
            ])->save();

            return [
                'status' => self::STATE_FULFILLED,
                'payment' => $row->fresh(),
                'fulfilled' => $fulfilled,
            ];
        }, 3);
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
            return self::STATE_FULFILLED;
        }

        $currentStatus = (string) ($payment->gateway_metadata['status'] ?? self::STATE_PENDING);
        if (in_array($currentStatus, self::NON_OVERRIDABLE_STATES, true)) {
            return $currentStatus;
        }

        try {
            $sandbox = $this->resolvePaymentSandbox($payment);
            $storeId = $this->resolvePaymentStoreId($payment);
            $payload = $this->extractFirstElement($this->sslcommerz->queryByTranId($tranId, $sandbox, $storeId));
            $validatedTranId = trim((string) ($payload['tran_id'] ?? ''));
            $providerStatus = strtoupper(trim((string) ($payload['status'] ?? '')));

            if ($validatedTranId !== '' && $validatedTranId !== $tranId) {
                throw new RuntimeException('SSLCOMMERZ tran_id mismatch during callback verification.');
            }

            if (in_array($providerStatus, ['VALID', 'VALIDATED'], true)) {
                $result = $this->validateAndFulfill($tranId);

                return $result['status'];
            }

            if ($providerStatus === 'UNATTEMPTED') {
                $this->markPendingState($payment, $reason);

                return self::STATE_PENDING;
            }

            if (in_array($providerStatus, ['FAILED', 'CANCELLED', 'EXPIRED'], true) && $validatedTranId === $tranId) {
                $finalState = $providerStatus === 'CANCELLED' ? self::STATE_CANCELLED : self::STATE_FAILED;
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
            if (in_array($meta['status'] ?? '', self::NON_OVERRIDABLE_STATES, true)) {
                return;
            }
            $locked->forceFill([
                'gateway_metadata' => array_merge($meta, [
                    'status' => self::STATE_PENDING_VERIFICATION,
                    'reported_callback_status' => $reportedStatus,
                ]),
            ])->save();
        }, 3);

        return self::STATE_PENDING;
    }

    public function resolvePaymentSandbox(VerifiedPayment $payment): ?bool
    {
        $meta = $payment->gateway_metadata ?? [];

        return array_key_exists('sandbox', $meta) ? (bool) $meta['sandbox'] : null;
    }

    public function resolvePaymentStoreId(VerifiedPayment $payment): ?string
    {
        $meta = $payment->gateway_metadata ?? [];
        $storeId = trim((string) ($meta['store_id'] ?? ''));

        return $storeId !== '' ? $storeId : null;
    }

    private function markPendingState(VerifiedPayment $payment, string $note): void
    {
        DB::transaction(function () use ($payment, $note): void {
            $locked = VerifiedPayment::query()->lockForUpdate()->find($payment->id);
            if (! $locked || $locked->fulfilled_at !== null) {
                return;
            }

            $meta = $locked->gateway_metadata ?? [];
            if (in_array($meta['status'] ?? '', array_merge(self::NON_OVERRIDABLE_STATES, [self::STATE_FAILED, self::STATE_CANCELLED]), true)) {
                return;
            }

            $locked->forceFill([
                'gateway_metadata' => array_merge($meta, [
                    'status' => self::STATE_PENDING,
                    'last_provider_note' => substr($note, 0, 255),
                ]),
            ])->save();
        }, 3);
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
            if (in_array($meta['status'] ?? '', self::NON_OVERRIDABLE_STATES, true)) {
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
