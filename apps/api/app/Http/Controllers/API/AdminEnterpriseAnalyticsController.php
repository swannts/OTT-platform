<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\EnterpriseAnalyticsHubServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Analytics\DecideAlertEventRequest;
use App\Http\Requests\API\Analytics\EnterpriseAnalyticsQueryRequest;
use App\Http\Requests\API\Analytics\SaveAttributionPolicyRequest;
use App\Http\Requests\API\Analytics\StoreAlertRuleRequest;
use App\Http\Requests\API\Analytics\StoreContentCostRequest;
use App\Http\Requests\API\Analytics\StoreDashboardViewRequest;
use Illuminate\Http\JsonResponse;

final class AdminEnterpriseAnalyticsController extends Controller
{
    public function __construct(
        private readonly EnterpriseAnalyticsHubServiceInterface $hub,
    ) {}

    public function metricDefinitions(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->hub->metricDefinitions()]);
    }

    public function content(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();

        return response()->json([
            'data' => $this->hub->contentIntelligence($from, $to, $request->filled('content_type') ? $request->string('content_type')->toString() : null),
        ]);
    }

    public function retention(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->contentRetention(
                $request->string('content_type')->toString() ?: 'movie',
                $request->string('content_id')->toString() ?: '1',
                $request->string('media_version')->toString() ?: 'v1',
                $request->filled('from') ? $request->string('from')->toString() : null,
                $request->filled('to') ? $request->string('to')->toString() : null
            ),
        ]);
    }

    public function contentSearch(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->searchContentCatalog(
                $request->filled('q') ? $request->string('q')->toString() : null,
                $request->filled('content_type') ? $request->string('content_type')->toString() : null,
                min(50, max(1, $request->integer('limit', 25)))
            ),
        ]);
    }

    public function previewPosition(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->authorizedContentPreview(
                $request->user(),
                $request->string('content_type')->toString() ?: 'movie',
                $request->string('content_id')->toString() ?: '1',
                $request->integer('position_seconds', 0)
            ),
        ]);
    }

    public function seriesProgression(EnterpriseAnalyticsQueryRequest $request, string $entertainment): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->seriesProgression(
                $entertainment,
                $request->string('from')->toString() ?: null,
                $request->string('to')->toString() ?: null
            ),
        ]);
    }

    public function revenue(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();

        return response()->json([
            'data' => $this->hub->revenueIntelligence($from, $to, $request->string('granularity')->toString() ?: 'daily'),
        ]);
    }

    public function profitability(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $period = $request->string('period')->toString() ?: now('Asia/Dhaka')->format('Y-m');

        return response()->json([
            'data' => $this->hub->contentProfitability($period),
        ]);
    }

    public function storeCost(StoreContentCostRequest $request): JsonResponse
    {
        $this->hub->storeContentCost($request->user(), $request->validated());

        return response()->json(['message' => 'Content cost allocation recorded.'], 201);
    }

    public function attributionPolicies(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->hub->attributionPolicies()]);
    }

    public function saveAttributionPolicy(SaveAttributionPolicyRequest $request, string $policyKey): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->saveAttributionPolicy($request->user(), $policyKey, $request->validated()),
        ]);
    }

    public function subscribers(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();

        return response()->json(['data' => $this->hub->subscriptionIntelligence($from, $to)]);
    }

    public function audience(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();

        return response()->json(['data' => $this->hub->audienceIntelligence($from, $to)]);
    }

    public function streaming(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->streamingAndInfraIntelligence(
                $request->integer('hours', 24),
                $request->filled('from') ? $request->string('from')->toString() : null,
                $request->filled('to') ? $request->string('to')->toString() : null
            ),
        ]);
    }

    public function commercial(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();

        return response()->json(['data' => $this->hub->commercialAndAdvertisingIntelligence($from, $to)]);
    }

    public function domainSummary(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();
        $domain = $request->string('domain')->toString() ?: 'catalog';

        return response()->json([
            'data' => $this->hub->domainSummary($request->user(), $domain, $from, $to),
        ]);
    }

    public function entityAnalytics(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();
        $entityType = $request->string('entity_type')->toString();
        $entityId = $request->string('entity_id')->toString();
        abort_if($entityType === '' || $entityId === '', 422, 'entity_type and entity_id are required.');

        return response()->json([
            'data' => $this->hub->entityAnalytics($request->user(), $entityType, $entityId, $from, $to),
        ]);
    }

    public function dashboards(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->hub->listDashboards($request->user())]);
    }

    public function metricWidget(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        $from = $request->string('from')->toString() ?: now('Asia/Dhaka')->subDays(29)->toDateString();
        $to = $request->string('to')->toString() ?: now('Asia/Dhaka')->toDateString();
        $metricKey = $request->string('metric_key')->toString();

        return response()->json([
            'data' => $this->hub->resolveCanonicalMetricWidget($request->user(), $metricKey, $from, $to),
        ]);
    }

    public function storeDashboard(StoreDashboardViewRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->storeDashboard($request->user(), $request->validated()),
        ], 201);
    }

    public function updateDashboard(StoreDashboardViewRequest $request, string $dashboard): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->updateDashboard($request->user(), $dashboard, $request->validated()),
        ]);
    }

    public function deleteDashboard(EnterpriseAnalyticsQueryRequest $request, string $dashboard): JsonResponse
    {
        $this->hub->deleteDashboard($request->user(), $dashboard);

        return response()->json(['message' => 'Custom dashboard deleted.']);
    }

    public function alerts(EnterpriseAnalyticsQueryRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->alertsOverview($request->filled('status') ? $request->string('status')->toString() : null),
        ]);
    }

    public function storeAlertRule(StoreAlertRuleRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->storeAlertRule($request->user(), $request->validated()),
        ], 201);
    }

    public function decideAlertEvent(DecideAlertEventRequest $request, string $event): JsonResponse
    {
        return response()->json([
            'data' => $this->hub->decideAlertEvent($request->user(), $event, (string) $request->validated('action')),
        ]);
    }
}
