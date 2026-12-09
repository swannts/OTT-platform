<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminFinanceExpenseServiceInterface
{
    public function summary(): array;

    public function listClaims(array $filters): LengthAwarePaginator;

    /**
     * @return array{claim: object, idempotent_replay: bool, status_code: int}
     */
    public function createClaim(User $actor, array $data): array;

    public function reviewClaim(User $actor, string $claimId, array $data): object;
}
