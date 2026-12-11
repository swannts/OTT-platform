<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Support\Collection;

interface EnterpriseAnalyticsHubServiceInterface
{
    public function metricDefinitions(): Collection;

    public function contentIntelligence(string $from, string $to, ?string $contentType = null): array;

    public function contentRetention(string $contentType, string $contentId, string $mediaVersion = 'v1', ?string $from = null, ?string $to = null): array;

    public function authorizedContentPreview(User $actor, string $contentType, string $contentId, int $positionSeconds = 0): array;

    public function searchContentCatalog(?string $query = null, ?string $contentType = null, int $limit = 25): array;

    public function seriesProgression(string $entertainmentId, ?string $from = null, ?string $to = null): array;

    public function revenueIntelligence(string $from, string $to, string $granularity = 'daily'): array;

    public function contentProfitability(string $period): array;

    public function storeContentCost(User $actor, array $data): void;

    public function attributionPolicies(): Collection;

    public function saveAttributionPolicy(User $actor, string $policyKey, array $data): object;

    public function subscriptionIntelligence(string $from, string $to): array;

    public function audienceIntelligence(string $from, string $to): array;

    public function streamingAndInfraIntelligence(int $hours = 24, ?string $from = null, ?string $to = null): array;

    public function commercialAndAdvertisingIntelligence(string $from, string $to): array;

    public function domainSummary(User $actor, string $domain, string $from, string $to): array;

    public function entityAnalytics(User $actor, string $entityType, string $entityId, string $from, string $to): array;

    public function listDashboards(User $actor): Collection;

    public function resolveCanonicalMetricWidget(User $actor, string $metricKey, string $from, string $to): array;

    public function storeDashboard(User $actor, array $data): object;

    public function updateDashboard(User $actor, string $id, array $data): object;

    public function deleteDashboard(User $actor, string $id): void;

    public function alertsOverview(?string $status = null): array;

    public function storeAlertRule(User $actor, array $data): object;

    public function decideAlertEvent(User $actor, string $eventId, string $action): object;
}
