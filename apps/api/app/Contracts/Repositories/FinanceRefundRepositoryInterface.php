<?php

namespace App\Contracts\Repositories;

use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface FinanceRefundRepositoryInterface
{
    public function paginateRefunds(?string $status, int $perPage): LengthAwarePaginator;

    public function findByIdempotencyKey(string $idempotencyKey): ?RefundRequest;

    public function findPaymentForUpdate(int $paymentId): VerifiedPayment;

    public function sumReservedAmountForPayment(int $paymentId, ?int $exceptRefundId = null, array $statuses = ['pending', 'approved', 'processing', 'succeeded']): int;

    public function createRefund(array $attributes): RefundRequest;

    public function findRefundForUpdate(int $refundId, bool $withPayment = false): RefundRequest;

    public function existsByProviderRefundIdentityExcept(string $identity, int $exceptRefundId): bool;
}
