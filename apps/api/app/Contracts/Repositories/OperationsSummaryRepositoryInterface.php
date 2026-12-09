<?php

namespace App\Contracts\Repositories;

interface OperationsSummaryRepositoryInterface
{
    public function getMediaSummary(): array;

    public function getSubscriptionsSummary(): array;

    public function getFinanceSummary(): array;

    public function getMarketingSummary(): array;

    public function getAnalyticsSummary(): array;

    public function getOperationsHealth(): array;
}
