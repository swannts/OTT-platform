<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\CatalogImportRunRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class CatalogImportRunRepository implements CatalogImportRunRepositoryInterface
{
    public function paginateForUser(int|string $userId, int $perPage): LengthAwarePaginator
    {
        return DB::table('catalog_import_runs')
            ->where('requested_by', $userId)
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    public function findForUserForUpdate(string $runId, int|string $userId): ?object
    {
        return DB::table('catalog_import_runs')
            ->where('id', $runId)
            ->where('requested_by', $userId)
            ->lockForUpdate()
            ->first();
    }

    public function findById(string $runId): ?object
    {
        return DB::table('catalog_import_runs')->where('id', $runId)->first();
    }

    public function updateById(string $runId, array $attributes): void
    {
        DB::table('catalog_import_runs')->where('id', $runId)->update($attributes);
    }

    public function markDispatchUnknownIfQueued(string $runId): void
    {
        DB::table('catalog_import_runs')
            ->where('id', $runId)
            ->where('status', 'queued')
            ->update([
                'status' => 'dispatch_unknown',
                'error_code' => 'queue_delivery_uncertain',
                'updated_at' => now(),
            ]);
    }
}
