<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface FinanceBudgetRepositoryInterface
{
    public function paginateVersions(array $filters): LengthAwarePaginator;

    public function getClaimTotalsForPeriods(Collection $periods, Collection $categories, Collection $currencies): Collection;

    public function findVersionByIdempotencyKey(string $idempotencyKey): ?object;

    public function ensureScopeAndLock(string $period, string $category, string $currency): object;

    public function hasPendingVersionForScope(string $scopeId): bool;

    public function insertVersion(array $attributes): void;

    public function incrementScopeNextRevision(string $scopeId, int $nextRevision): void;

    public function findVersionById(string $versionId, bool $lock = false): ?object;

    public function findScopeForUpdate(string $scopeId): ?object;

    public function supersedeApprovedVersions(string $scopeId): void;

    public function updateVersion(string $versionId, array $attributes): void;
}
