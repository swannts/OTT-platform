<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminVideoCatalogServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Catalog\DestroyVideoCatalogRequest;
use App\Http\Requests\API\Catalog\ListVideoCatalogRequest;
use App\Http\Requests\API\Catalog\ShowVideoCatalogRequest;
use App\Http\Requests\API\Catalog\StoreVideoCatalogRequest;
use App\Http\Requests\API\Catalog\UpdateVideoCatalogRequest;
use App\Http\Requests\API\Catalog\UploadVideoArtworkRequest;
use App\Http\Resources\API\Catalog\VideoCatalogResource;
use Illuminate\Http\JsonResponse;
use Modules\Video\Models\Video;

final class AdminVideoCatalogController extends Controller
{
    public function __construct(
        private readonly AdminVideoCatalogServiceInterface $videos,
    ) {}

    public function uploadArtwork(UploadVideoArtworkRequest $request): JsonResponse
    {
        return response()->json([
            'data' => ['url' => $this->videos->uploadArtwork($request->file('image'))],
        ], 201);
    }

    public function index(ListVideoCatalogRequest $request): JsonResponse
    {
        $result = $this->videos->listVideos($request->validated());
        $videos = $result['videos'];
        $reviewStatuses = $result['review_statuses'];

        return response()->json([
            'data' => $videos->getCollection()->map(
                fn (Video $video): array => (new VideoCatalogResource(
                    $video,
                    $reviewStatuses->get((string) $video->getKey())?->status,
                    true
                ))->resolve($request)
            )->values(),
            'plans' => $result['plans'],
            'meta' => [
                'current_page' => $videos->currentPage(),
                'last_page' => $videos->lastPage(),
                'per_page' => $videos->perPage(),
                'total' => $videos->total(),
            ],
        ]);
    }

    public function store(StoreVideoCatalogRequest $request): JsonResponse
    {
        $video = $this->videos->createVideo($request->user(), $request->validated());

        return response()->json([
            'data' => (new VideoCatalogResource($video))->resolve($request),
        ], 201);
    }

    public function show(ShowVideoCatalogRequest $request, Video $video): JsonResponse
    {
        $loaded = $this->videos->getVideo($video);

        return response()->json([
            'data' => (new VideoCatalogResource($loaded))->resolve($request),
        ]);
    }

    public function update(UpdateVideoCatalogRequest $request, Video $video): JsonResponse
    {
        $updated = $this->videos->updateVideo($request->user(), $video, $request->validated());

        return response()->json([
            'data' => (new VideoCatalogResource($updated))->resolve($request),
        ]);
    }

    public function destroy(DestroyVideoCatalogRequest $request, Video $video): JsonResponse
    {
        $retainedMediaAssetId = $this->videos->deleteVideo($request->user(), $video);

        return response()->json([
            'data' => [
                'deleted' => true,
                'retained_media_asset_id' => $retainedMediaAssetId,
            ],
        ]);
    }
}
