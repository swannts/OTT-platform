<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminTechnicalOperationsServiceInterface
{
    public function health(): array;

    public function playback(int $hours, ?string $eventCode, int $perPage): array;

    public function logs(?string $severity, int $perPage): LengthAwarePaginator;

    public function jobs(int $perPage): LengthAwarePaginator;

    public function retryJob(User $actor, string $jobIdentifier): array;

    public function incidents(array $filters): LengthAwarePaginator;

    public function createIncident(User $actor, array $data): object;

    public function updateIncident(User $actor, int $incidentId, array $data): object;
}
