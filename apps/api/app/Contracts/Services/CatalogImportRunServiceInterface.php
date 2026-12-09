<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface CatalogImportRunServiceInterface
{
    public function listRuns(User $actor, int $perPage): LengthAwarePaginator;

    public function retryRun(User $actor, string $runId, string $reason): object;
}
