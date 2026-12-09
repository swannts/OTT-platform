<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaSavedSearchServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\ListMediaSavedSearchesRequest;
use App\Http\Requests\API\Media\StoreMediaSavedSearchRequest;
use App\Http\Requests\API\Media\UpdateMediaSavedSearchSharingRequest;
use Illuminate\Http\JsonResponse;

final class AdminMediaSavedSearchController extends Controller
{
    public function __construct(
        private readonly AdminMediaSavedSearchServiceInterface $service,
    ) {
    }

    public function index(ListMediaSavedSearchesRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->index($request->user())]);
    }

    public function store(StoreMediaSavedSearchRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->store($request->user(), $request->validated())], 201);
    }

    public function updateSharing(UpdateMediaSavedSearchSharingRequest $request, string $savedSearchId): JsonResponse
    {
        return response()->json([
            'data' => $this->service->updateSharing($request->user(), $savedSearchId, (bool) $request->validated('is_shared')),
        ]);
    }

    public function destroy(ListMediaSavedSearchesRequest $request, string $savedSearchId): JsonResponse
    {
        return response()->json(['data' => $this->service->destroy($request->user(), $savedSearchId)]);
    }
}
