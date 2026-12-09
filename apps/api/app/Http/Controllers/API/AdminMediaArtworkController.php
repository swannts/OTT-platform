<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaArtworkServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\AddMediaTrackRequest;
use App\Http\Requests\API\Media\DeleteMediaTrackRequest;
use App\Http\Requests\API\Media\ListMediaArtworkRequest;
use App\Http\Requests\API\Media\PreviewMediaAssetRequest;
use App\Http\Requests\API\Media\PreviewMediaFileRequest;
use App\Http\Requests\API\Media\UploadMediaArtworkRequest;
use App\Models\MediaAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminMediaArtworkController extends Controller
{
    public function __construct(
        private readonly AdminMediaArtworkServiceInterface $service,
    ) {
    }

    public function preview(PreviewMediaAssetRequest $request, MediaAsset $asset): JsonResponse
    {
        $result = $this->service->preview($asset);
        if (($result['error'] ?? false) === true) {
            return response()->json(['message' => 'A protected preview could not be authorized.'], 503);
        }

        return response()->json($result);
    }

    public function previewFile(PreviewMediaFileRequest $request, MediaAsset $asset, string $file): BinaryFileResponse|Response
    {
        return $this->service->previewFile($asset, $file);
    }

    public function addTrack(AddMediaTrackRequest $request, MediaAsset $asset): JsonResponse
    {
        return response()->json([
            'data' => $this->service->addTrack($request->user(), $asset, $request->validated(), $request->file('file')),
        ], 201);
    }

    public function deleteTrack(DeleteMediaTrackRequest $request, MediaAsset $asset, int $track): JsonResponse
    {
        $priority = (int) ($request->validated('priority') ?? 100);

        return response()->json([
            'data' => $this->service->deleteTrack($request->user(), $asset, $track, $priority),
        ]);
    }

    public function artworkIndex(ListMediaArtworkRequest $request): JsonResponse
    {
        return response()->json($this->service->artworkIndex($request->validated()));
    }

    public function uploadArtwork(UploadMediaArtworkRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->uploadArtwork($request->user(), $request->validated(), $request->file('file')),
        ], 201);
    }
}
