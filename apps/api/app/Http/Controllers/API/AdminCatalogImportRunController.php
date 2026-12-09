<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\CatalogImportRunServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Catalog\ListCatalogImportRunsRequest;
use App\Http\Requests\API\Catalog\RetryCatalogImportRunRequest;
use App\Http\Resources\API\Catalog\CatalogImportRunResource;
use App\Http\Resources\API\Catalog\CatalogImportRunRetryResource;
use Illuminate\Http\JsonResponse;

final class AdminCatalogImportRunController extends Controller
{
    public function __construct(
        private readonly CatalogImportRunServiceInterface $importRuns,
    ) {}

    public function index(ListCatalogImportRunsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $page = $this->importRuns->listRuns($request->user(), (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => CatalogImportRunResource::collection($page->items())->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function retry(RetryCatalogImportRunRequest $request, string $runId): JsonResponse
    {
        $data = $request->validated();
        $run = $this->importRuns->retryRun($request->user(), $runId, $data['reason']);

        return response()->json([
            'data' => (new CatalogImportRunRetryResource($run))->resolve(),
        ], 202);
    }
}
