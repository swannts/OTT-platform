<?php

namespace App\Services\Operations;

use App\Contracts\Repositories\OperationsSummaryRepositoryInterface;
use App\Contracts\Services\AdminOperationsSummaryServiceInterface;

final class AdminOperationsSummaryService implements AdminOperationsSummaryServiceInterface
{
    public function __construct(
        private readonly OperationsSummaryRepositoryInterface $repository,
    ) {}

    public function media(): array
    {
        return $this->repository->getMediaSummary();
    }

    public function subscriptions(): array
    {
        return $this->repository->getSubscriptionsSummary();
    }

    public function finance(): array
    {
        return $this->repository->getFinanceSummary();
    }

    public function marketing(): array
    {
        return $this->repository->getMarketingSummary();
    }

    public function analytics(): array
    {
        return $this->repository->getAnalyticsSummary();
    }

    public function operations(): array
    {
        return $this->repository->getOperationsHealth();
    }
}
