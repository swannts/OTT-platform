<?php

namespace App\Contracts\Repositories;

use Illuminate\Support\Collection;

interface EnterpriseAnalyticsRepositoryInterface
{
    public function insertAnalyticsEventsIgnore(array $rows): int;

    public function findPlaybackSessionMap(array $sessionIds): Collection;

    public function listMetricDefinitions(): Collection;

    public function upsertMetricDefinitions(array $rows): void;

    public function listDashboardViews(int $userId, array $departmentIds): Collection;

    public function insertDashboardView(array $attributes): void;

    public function updateDashboardView(string $id, int $ownerId, array $attributes): int;

    public function findDashboardView(string $id): ?object;

    public function deleteDashboardView(string $id, int $ownerId): int;

    public function listAlertRules(): Collection;

    public function insertAlertRule(array $attributes): void;

    public function listAlertEvents(?string $status, int $limit = 100): Collection;

    public function findAlertEvent(string $id, bool $lock = false): ?object;

    public function updateAlertEvent(string $id, array $attributes): void;

    public function insertContentCostAllocation(array $attributes): void;

    public function listAttributionPolicies(): Collection;

    public function upsertAttributionPolicy(string $policyKey, array $attributes): object;
}
