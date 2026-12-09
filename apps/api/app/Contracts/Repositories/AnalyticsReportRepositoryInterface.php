<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AnalyticsReportRepositoryInterface
{
    public function paginateForUser(int $userId, int $perPage = 25): LengthAwarePaginator;

    public function createRun(array $attributes): int;

    public function findRunById(int $id): ?object;

    public function findRunForUser(int $id, int $userId, bool $lockForUpdate = false): ?object;

    public function cancelQueuedRun(int $id): void;
}
