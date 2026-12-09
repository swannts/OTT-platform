<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

interface TechnicalOperationsRepositoryInterface
{
    public function paginateOperationsEvents(?string $severity, int $perPage): LengthAwarePaginator;

    public function paginateFailedJobs(int $perPage): LengthAwarePaginator;

    public function findFailedJobByIdentifier(string $jobIdentifier): ?object;

    public function paginateIncidents(array $filters): LengthAwarePaginator;

    public function insertIncident(array $attributes): int;

    public function findIncidentById(int $incidentId, bool $lock = false): ?object;

    public function updateIncident(int $incidentId, array $attributes): void;

    public function findActiveIncidentAssignee(int $userId): ?object;

    public function getIncidentRecipientsExcluding(int $actorId): EloquentCollection;
}
