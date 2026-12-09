<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminTechnicalOperationsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Operations\CreateOperationsIncidentRequest;
use App\Http\Requests\API\Operations\InspectTechnicalPlaybackRequest;
use App\Http\Requests\API\Operations\ListFailedJobsRequest;
use App\Http\Requests\API\Operations\ListOperationsIncidentsRequest;
use App\Http\Requests\API\Operations\ListTechnicalLogsRequest;
use App\Http\Requests\API\Operations\RetryFailedJobRequest;
use App\Http\Requests\API\Operations\UpdateOperationsIncidentRequest;
use App\Http\Resources\API\Operations\OperationsEventResource;
use App\Http\Resources\API\Operations\OperationsIncidentResource;
use Illuminate\Http\JsonResponse;

final class AdminTechnicalOperationsController extends Controller
{
    public function __construct(
        private readonly AdminTechnicalOperationsServiceInterface $technical,
    ) {}

    public function health(): JsonResponse
    {
        return response()->json(['data' => $this->technical->health()]);
    }

    public function playback(InspectTechnicalPlaybackRequest $request): JsonResponse
    {
        $filters = $request->validated();

        return response()->json([
            'data' => $this->technical->playback(
                (int) ($filters['hours'] ?? 24),
                $filters['event_code'] ?? null,
                (int) ($filters['per_page'] ?? 25)
            ),
        ]);
    }

    public function logs(ListTechnicalLogsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $events = $this->technical->logs($validated['severity'] ?? null, (int) ($validated['per_page'] ?? 50));

        return response()->json([
            'data' => OperationsEventResource::collection($events->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $events->currentPage(),
                'last_page' => $events->lastPage(),
                'total' => $events->total(),
            ],
        ]);
    }

    public function jobs(ListFailedJobsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $jobs = $this->technical->jobs((int) ($validated['per_page'] ?? 25));

        return response()->json([
            'data' => $jobs->getCollection(),
            'meta' => [
                'current_page' => $jobs->currentPage(),
                'last_page' => $jobs->lastPage(),
                'per_page' => $jobs->perPage(),
                'total' => $jobs->total(),
            ],
        ]);
    }

    public function retryJob(string $job, RetryFailedJobRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->technical->retryJob($request->user(), $job),
        ]);
    }

    public function incidents(ListOperationsIncidentsRequest $request): JsonResponse
    {
        $page = $this->technical->incidents($request->validated());

        return response()->json([
            'data' => OperationsIncidentResource::collection($page->items())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function createIncident(CreateOperationsIncidentRequest $request): JsonResponse
    {
        $incident = $this->technical->createIncident($request->user(), $request->validated());

        return response()->json([
            'data' => (new OperationsIncidentResource($incident))->resolve($request),
        ], 201);
    }

    public function updateIncident(int $incident, UpdateOperationsIncidentRequest $request): JsonResponse
    {
        $updated = $this->technical->updateIncident($request->user(), $incident, $request->validated());

        return response()->json([
            'data' => (new OperationsIncidentResource($updated))->resolve($request),
        ]);
    }
}
