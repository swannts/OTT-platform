<?php

namespace App\Contracts\Repositories;

use App\Models\VerifiedPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

interface FinanceRepositoryInterface
{
    public function getOverviewMetrics(): array;

    public function paymentFeedQuery(array $filters): Builder;

    public function paginatePayments(array $filters): LengthAwarePaginator;

    public function getPaymentRefunds(int $paymentId): EloquentCollection;

    public function getPaymentDisputes(int $paymentId): EloquentCollection;

    public function findSubscriptionInvoiceData(int $subscriptionId): mixed;

    public function findPpvReceiptData(int $ppvId): mixed;

    public function getBatchReconcileCandidates(int $limit): EloquentCollection;

    public function paginateDisputes(int $perPage): LengthAwarePaginator;

    public function listFailedProviderEvents(int $limit = 50): EloquentCollection;

    public function getReconciliationSummary(): array;

    public function listReconciliationHistory(int $limit = 50): Collection;

    public function getReportData(?string $from, ?string $to): array;
}
