<?php

namespace App\Repositories\Analytics;

use App\Contracts\Repositories\EnterpriseAnalyticsRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EnterpriseAnalyticsRepository implements EnterpriseAnalyticsRepositoryInterface
{
    public function insertAnalyticsEventsIgnore(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return DB::table('analytics_events')->insertOrIgnore($rows);
    }

    public function findPlaybackSessionMap(array $sessionIds): Collection
    {
        if ($sessionIds === []) {
            return collect();
        }

        $cols = ['session_id', 'user_id', 'profile_id', 'content_id', 'content_type', 'ended_at', 'expires_at', 'created_at'];
        if (Schema::hasColumn('playback_sessions', 'viewer_key')) {
            $cols[] = 'viewer_key';
        }
        if (Schema::hasColumn('playback_sessions', 'media_version')) {
            $cols[] = 'media_version';
        }

        return DB::table('playback_sessions')
            ->whereIn('session_id', $sessionIds)
            ->get($cols)
            ->keyBy('session_id');
    }

    public function listMetricDefinitions(): Collection
    {
        return DB::table('analytics_metric_definitions')->orderBy('module')->orderBy('metric_key')->get();
    }

    public function upsertMetricDefinitions(array $rows): void
    {
        foreach ($rows as $row) {
            DB::table('analytics_metric_definitions')->updateOrInsert(
                ['metric_key' => $row['metric_key']],
                $row
            );
        }
    }

    public function listDashboardViews(int $userId, array $departmentIds): Collection
    {
        return DB::table('analytics_dashboard_views')
            ->where('owner_id', $userId)
            ->when($departmentIds !== [], function ($q) use ($departmentIds): void {
                $q->orWhere(function ($dept) use ($departmentIds): void {
                    $dept->where('scope', 'department')->whereIn('department_id', $departmentIds);
                });
            })
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    public function insertDashboardView(array $attributes): void
    {
        DB::table('analytics_dashboard_views')->insert($attributes);
    }

    public function updateDashboardView(string $id, int $ownerId, array $attributes): int
    {
        return DB::table('analytics_dashboard_views')
            ->where('id', $id)
            ->where('owner_id', $ownerId)
            ->update($attributes);
    }

    public function findDashboardView(string $id): ?object
    {
        return DB::table('analytics_dashboard_views')->where('id', $id)->first();
    }

    public function deleteDashboardView(string $id, int $ownerId): int
    {
        return DB::table('analytics_dashboard_views')
            ->where('id', $id)
            ->where('owner_id', $ownerId)
            ->delete();
    }

    public function listAlertRules(): Collection
    {
        return DB::table('analytics_alert_rules')->orderBy('name')->get();
    }

    public function insertAlertRule(array $attributes): void
    {
        DB::table('analytics_alert_rules')->insert($attributes);
    }

    public function listAlertEvents(?string $status, int $limit = 100): Collection
    {
        return DB::table('analytics_alert_events as e')
            ->leftJoin('analytics_alert_rules as r', 'r.id', '=', 'e.rule_id')
            ->when($status, fn ($q) => $q->where('e.status', $status))
            ->select('e.*', 'r.name as rule_name')
            ->orderByDesc('e.triggered_at')
            ->limit($limit)
            ->get();
    }

    public function findAlertEvent(string $id, bool $lock = false): ?object
    {
        $query = DB::table('analytics_alert_events')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateAlertEvent(string $id, array $attributes): void
    {
        DB::table('analytics_alert_events')->where('id', $id)->update($attributes);
    }

    public function insertContentCostAllocation(array $attributes): void
    {
        DB::table('analytics_content_cost_allocations')->insert($attributes);
    }

    public function listAttributionPolicies(): Collection
    {
        return DB::table('analytics_attribution_policies')->orderBy('policy_key')->get();
    }

    public function upsertAttributionPolicy(string $policyKey, array $attributes): object
    {
        $existing = DB::table('analytics_attribution_policies')->where('policy_key', $policyKey)->first();
        if ($existing) {
            DB::table('analytics_attribution_policies')->where('id', $existing->id)->update([
                ...$attributes,
                'version' => (int) $existing->version + 1,
                'updated_at' => now('UTC'),
            ]);
        } else {
            DB::table('analytics_attribution_policies')->insert($attributes);
        }

        return DB::table('analytics_attribution_policies')->where('policy_key', $policyKey)->first();
    }
}
