<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminOperationsSummaryServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Operations\OperationsAnalyticsSummaryRequest;
use App\Http\Requests\API\Operations\OperationsFinanceSummaryRequest;
use App\Http\Requests\API\Operations\OperationsHealthSummaryRequest;
use App\Http\Requests\API\Operations\OperationsMarketingSummaryRequest;
use App\Http\Requests\API\Operations\OperationsMediaSummaryRequest;
use App\Http\Requests\API\Operations\OperationsSubscriptionsSummaryRequest;
use Illuminate\Http\JsonResponse;

final class AdminOperationsController extends Controller
{
    public function __construct(
        private readonly AdminOperationsSummaryServiceInterface $summary,
    ) {}

    public function media(OperationsMediaSummaryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->media()]);
    }

    public function subscriptions(OperationsSubscriptionsSummaryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->subscriptions()]);
    }

    public function finance(OperationsFinanceSummaryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->finance()]);
    }

    public function marketing(OperationsMarketingSummaryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->marketing()]);
    }

    public function analytics(OperationsAnalyticsSummaryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->analytics()]);
    }

    public function operations(OperationsHealthSummaryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->operations()]);
    }
}
