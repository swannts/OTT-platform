<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaQualityServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\ActivateMediaVersionRequest;
use App\Http\Requests\API\Media\ApproveMediaReplacementRequest;
use App\Http\Requests\API\Media\ListMediaReplacementRequestsRequest;
use App\Http\Requests\API\Media\ProposeMediaReplacementRequest;
use App\Http\Requests\API\Media\RejectMediaReplacementRequest;
use App\Http\Requests\API\Media\ReviewMediaQualityRequest;
use App\Http\Requests\API\Media\RollbackMediaVersionRequest;
use App\Http\Requests\API\Media\ViewMediaAssetRequest;
use App\Models\MediaAsset;
use Illuminate\Http\JsonResponse;

class AdminMediaQualityController extends Controller
{
    public function __construct(
        private readonly AdminMediaQualityServiceInterface $service,
    ) {
    }

    public function quality(ViewMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->quality($asset)]);
    }

    public function versions(ViewMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->versions($asset)]);
    }

    public function activateVersion(ActivateMediaVersionRequest $request, MediaAsset $asset): JsonResponse
    {
        return $this->service->activateVersion($request, $asset);
    }

    public function rollbackVersion(RollbackMediaVersionRequest $request, MediaAsset $asset, MediaAsset $version): JsonResponse
    {
        return $this->service->rollbackVersion($request, $asset, $version);
    }

    public function reviewQuality(ReviewMediaQualityRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->reviewQuality($request->user(), $asset, $request->validated())]);
    }

    public function proposeReplacement(ProposeMediaReplacementRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json(['data' => $this->service->proposeReplacement($request->user(), $asset, $request->validated())], 201);
    }

    public function replacementRequests(ListMediaReplacementRequestsRequest $request): JsonResponse
    {
        return response()->json($this->service->replacementRequests($request->validated()));
    }

    public function approveReplacement(ApproveMediaReplacementRequest $request, int $replacement): JsonResponse
    {
        return response()->json([
            'data' => $this->service->approveReplacement($request->user(), $replacement, $request->validated('notes')),
        ]);
    }

    public function rejectReplacement(RejectMediaReplacementRequest $request, int $replacement): JsonResponse
    {
        return response()->json([
            'data' => $this->service->rejectReplacement($request->user(), $replacement, $request->validated('notes')),
        ]);
    }
}
