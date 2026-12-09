<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminFinanceBudgetServiceInterface
{
    public function listBudgets(array $filters): array;

    /**
     * @return array{data: array<string, mixed>, idempotent_replay: bool, status_code: int}
     */
    public function createBudget(User $actor, array $data): array;

    public function reviewBudget(User $actor, string $versionId, array $data): array;
}
