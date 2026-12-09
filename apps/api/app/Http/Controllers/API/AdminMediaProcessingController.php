<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminMediaProcessingServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Media\CleanMediaOrphansRequest;
use App\Http\Requests\API\Media\ListMediaProcessingJobsRequest;
use App\Http\Requests\API\Media\ManageMediaProcessingJobRequest;
use App\Http\Requests\API\Media\MediaAnalyticsRequest;
use App\Http\Requests\API\Media\RetryMediaTranscodeRequest;
use App\Http\Requests\API\Media\UpdateMediaJobPriorityRequest;
use App\Http\Requests\API\Media\ViewMediaAssetRequest;
use App\Http\Requests\API\Media\ViewMediaStorageRequest;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use Illuminate\Http\JsonResponse;

class AdminMediaProcessingController extends Controller
{
    public function __construct(
        private readonly AdminMediaProcessingServiceInterface $service,
    ) {
    }

    public function processingJobs(ListMediaProcessingJobsRequest $request): JsonResponse
    {
        return response()->json($this->service->processingJobs($request->validated()));
    }

    public function cancelProcessingJob(ManageMediaProcessingJobRequest $request, MediaProcessingJob $job): JsonResponse
    {
        return response()->json(['data' => $this->service->cancelProcessingJob($request->user(), $job)]);
    }

    public function providerStatus(ViewMediaAssetRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->providerStatus()]);
    }

    public function refreshProvider(ManageMediaProcessingJobRequest $request, MediaAsset $asset): JsonResponse
    {
        $result = $this->service->refreshProvider($asset);
        if (($result['error'] ?? false) === true) {
            return response()->json(['message' => 'Bunny status could not be refreshed.'], 502);
        }

        return response()->json($result);
    }

    public function retry(RetryMediaTranscodeRequest $request, MediaAsset $asset): JsonResponse
    {
        $priority = (int) ($request->validated('priority') ?? 100);

        return response()->json(['data' => $this->service->retry($request->user(), $asset, $priority)], 202);
    }

    public function updateJobPriority(UpdateMediaJobPriorityRequest $request, MediaProcessingJob $job): JsonResponse
    {
        return response()->json([
            'data' => $this->service->updateJobPriority($request->user(), $job, (int) $request->validated('priority')),
        ]);
    }

    public function analytics(MediaAnalyticsRequest $request): JsonResponse
    {
        $days = (int) ($request->validated('days') ?? 30);

        return response()->json(['data' => $this->service->analytics($days)]);
    }

    public function orphans(ViewMediaStorageRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->orphans()]);
    }

    public function cleanOrphans(CleanMediaOrphansRequest $request): JsonResponse
    {
        $dryRun = (bool) ($request->validated('dry_run') ?? false);

        return response()->json(['data' => $this->service->cleanOrphans($request->user(), $dryRun)]);
    }
}
