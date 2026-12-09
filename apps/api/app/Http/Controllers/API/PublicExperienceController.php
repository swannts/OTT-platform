<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\PublicExperienceServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Public\PublicExperienceQueryRequest;
use App\Http\Requests\API\Public\TrackAdEventRequest;
use Illuminate\Http\JsonResponse;

class PublicExperienceController extends Controller
{
    public function __construct(
        private readonly PublicExperienceServiceInterface $service,
    ) {
    }

    public function runtimeConfig(PublicExperienceQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->runtimeConfig($request->string('locale')->toString()),
        ]);
    }

    public function activeDisplayAds(PublicExperienceQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->activeDisplayAds($request->user(), (string) ($request->ip() ?: 'unknown')),
        ]);
    }

    public function trackAdEvent(TrackAdEventRequest $request): JsonResponse
    {
        $response = $this->service->trackAdEvent($request->user(), (string) ($request->ip() ?: 'unknown'), $request->validated());

        return response()->json($response['body'], $response['http_status']);
    }

    public function homepageExperiment(PublicExperienceQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->homepageExperiment(
                $request->user(),
                (string) ($request->ip() ?: 'guest'),
                $request->string('region')->toString(),
                $request->string('device')->toString()
            ),
        ]);
    }
}
