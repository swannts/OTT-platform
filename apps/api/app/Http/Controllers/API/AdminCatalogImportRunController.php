<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
}
