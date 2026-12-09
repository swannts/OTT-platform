<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface ContentRightsRepositoryInterface
{
    /**
     * @param array<string, mixed> $filters
     */
    public function paginateContracts(array $filters): LengthAwarePaginator;

    public function findById(int $contractId): ?object;

    public function findByIdForUpdate(int $contractId): ?object;

    public function insertGetId(array $attributes): int;

    public function updateById(int $contractId, array $attributes): void;

    /**
     * @return Collection<int, object>
     */
    public function findOverlappingActiveCandidates(
        string $contentType,
        string $contentId,
        ?string $startDate,
        ?string $endDate,
        ?int $exceptContractId = null
    ): Collection;

    public function ensureContentExists(string $contentType, string $contentId, bool $lock = false): void;
}
