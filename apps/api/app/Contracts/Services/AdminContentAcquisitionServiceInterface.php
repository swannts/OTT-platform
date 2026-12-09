<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AdminContentAcquisitionServiceInterface
{
    public function listLicensors(array $filters): LengthAwarePaginator;

    public function createLicensor(User $actor, array $data): object;

    public function updateLicensor(User $actor, string $licensorId, array $data): object;

    public function listOpportunities(array $filters): LengthAwarePaginator;

    public function createOpportunity(User $actor, array $data): object;

    public function updateOpportunity(User $actor, string $opportunityId, array $data): object;

    public function submitOpportunity(User $actor, string $opportunityId): object;

    public function decideOpportunity(User $actor, string $opportunityId, array $data): object;

    /**
     * @return array{entries: Collection, idempotency_key: string}
     */
    public function negotiationHistory(User $actor, string $opportunityId): array;

    /**
     * @return array{entry: object, created: bool}
     */
    public function recordNegotiation(User $actor, string $opportunityId, array $data): array;
}
