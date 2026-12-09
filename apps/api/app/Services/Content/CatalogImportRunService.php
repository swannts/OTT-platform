<?php

namespace App\Services\Content;

use App\Contracts\Repositories\CatalogImportRunRepositoryInterface;
use App\Contracts\Services\CatalogImportRunServiceInterface;
use App\Jobs\RunCatalogImportJob;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class CatalogImportRunService implements CatalogImportRunServiceInterface
{
    public function __construct(
        private readonly CatalogImportRunRepositoryInterface $runs,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listRuns(User $actor, int $perPage): LengthAwarePaginator
    {
        return $this->runs->paginateForUser($actor->getKey(), $perPage);
    }

    public function retryRun(User $actor, string $runId, string $reason): object
    {
        DB::transaction(function () use ($actor, $runId, $reason): object {
            $run = $this->runs->findForUserForUpdate($runId, $actor->getKey());
            abort_if(! $run, 404);
            abort_unless(in_array($run->status, ['failed', 'dispatch_unknown'], true), 409, 'Only failed or uncertain imports can be retried.');
            abort_unless(Storage::disk('local')->exists($run->file_path), 410, 'The original import file is no longer available.');

            $retryingFailedRun = $run->status === 'failed';
            $this->runs->updateById($runId, [
                'status' => 'queued',
                'attempts' => $retryingFailedRun ? 0 : $run->attempts,
                'manual_retry_count' => (int) $run->manual_retry_count + (int) $retryingFailedRun,
                'claim_token' => null,
                'error_code' => null,
                'total_rows' => null,
                'successful_rows' => null,
                'failed_rows' => null,
                'started_at' => $retryingFailedRun ? null : $run->started_at,
                'finished_at' => null,
                'queued_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->record(
                $actor,
                'catalog.bulk_import.retry_requested',
                'catalog_import',
                $runId,
                ['status' => $run->status, 'attempts' => (int) $run->attempts],
                ['status' => 'queued', 'retry_kind' => $retryingFailedRun ? 'failed_execution' : 'dispatch_reconciliation', 'reason' => $reason]
            );

            return $this->runs->findById($runId);
        }, 3);

        try {
            RunCatalogImportJob::dispatch($runId);
        } catch (\Throwable $exception) {
            $this->runs->markDispatchUnknownIfQueued($runId);
            Log::error('Catalog import retry queue delivery is uncertain.', ['run_id' => $runId, 'exception' => $exception::class]);
        }

        return $this->runs->findById($runId);
    }
}
