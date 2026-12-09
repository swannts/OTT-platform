<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaAssetServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\AttachMediaToContentRequest;
use App\Http\Requests\API\Media\DestroyMediaAssetRequest;
use App\Http\Requests\API\Media\DrmConfigurationRequest;
use App\Http\Requests\API\Media\ListArchivedMediaRequest;
use App\Http\Requests\API\Media\ListMediaAssetsRequest;
use App\Http\Requests\API\Media\MediaContentOptionsRequest;
use App\Http\Requests\API\Media\RestoreMediaAssetRequest;
use App\Http\Requests\API\Media\ShowMediaAssetRequest;
use App\Http\Requests\API\Media\UpdateMediaAssetRequest;
use App\Http\Requests\API\Media\ViewMediaAssetRequest;
use App\Http\Requests\API\Media\ViewMediaStorageRequest;
use App\Models\MediaAsset;
use Illuminate\Http\JsonResponse;

class AdminMediaController extends Controller
{
    public function __construct(
        private readonly AdminMediaAssetServiceInterface $service,
    ) {
    }

    public function index(ListMediaAssetsRequest $request): JsonResponse
    {
        return response()->json($this->service->index($request->user(), $request->validated()));
    }

    public function show(ShowMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user(), $asset)]);
    }

    public function update(UpdateMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->update($request->user(), $asset, $request->validated())]);
    }

    public function storage(ViewMediaStorageRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->storage()]);
    }

    public function archived(ListArchivedMediaRequest $request): JsonResponse
    {
        return response()->json($this->service->archived($request->validated()));
    }

    public function contentOptions(MediaContentOptionsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->contentOptions((string) $request->validated('search'))]);
    }

    public function restore(RestoreMediaAssetRequest $request, int $assetId): JsonResponse
    {
        return response()->json(['data' => $this->service->restore($request->user(), $assetId)]);
    }

    public function destroy(DestroyMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->destroy($request->user(), $asset, $request->validated('reason'))]);
    }

    public function drmConfiguration(DrmConfigurationRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->drmConfiguration()]);
    }

    public function attachToContent(AttachMediaToContentRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->attachToContent($request->user(), $asset, $request->validated())]);
    }

    public function history(ViewMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->history($asset)]);
    }

    public function renditions(ViewMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->renditions($asset)]);
    }
}
