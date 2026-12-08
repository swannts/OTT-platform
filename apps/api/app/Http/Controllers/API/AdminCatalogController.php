<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\CatalogServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Catalog\BulkImportCatalogRequest;
use App\Http\Requests\API\Catalog\ListEntertainmentsRequest;
use App\Http\Requests\API\Catalog\StoreEntertainmentRequest;
use App\Http\Requests\API\Catalog\UpdateEntertainmentRequest;
use App\Http\Resources\API\Catalog\EntertainmentResource;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Entertainment\Models\Entertainment;

class AdminCatalogController extends Controller
{
    public function __construct(
        private readonly CatalogServiceInterface $catalog,
    ) {}

    public function entertainments(ListEntertainmentsRequest $request): JsonResponse
    {
        $result = $this->catalog->listEntertainments($request->validated());
        $reviewStatuses = $result['review_statuses'];

        return response()->json([
            'data' => $result['items']->getCollection()->map(
                fn (Entertainment $item): EntertainmentResource => new EntertainmentResource(
                    $item,
                    $reviewStatuses->get((string) $item->getKey())?->status,
                    true,
                ),
            )->values(),
            'meta' => $result['meta'],
        ]);
    }

    public function storeEntertainment(StoreEntertainmentRequest $request): JsonResponse
    {
        $entertainment = $this->catalog->createEntertainment($request->validated(), $request->user());

        return (new EntertainmentResource($entertainment))->response()->setStatusCode(201);
    }

    public function showEntertainment(Request $request, Entertainment $entertainment): EntertainmentResource
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);

        return new EntertainmentResource(
            $entertainment->load('plan:id,name,level'),
            null,
            false,
            $this->catalog->showEntertainmentRelations($entertainment),
        );
    }

    public function updateEntertainment(UpdateEntertainmentRequest $request, Entertainment $entertainment): EntertainmentResource
    {
        $updated = $this->catalog->updateEntertainment($entertainment, $request->validated(), $request->user());

        return new EntertainmentResource($updated);
    }

    public function destroyEntertainment(Request $request, Entertainment $entertainment): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.delete'), 403);

        $this->catalog->deleteEntertainment($entertainment, $request->user());

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function bulkImport(BulkImportCatalogRequest $request): JsonResponse
    {
        $result = $this->catalog->bulkImport($request->validated(), $request->file('file'), $request->user());

        if ($result['rejected']) {
            $validation = $result['validation'];

            return response()->json([
                'message' => $validation['message'],
                'errors' => ['file' => $validation['errors'] ?: [$validation['message']]],
                'data' => [
                    'entity_type' => $result['entity_type'],
                    'status' => 'validation_failed',
                    'errors' => $validation['errors'],
                    'invalid_rows' => $validation['invalid_rows'],
                ],
            ], 422);
        }

        return response()->json(['data' => $result['data']], 202);
    }
}
