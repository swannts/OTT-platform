<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AnalyticsIngestionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Public\IngestAnalyticsBatchRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AnalyticsIngestionController extends Controller
{
    public function __construct(
        private readonly AnalyticsIngestionServiceInterface $ingestion,
    ) {}

    public function storeBatch(IngestAnalyticsBatchRequest $request): JsonResponse
    {
        $consentHeader = strtolower((string) $request->header('X-Analytics-Consent', ''));
        $consentFlag = $request->boolean('analytics_consent', true);
        $consentDenied = $consentHeader === 'denied' || $consentFlag === false;

        return response()->json([
            'data' => $this->ingestion->ingestBatch(
                $request->user('sanctum'),
                $request->validated('events'),
                $consentDenied,
            ),
        ], 202);
    }

    public function issueAnonymousIdentity(Request $request): JsonResponse
    {
        $current = $request->input('current_viewer_key');

        return response()->json([
            'data' => $this->ingestion->issueAnonymousIdentity(is_string($current) ? $current : null),
        ], 201);
    }
}
