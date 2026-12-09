<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminAnalyticsOpsServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Analytics\AnalyticsDashboardRequest;
use App\Http\Requests\API\Analytics\AnalyticsRealtimeRequest;
use App\Http\Requests\API\Analytics\ExportAnalyticsCsvRequest;
use App\Http\Requests\API\Analytics\ManageAnalyticsReportsRequest;
use App\Http\Requests\API\Analytics\ScheduleAnalyticsReportRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAnalyticsController extends Controller
{
    public function __construct(
        private readonly AdminAnalyticsOpsServiceInterface $service,
    ) {
    }

    public function dashboard(AnalyticsDashboardRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->dashboard($request->user(), $request->validated())]);
    }

    public function realtime(AnalyticsRealtimeRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->realtime()]);
    }

    public function exportCsv(ExportAnalyticsCsvRequest $request): StreamedResponse
    {
        return $this->service->exportCsv($request->user(), $request->validated());
    }

    public function reports(ManageAnalyticsReportsRequest $request): JsonResponse
    {
        return response()->json($this->service->reports($request->user()));
    }

    public function scheduleReport(ScheduleAnalyticsReportRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->scheduleReport($request->user(), $request->validated())], 201);
    }

    public function cancelReport(ManageAnalyticsReportsRequest $request, int $report): JsonResponse
    {
        return response()->json(['data' => $this->service->cancelReport($request->user(), $report)]);
    }

    public function report(ManageAnalyticsReportsRequest $request, int $report): JsonResponse
    {
        return response()->json(['data' => $this->service->report($request->user(), $report)]);
    }

    public function downloadReportRun(ManageAnalyticsReportsRequest $request, int $run): StreamedResponse
    {
        return $this->service->downloadReportRun($request->user(), $run);
    }
}
