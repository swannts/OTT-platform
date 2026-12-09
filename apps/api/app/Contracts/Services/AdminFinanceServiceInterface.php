<?php

namespace App\Contracts\Services;

use App\Models\User;
use App\Models\VerifiedPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

interface AdminFinanceServiceInterface
{
    public function overview(): array;

    public function payments(array $filters): LengthAwarePaginator;

    public function paymentDetail(VerifiedPayment $payment): array;

    public function invoice(VerifiedPayment $payment): Response;

    public function reconcilePayment(User $actor, VerifiedPayment $payment): array;

    public function batchReconcile(User $actor, int $limit): array;

    public function disputes(int $perPage): LengthAwarePaginator;

    public function failedProviderEvents(): EloquentCollection;

    public function reconciliation(): array;

    public function reconciliationHistory(): Collection;

    public function report(?string $from, ?string $to): array;

    public function export(array $filters): StreamedResponse;
}
