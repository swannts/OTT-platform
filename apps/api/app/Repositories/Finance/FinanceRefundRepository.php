<?php

namespace App\Repositories\Finance;

use App\Contracts\Repositories\FinanceRefundRepositoryInterface;
use App\Models\RefundRequest;
use App\Models\VerifiedPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class FinanceRefundRepository implements FinanceRefundRepositoryInterface
{
    public function paginateRefunds(?string $status, int $perPage): LengthAwarePaginator
    {
        $query = RefundRequest::query()
            ->with(['payment.user:id,first_name,last_name,email', 'requester:id,first_name,last_name,email', 'reviewer:id,first_name,last_name,email'])
            ->latest('id');

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        return $query->paginate($perPage);
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?RefundRequest
    {
        return RefundRequest::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    public function findPaymentForUpdate(int $paymentId): VerifiedPayment
    {
        return VerifiedPayment::query()->lockForUpdate()->findOrFail($paymentId);
    }

    public function sumReservedAmountForPayment(int $paymentId, ?int $exceptRefundId = null, array $statuses = ['pending', 'approved', 'processing', 'succeeded']): int
    {
        $query = RefundRequest::query()
            ->where('verified_payment_id', $paymentId)
            ->whereIn('status', $statuses);

        if ($exceptRefundId !== null) {
            $query->where('id', '!=', $exceptRefundId);
        }

        return (int) $query->sum('amount_minor');
    }

    public function createRefund(array $attributes): RefundRequest
    {
        return RefundRequest::query()->create($attributes);
    }

    public function findRefundForUpdate(int $refundId, bool $withPayment = false): RefundRequest
    {
        $query = RefundRequest::query();
        if ($withPayment) {
            $query->with('payment');
        }

        return $query->lockForUpdate()->findOrFail($refundId);
    }

    public function existsByProviderRefundIdentityExcept(string $identity, int $exceptRefundId): bool
    {
        return RefundRequest::query()
            ->where('provider_refund_identity', $identity)
            ->where('id', '!=', $exceptRefundId)
            ->exists();
    }
}
