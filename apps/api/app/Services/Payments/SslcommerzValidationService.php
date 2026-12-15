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
        $payment = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->where('provider_reference', $tranId)
            ->firstOrFail();

        $currentStatus = (string) ($payment->gateway_metadata['status'] ?? self::STATE_PENDING);
        if ($payment->fulfilled_at !== null || in_array($currentStatus, [self::STATE_FULFILLED, self::STATE_REFUNDED], true)) {
            return ['status' => $currentStatus === self::STATE_REFUNDED ? self::STATE_REFUNDED : self::STATE_FULFILLED, 'payment' => $payment, 'fulfilled' => null];
        }
        if ($currentStatus === self::STATE_RISK_REJECTED) {
            return ['status' => self::STATE_RISK_REJECTED, 'payment' => $payment, 'fulfilled' => null,
                'message' => 'Payment was risk-rejected and requires authorized administrative resolution.'];
        }

        // All provider I/O and evidence normalization happen before any DB transaction or row lock.
        $sandbox = $this->resolvePaymentSandbox($payment);
        $storeId = $this->resolvePaymentStoreId($payment);
        if ($sandbox === null || $storeId === null) {
            throw new RuntimeException('SSLCOMMERZ payment is missing its original merchant environment identity.');
        }
        $effectiveValId = trim((string) ($valId ?: $payment->val_id ?: ''));
        $payload = $effectiveValId !== ''
            ? $this->sslcommerz->validateTransaction($effectiveValId, $sandbox, $storeId)
            : $this->extractFirstElement($this->sslcommerz->queryByTranId($tranId, $sandbox, $storeId));
        $validation = SslcommerzPaymentValidationResult::fromProviderPayload($payload, $tranId, $effectiveValId);

        return $this->applyValidationResult($payment, $validation, $sandbox, $storeId, (array) $payment->gateway_metadata);
    }

    /**
     * Authoritatively reconcile a provider payload against a VerifiedPayment record.
     *
     * @param  array<string, mixed>  $validation
     * @return array{status: string, payment: VerifiedPayment, fulfilled: mixed, message?: string}
     */
    public function processProviderPayload(VerifiedPayment $payment, array $validation, string $valId = ''): array
    {
        $result = SslcommerzPaymentValidationResult::fromProviderPayload($validation, (string) $payment->provider_reference, $valId);

        return $this->applyValidationResult($payment, $result, $this->resolvePaymentSandbox($payment), $this->resolvePaymentStoreId($payment), (array) $payment->gateway_metadata);
    }

    private function applyValidationResult(VerifiedPayment $payment, SslcommerzPaymentValidationResult $validation, ?bool $sandbox, ?string $storeId, array $expectedMetadata): array
    {
        $tranId = $validation->transactionId;
        $providerStatus = $validation->status;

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
            $mapped = $providerStatus === 'CANCELLED' ? self::STATE_CANCELLED : self::STATE_FAILED;
            $this->markNonFulfilledState($payment, $mapped, (string) ($validation->error ?? $providerStatus));

            return [
                'status' => $mapped,
                'payment' => $payment->fresh(),
                'fulfilled' => null,
                'message' => "SSLCOMMERZ reported transaction {$mapped}.",
            ];
        }

        if (! in_array($providerStatus, ['VALID', 'VALIDATED'], true)) {
            throw new RuntimeException('SSLCOMMERZ validation did not confirm a valid matching transaction.');
        }
        if ($sandbox === null || $storeId === null
            || ! array_key_exists('sandbox', $expectedMetadata)
            || trim((string) ($expectedMetadata['store_id'] ?? '')) === '') {
            throw new RuntimeException('SSLCOMMERZ payment is missing its original merchant environment identity.');
        }

        return DB::transaction(function () use ($payment, $validation, $sandbox, $storeId, $expectedMetadata, $tranId, $providerStatus): array {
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

            if (in_array($existingStatus, [self::STATE_RISK_REJECTED, self::STATE_RISK_HELD], true)) {
                return ['status' => $existingStatus, 'payment' => $row, 'fulfilled' => null,
                    'message' => 'Payment remains held for authorized risk review.'];
            }
            if (in_array($existingStatus, [self::STATE_FAILED, self::STATE_CANCELLED], true)) {
                return ['status' => $existingStatus, 'payment' => $row, 'fulfilled' => null,
                    'message' => 'A newer local terminal payment decision prevents stale provider fulfillment.'];
            }

            $latestMeta = is_array($row->gateway_metadata) ? $row->gateway_metadata : [];
            if ($row->gateway !== 'sslcommerz' || (string) $row->provider_reference !== $tranId
                || (int) $row->user_id !== (int) $payment->user_id
                || (string) $row->purchase_type !== (string) $payment->purchase_type
                || (string) $row->purchase_id !== (string) $payment->purchase_id
                || (int) $row->amount_minor !== (int) $payment->amount_minor
                || strtoupper((string) $row->currency) !== strtoupper((string) $payment->currency)
                || (string) ($row->bank_tran_id ?? '') !== (string) ($payment->bank_tran_id ?? '')
                || (string) ($latestMeta['store_id'] ?? '') !== (string) ($expectedMetadata['store_id'] ?? '')
                || (array_key_exists('sandbox', $latestMeta) ? (bool) $latestMeta['sandbox'] : null) !== $sandbox
                || (string) ($latestMeta['coupon_reservation'] ?? '') !== (string) ($expectedMetadata['coupon_reservation'] ?? '')
                || (string) ($latestMeta['promotion_id'] ?? '') !== (string) ($expectedMetadata['promotion_id'] ?? '')
                || (string) ($latestMeta['content_type'] ?? '') !== (string) ($expectedMetadata['content_type'] ?? '')
                || trim((string) ($latestMeta['store_id'] ?? '')) !== trim((string) $storeId)) {
                throw new RuntimeException('Payment merchant or transaction identity changed while provider validation was in flight.');
            }

            if ($validation->amountMinor === null || $validation->currency === null
                || (int) $row->amount_minor !== $validation->amountMinor || strtoupper((string) $row->currency) !== $validation->currency) {
                throw new RuntimeException('SSLCOMMERZ validated amount or currency does not match server record.');
            }

            $nextStatus = $validation->riskLevel >= 1 ? self::STATE_RISK_HELD : self::STATE_VERIFIED;
            $updatedMeta = array_merge($meta, [
                'status' => $nextStatus,
                'validated_status' => $providerStatus,
                'risk_title' => $validation->riskTitle,
                'tran_date' => $validation->transactionDate,
            ]);

            $row->forceFill([
                'val_id' => $validation->validationId !== '' ? $validation->validationId : $row->val_id,
                'bank_tran_id' => $validation->bankTransactionId !== '' ? $validation->bankTransactionId : $row->bank_tran_id,
                'risk_level' => $validation->riskLevel,
                'card_type' => isset($validation->raw['card_type']) ? substr((string) $validation->raw['card_type'], 0, 64) : $row->card_type,
                'gateway_metadata' => $updatedMeta,
            ])->save();

            if ($validation->riskLevel >= 1) {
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
                (string) $row->purchase_id,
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
            if (in_array($meta['status'] ?? '', array_merge(self::NON_OVERRIDABLE_STATES, [self::STATE_FAILED, self::STATE_CANCELLED]), true)) {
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
