<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\RunCatalogImportJob;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class AdminCatalogImportRunController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $page = DB::table('catalog_import_runs')
            ->where('requested_by', $request->user()->getKey())
            ->orderByDesc('created_at')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json([
            'data' => collect($page->items())->map(fn (object $run): array => [
                'id' => $run->id,
                'entity_type' => $run->entity_type,
                'file_name' => $run->source_filename,
                'status' => $run->status,
                'attempts' => (int) $run->attempts,
                'manual_retry_count' => (int) $run->manual_retry_count,
                'total_rows' => $run->total_rows === null ? null : (int) $run->total_rows,
                'successful_rows' => $run->successful_rows === null ? null : (int) $run->successful_rows,
                'failed_rows' => $run->failed_rows === null ? null : (int) $run->failed_rows,
                'error_code' => $run->error_code,
                'queued_at' => $run->queued_at,
                'started_at' => $run->started_at,
                'finished_at' => $run->finished_at,
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function retry(Request $request, string $runId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.create'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        $run = DB::transaction(function () use ($request, $runId, $data, $audit): object {
            $run = DB::table('catalog_import_runs')->where('id', $runId)
                ->where('requested_by', $request->user()->getKey())->lockForUpdate()->first();
            abort_if(! $run, 404);
            abort_unless(in_array($run->status, ['failed', 'dispatch_unknown'], true), 409, 'Only failed or uncertain imports can be retried.');
            abort_unless(Storage::disk('local')->exists($run->file_path), 410, 'The original import file is no longer available.');

            $retryingFailedRun = $run->status === 'failed';
            DB::table('catalog_import_runs')->where('id', $runId)->update([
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
            $audit->record($request->user(), 'catalog.bulk_import.retry_requested', 'catalog_import', $runId,
                ['status' => $run->status, 'attempts' => (int) $run->attempts],
                ['status' => 'queued', 'retry_kind' => $retryingFailedRun ? 'failed_execution' : 'dispatch_reconciliation', 'reason' => $data['reason']]);

            return DB::table('catalog_import_runs')->where('id', $runId)->first();
        }, 3);

        try {
            RunCatalogImportJob::dispatch($runId);
        } catch (\Throwable $exception) {
            DB::table('catalog_import_runs')->where('id', $runId)->where('status', 'queued')->update([
                'status' => 'dispatch_unknown', 'error_code' => 'queue_delivery_uncertain', 'updated_at' => now(),
            ]);
            Log::error('Catalog import retry queue delivery is uncertain.', ['run_id' => $runId, 'exception' => $exception::class]);
        }

        $run = DB::table('catalog_import_runs')->where('id', $runId)->first();
        return response()->json(['data' => [
            'id' => $run->id,
            'status' => $run->status,
            'attempts' => (int) $run->attempts,
            'manual_retry_count' => (int) $run->manual_retry_count,
            'error_code' => $run->error_code,
        ]], 202);
    }
}
