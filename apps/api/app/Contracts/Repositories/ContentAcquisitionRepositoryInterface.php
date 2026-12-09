<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface ContentAcquisitionRepositoryInterface
{
    public function paginateLicensors(array $filters): LengthAwarePaginator;

    public function findLicensorById(string $id, bool $lock = false): ?object;

    public function insertLicensor(array $attributes): void;

    public function updateLicensor(string $id, array $attributes): void;

    public function paginateOpportunities(array $filters): LengthAwarePaginator;

    public function findOpportunityById(string $id, bool $lock = false): ?object;

    public function findOpportunityWithLicensor(string $id): ?object;

    public function insertOpportunity(array $attributes): void;

    public function updateOpportunity(string $id, array $attributes): void;

    public function getNegotiationHistory(string $opportunityId): Collection;

    public function findNegotiationByIdempotencyKey(string $opportunityId, string $idempotencyKey): ?object;

    public function insertNegotiationLog(array $attributes): void;

    public function findNegotiationLogById(string $id): ?object;
}
