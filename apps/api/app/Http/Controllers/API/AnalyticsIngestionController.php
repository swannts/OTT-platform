<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AnalyticsIngestionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Public\IngestAnalyticsBatchRequest;
use Illuminate\Http\JsonResponse;

final class AnalyticsIngestionController extends Controller
{
    public function __construct(
        private readonly AnalyticsIngestionServiceInterface $ingestion,
    ) {}

    public function storeBatch(IngestAnalyticsBatchRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->ingestion->ingestBatch($request->user('sanctum'), $request->validated('events')),
        ], 202);
    }

    public function issueAnonymousIdentity(): JsonResponse
    {
        return response()->json([
            'data' => $this->ingestion->issueAnonymousIdentity(),
        ], 201);
    }
}
