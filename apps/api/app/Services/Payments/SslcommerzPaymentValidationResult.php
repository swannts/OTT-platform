<?php

namespace App\Services\Payments;

use RuntimeException;

/** Immutable provider evidence captured before opening the local fulfillment transaction. */
final readonly class SslcommerzPaymentValidationResult
{
    /** @param array<string, mixed> $raw */
    private function __construct(
        public string $transactionId,
        public string $status,
        public ?string $currency,
        public ?int $amountMinor,
        public int $riskLevel,
        public string $bankTransactionId,
        public string $validationId,
        public ?string $riskTitle,
        public ?string $transactionDate,
        public ?string $error,
        public array $raw,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromProviderPayload(array $payload, string $expectedTransactionId, string $validationId = ''): self
    {
        $status = strtoupper(trim((string) ($payload['status'] ?? '')));
        $transactionId = trim((string) ($payload['tran_id'] ?? ''));
        $providerValidationId = trim((string) ($payload['val_id'] ?? ''));
        if ($transactionId !== '' && $transactionId !== $expectedTransactionId) {
            throw new RuntimeException('SSLCOMMERZ response transaction ID does not match expected payment.');
        }
        if ($validationId !== '' && $providerValidationId !== '' && $providerValidationId !== $validationId) {
            throw new RuntimeException('SSLCOMMERZ response validation ID does not match the requested validation.');
        }

        if (in_array($status, ['VALID', 'VALIDATED'], true) && $transactionId !== $expectedTransactionId) {
            throw new RuntimeException('SSLCOMMERZ validation did not confirm a matching transaction.');
        }
        if (in_array($status, ['FAILED', 'CANCELLED', 'EXPIRED'], true) && $transactionId !== $expectedTransactionId) {
            throw new RuntimeException('SSLCOMMERZ failure/cancellation response is missing the matching tran_id.');
        }

        $currency = strtoupper(trim((string) ($payload['currency_type'] ?? $payload['currency'] ?? '')));
        $rawAmount = $payload['currency_amount'] ?? $payload['amount'] ?? null;
        $amountMinor = null;
        if (in_array($status, ['VALID', 'VALIDATED'], true)) {
            if ($currency === '' || $rawAmount === null || $rawAmount === '') {
                throw new RuntimeException('SSLCOMMERZ validation response is missing authoritative amount or currency.');
            }
            $amountMinor = SslcommerzValidationService::decimalToMinor((string) $rawAmount);
        }

        return new self(
            $expectedTransactionId,
            $status,
            $currency !== '' ? $currency : null,
            $amountMinor,
            isset($payload['risk_level']) ? (int) $payload['risk_level'] : 0,
            trim((string) ($payload['bank_tran_id'] ?? '')),
            $validationId !== '' ? $validationId : $providerValidationId,
            isset($payload['risk_title']) ? (string) $payload['risk_title'] : null,
            isset($payload['tran_date']) ? (string) $payload['tran_date'] : null,
            isset($payload['error']) ? (string) $payload['error'] : null,
            $payload,
        );
    }
}
