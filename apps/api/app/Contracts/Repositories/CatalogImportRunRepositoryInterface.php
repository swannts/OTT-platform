<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface CatalogImportRunRepositoryInterface
{
    public function paginateForUser(int|string $userId, int $perPage): LengthAwarePaginator;

    public function findForUserForUpdate(string $runId, int|string $userId): ?object;

    public function findById(string $runId): ?object;

    public function updateById(string $runId, array $attributes): void;

    public function markDispatchUnknownIfQueued(string $runId): void;
}
