<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaUploadBatchServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\ListMediaUploadBatchesRequest;
use App\Http\Requests\API\Media\ManageMediaUploadBatchItemRequest;
use App\Http\Requests\API\Media\StoreMediaUploadBatchRequest;
use Illuminate\Http\JsonResponse;

class AdminMediaUploadBatchController extends Controller
{
    public function __construct(
        private readonly AdminMediaUploadBatchServiceInterface $service,
    ) {
    }

    public function index(ListMediaUploadBatchesRequest $request): JsonResponse
    {
        $perPage = (int) ($request->validated('per_page') ?? 20);

        return response()->json(['data' => $this->service->index($request->user(), $perPage)]);
    }

    public function store(StoreMediaUploadBatchRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->store($request->user(), $request->validated('items')),
        ], 201);
    }

    public function show(ListMediaUploadBatchesRequest $request, string $batch): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user(), $batch)]);
    }

    public function cancelItem(ManageMediaUploadBatchItemRequest $request, string $batch, string $item): JsonResponse
    {
        return response()->json(['data' => $this->service->cancelItem($request->user(), $batch, $item)]);
    }

    public function failItem(ManageMediaUploadBatchItemRequest $request, string $batch, string $item): JsonResponse
    {
        return response()->json(['data' => $this->service->failItem($request->user(), $batch, $item)]);
    }
}
