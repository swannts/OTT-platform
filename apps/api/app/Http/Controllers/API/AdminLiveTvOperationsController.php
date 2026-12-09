<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminLiveTvOperationsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\LiveTv\DestroyLiveTvChannelRequest;
use App\Http\Requests\API\LiveTv\ListLiveTvProbeHistoryRequest;
use App\Http\Requests\API\LiveTv\ListLiveTvSchedulesRequest;
use App\Http\Requests\API\LiveTv\StoreLiveTvChannelRequest;
use App\Http\Requests\API\LiveTv\StoreLiveTvScheduleRequest;
use App\Http\Requests\API\LiveTv\TransitionLiveTvScheduleRequest;
use App\Http\Requests\API\LiveTv\UpdateLiveTvChannelRequest;
use App\Http\Requests\API\LiveTv\UpdateLiveTvChannelStatusRequest;
use App\Http\Requests\API\LiveTv\UpdateLiveTvScheduleRequest;
use App\Http\Requests\API\LiveTv\ViewLiveTvOperationsRequest;
use App\Http\Resources\API\LiveTv\LiveTvCategoryResource;
use App\Http\Resources\API\LiveTv\LiveTvChannelListItemResource;
use App\Http\Resources\API\LiveTv\LiveTvChannelResource;
use Illuminate\Http\JsonResponse;

final class AdminLiveTvOperationsController extends Controller
{
    public function __construct(
        private readonly AdminLiveTvOperationsServiceInterface $liveTv,
    ) {}

    public function channels(ViewLiveTvOperationsRequest $request): JsonResponse
    {
        $result = $this->liveTv->listChannels();
        $scheduleCounts = $result['schedule_counts'];

        return response()->json([
            'data' => $result['channels']->map(
                fn ($channel): array => (new LiveTvChannelListItemResource($channel, $scheduleCounts))->resolve($request)
            ),
        ]);
    }

    public function probeHistory(ListLiveTvProbeHistoryRequest $request, string $channel): JsonResponse
    {
        $filters = $request->validated();

        return response()->json($this->liveTv->probeHistory($channel, (int) ($filters['per_page'] ?? 20)));
    }

    public function categories(ViewLiveTvOperationsRequest $request): JsonResponse
    {
        return response()->json([
            'data' => LiveTvCategoryResource::collection($this->liveTv->listCategories())->resolve($request),
        ]);
    }

    public function storeChannel(StoreLiveTvChannelRequest $request): JsonResponse
    {
        $channel = $this->liveTv->createChannel($request->user(), $request->validated());

        return response()->json([
            'data' => (new LiveTvChannelResource($channel))->resolve($request),
        ], 201);
    }

    public function updateChannel(UpdateLiveTvChannelRequest $request, string $channel): JsonResponse
    {
        $updated = $this->liveTv->updateChannel($request->user(), $channel, $request->validated());

        return response()->json([
            'data' => (new LiveTvChannelResource($updated))->resolve($request),
        ]);
    }

    public function destroyChannel(DestroyLiveTvChannelRequest $request, string $channel): JsonResponse
    {
        $this->liveTv->deleteChannel($request->user(), $channel);

        return response()->json(['data' => ['id' => $channel, 'deleted' => true]]);
    }

    public function probeChannel(ViewLiveTvOperationsRequest $request, string $channel): JsonResponse
    {
        return response()->json([
            'data' => $this->liveTv->probeChannel($request->user(), $channel),
        ]);
    }

    public function schedules(ListLiveTvSchedulesRequest $request): JsonResponse
    {
        return response()->json($this->liveTv->listSchedules($request->validated()));
    }

    public function createSchedule(StoreLiveTvScheduleRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->liveTv->createSchedule($request->user(), $request->validated()),
        ], 201);
    }

    public function updateSchedule(UpdateLiveTvScheduleRequest $request, int $schedule): JsonResponse
    {
        return response()->json([
            'data' => $this->liveTv->updateSchedule($request->user(), $schedule, $request->validated()),
        ]);
    }

    public function updateChannelStatus(UpdateLiveTvChannelStatusRequest $request, string $channel): JsonResponse
    {
        $item = $this->liveTv->updateChannelStatus($request->user(), $channel, $request->validated());

        return response()->json(['data' => ['id' => $channel, 'status' => (bool) $item->status]]);
    }

    public function transitionSchedule(TransitionLiveTvScheduleRequest $request, int $schedule): JsonResponse
    {
        return response()->json([
            'data' => $this->liveTv->transitionSchedule($request->user(), $schedule, $request->validated()),
        ]);
    }
}
