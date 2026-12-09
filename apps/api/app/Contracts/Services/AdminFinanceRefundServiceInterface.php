<?php

namespace App\Contracts\Services;

use App\Models\RefundRequest;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

interface AdminFinanceRefundServiceInterface
{
    public function refunds(?string $status, int $perPage): LengthAwarePaginator;

    public function requestRefund(User $actor, array $data): RefundRequest;

    public function reviewRefund(User $actor, RefundRequest $refund, array $data): RefundRequest;

    public function executeRefund(User $actor, RefundRequest $refund, array $data): JsonResponse;

    public function refundStatus(User $actor, RefundRequest $refund): array;
}
