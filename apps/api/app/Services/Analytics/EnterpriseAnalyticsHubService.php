<?php

namespace App\Services\Analytics;

use App\Contracts\Repositories\EnterpriseAnalyticsRepositoryInterface;
use App\Contracts\Services\EnterpriseAnalyticsHubServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class EnterpriseAnalyticsHubService implements EnterpriseAnalyticsHubServiceInterface
{
    public function __construct(
        private readonly EnterpriseAnalyticsRepositoryInterface $repository,
        private readonly AnalyticsMetricRegistryService $registry,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function metricDefinitions(): Collection
    {
        return $this->registry->listAll();
    }

    public function contentIntelligence(string $from, string $to, ?string $contentType = null): array
    {
        $cacheKey = "analytics:hub:content:{$from}:{$to}:".($contentType ?: 'all');

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($from, $to, $contentType): array {
            $leaderboard = DB::table('analytics_content_daily')
                ->whereBetween('metric_date', [$from, $to])
                ->when($contentType, fn ($q) => $q->where('content_type', $contentType))
                ->selectRaw('content_type, content_id, SUM(impressions) as impressions, SUM(detail_visits) as detail_visits, SUM(playback_requests) as playback_requests, SUM(playback_starts) as playback_starts, SUM(qualified_views) as qualified_views, SUM(unique_viewers) as unique_viewers_sum, SUM(total_watch_seconds) as total_watch_seconds, SUM(completions) as completions, SUM(watchlist_adds) as watchlist_adds, SUM(favorites) as favorites, SUM(playback_errors) as playback_errors')
                ->groupBy('content_type', 'content_id')
                ->orderByDesc('qualified_views')
                ->limit(50)
                ->get()
                ->map(function (object $row): array {
                    $starts = (int) $row->playback_starts;
                    $impressions = (int) $row->impressions;

                    return [
                        'content_type' => $row->content_type,
                        'content_id' => (int) $row->content_id,
                        'impressions' => $impressions,
                        'detail_visits' => (int) $row->detail_visits,
                        'selection_rate_pct' => $impressions > 0 ? round(((int) $row->detail_visits / $impressions) * 100, 2) : null,
                        'playback_requests' => (int) $row->playback_requests,
                        'playback_starts' => $starts,
                        'qualified_views' => (int) $row->qualified_views,
                        'watch_hours' => round(((int) $row->total_watch_seconds) / 3600, 2),
                        'completion_rate_pct' => $starts > 0 ? round(((int) $row->completions / $starts) * 100, 2) : null,
                        'watchlist_adds' => (int) $row->watchlist_adds,
                        'favorites' => (int) $row->favorites,
                        'playback_errors' => (int) $row->playback_errors,
                    ];
                })
                ->all();

            $dailyTrend = DB::table('analytics_content_daily')
                ->whereBetween('metric_date', [$from, $to])
                ->when($contentType, fn ($q) => $q->where('content_type', $contentType))
                ->selectRaw('metric_date, SUM(impressions) as impressions, SUM(playback_starts) as playback_starts, SUM(qualified_views) as qualified_views, SUM(total_watch_seconds) as total_watch_seconds, SUM(completions) as completions')
                ->groupBy('metric_date')
                ->orderBy('metric_date')
                ->get();

            $catalogCounts = [
                'published_movies' => Schema::hasTable('entertainments') ? DB::table('entertainments')->where('type', 'movie')->where('status', 1)->whereNull('deleted_at')->count() : 0,
                'published_series' => Schema::hasTable('entertainments') ? DB::table('entertainments')->where('type', 'tvshow')->where('status', 1)->whereNull('deleted_at')->count() : 0,
                'published_episodes' => Schema::hasTable('episodes') ? DB::table('episodes')->where('status', 1)->whereNull('deleted_at')->count() : 0,
                'active_livetv_channels' => Schema::hasTable('live_tv_channels') ? DB::table('live_tv_channels')->where('status', 1)->whereNull('deleted_at')->count() : 0,
            ];

            return [
                'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
                'catalog_counts' => $catalogCounts,
                'daily_trend' => $dailyTrend,
                'leaderboard' => $leaderboard,
            ];
        });
    }

    public function contentRetention(string $contentType, int $contentId, string $mediaVersion = 'v1'): array
    {
        $buckets = DB::table('analytics_content_retention')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->where('media_version', $mediaVersion)
            ->orderBy('bucket_index')
            ->get();

        $baseline = $buckets->max('viewers_reached') ?: 0;

        return [
            'content_type' => $contentType,
            'content_id' => $contentId,
            'media_version' => $mediaVersion,
            'starting_viewers' => (int) $baseline,
            'buckets' => $buckets->map(fn (object $b): array => [
                'bucket_index' => (int) $b->bucket_index,
                'bucket_start_sec' => (int) $b->bucket_start_sec,
                'bucket_end_sec' => (int) $b->bucket_end_sec,
                'viewers_reached' => (int) $b->viewers_reached,
                'retention_pct' => $baseline > 0 ? round(((int) $b->viewers_reached / $baseline) * 100, 2) : null,
                'watch_seconds' => (int) $b->watch_seconds,
                'replay_count' => (int) $b->replay_count,
                'seek_forward_count' => (int) $b->seek_forward_count,
                'seek_backward_count' => (int) $b->seek_backward_count,
                'abandonment_count' => (int) $b->abandonment_count,
            ])->all(),
        ];
    }

    public function seriesProgression(int $entertainmentId): array
    {
        $episodes = DB::table('episodes')
            ->where('entertainment_id', $entertainmentId)
            ->whereNull('deleted_at')
            ->orderBy('season_id')
            ->orderBy('id')
            ->get(['id', 'name', 'season_id']);

        if ($episodes->isEmpty()) {
            return ['entertainment_id' => $entertainmentId, 'episodes' => []];
        }

        $epIds = $episodes->pluck('id')->all();
        $firstEpisodeId = (int) $episodes->first()->id;

        $firstEpViewers = DB::table('analytics_events')
            ->where('content_type', 'episode')
            ->where('content_id', $firstEpisodeId)
            ->where('event_type', 'playback_started')
            ->distinct()
            ->pluck('viewer_key')
            ->all();

        $cohortSize = count($firstEpViewers);

        $stats = DB::table('analytics_content_daily')
            ->where('content_type', 'episode')
            ->whereIn('content_id', $epIds)
            ->selectRaw('content_id, SUM(playback_starts) as starts, SUM(completions) as completions, SUM(total_watch_seconds) as watch_seconds')
            ->groupBy('content_id')
            ->get()
            ->keyBy('content_id');

        $retainedCounts = $cohortSize > 0
            ? DB::table('analytics_events')
                ->where('content_type', 'episode')
                ->whereIn('content_id', $epIds)
                ->where('event_type', 'playback_started')
                ->whereIn('viewer_key', $firstEpViewers)
                ->selectRaw('content_id, COUNT(DISTINCT viewer_key) as cohort_viewers')
                ->groupBy('content_id')
                ->pluck('cohort_viewers', 'content_id')
            : collect();

        return [
            'entertainment_id' => $entertainmentId,
            'cohort_baseline_episode_id' => $firstEpisodeId,
            'cohort_size' => $cohortSize,
            'episodes' => $episodes->map(function (object $ep) use ($stats, $retainedCounts, $cohortSize): array {
                $s = $stats->get($ep->id);
                $cohortViewers = (int) ($retainedCounts[$ep->id] ?? 0);

                return [
                    'episode_id' => (int) $ep->id,
                    'name' => $ep->name,
                    'season_id' => $ep->season_id ? (int) $ep->season_id : null,
                    'starts' => (int) ($s->starts ?? 0),
                    'completions' => (int) ($s->completions ?? 0),
                    'watch_hours' => round(((int) ($s->watch_seconds ?? 0)) / 3600, 2),
                    'cohort_viewers' => $cohortViewers,
                    'cohort_retention_pct' => $cohortSize > 0 ? round(($cohortViewers / $cohortSize) * 100, 2) : null,
                ];
            })->all(),
        ];
    }

    public function revenueIntelligence(string $from, string $to, string $granularity = 'daily'): array
    {
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        $dateExpr = match ($granularity) {
            'monthly' => "DATE_FORMAT(CONVERT_TZ(fulfilled_at, '+00:00', '+06:00'), '%Y-%m')",
            'weekly' => "DATE_FORMAT(CONVERT_TZ(fulfilled_at, '+00:00', '+06:00'), '%x-W%v')",
            default => "DATE(CONVERT_TZ(fulfilled_at, '+00:00', '+06:00'))",
        };

        $series = DB::table('verified_payments')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
            ->selectRaw("{$dateExpr} as bucket, purchase_type, currency, COUNT(*) as tx_count, COALESCE(SUM(amount_minor), 0) as gross_minor")
            ->groupBy('bucket', 'purchase_type', 'currency')
            ->orderBy('bucket')
            ->get();

        $refundTotalMinor = (int) DB::table('refund_requests')
            ->where('status', 'succeeded')
            ->whereBetween('updated_at', [$startUtc, $endUtc])
            ->sum('amount_minor');

        $byPlan = DB::table('verified_payments as vp')
            ->leftJoin('plans as p', 'p.id', '=', 'vp.purchase_id')
            ->where('vp.purchase_type', 'subscription')
            ->whereNotNull('vp.fulfilled_at')
            ->whereBetween('vp.fulfilled_at', [$startUtc, $endUtc])
            ->selectRaw('vp.purchase_id as plan_id, COALESCE(p.name, CONCAT("Plan #", vp.purchase_id)) as plan_name, COUNT(*) as purchases, COALESCE(SUM(vp.amount_minor), 0) as gross_minor')
            ->groupBy('vp.purchase_id', 'p.name')
            ->orderByDesc('gross_minor')
            ->get();

        $paymentStatusBreakdown = DB::table('verified_payments')
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->selectRaw("gateway, CASE WHEN fulfilled_at IS NOT NULL THEN 'fulfilled' ELSE 'unfulfilled' END as state, COUNT(*) as total, COALESCE(SUM(amount_minor), 0) as amount_minor")
            ->groupBy('gateway', 'state')
            ->get();

        $apArAging = DB::table('finance_ap_ar_documents')
            ->whereIn('status', ['pending_approval', 'approved'])
            ->selectRaw('doc_type, currency, COUNT(*) as doc_count, COALESCE(SUM(total_minor - settled_minor), 0) as open_minor')
            ->groupBy('doc_type', 'currency')
            ->get();

        $gatewayFeesMinor = (int) DB::table('finance_settlement_batches')
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->sum('total_fee_minor');

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka', 'granularity' => $granularity],
            'series' => $series,
            'refund_total_minor' => $refundTotalMinor,
            'gateway_fees_minor' => $gatewayFeesMinor,
            'by_plan' => $byPlan,
            'payment_status_breakdown' => $paymentStatusBreakdown,
            'ap_ar_aging' => $apArAging,
        ];
    }

    public function contentProfitability(string $period): array
    {
        $royalties = DB::table('royalty_statements as s')
            ->join('royalty_rules as r', 'r.id', '=', 's.rule_id')
            ->where('s.period', $period)
            ->whereIn('s.status', ['approved', 'settled'])
            ->selectRaw('r.content_type, r.content_id, COALESCE(SUM(s.eligible_revenue_minor), 0) as revenue_minor, COALESCE(SUM(s.net_payable_minor), 0) as royalty_cost_minor')
            ->groupBy('r.content_type', 'r.content_id')
            ->get()
            ->keyBy(fn (object $r): string => "{$r->content_type}:{$r->content_id}");

        $costs = DB::table('analytics_content_cost_allocations')
            ->where('period', $period)
            ->selectRaw('content_type, content_id, COALESCE(SUM(amount_minor), 0) as allocated_cost_minor')
            ->groupBy('content_type', 'content_id')
            ->get()
            ->keyBy(fn (object $c): string => "{$c->content_type}:{$c->content_id}");

        $keys = $royalties->keys()->merge($costs->keys())->unique()->values();
        $rows = $keys->map(function (string $key) use ($royalties, $costs): array {
            [$type, $id] = explode(':', $key, 2);
            $rev = (int) ($royalties->get($key)->revenue_minor ?? 0);
            $roy = (int) ($royalties->get($key)->royalty_cost_minor ?? 0);
            $alloc = (int) ($costs->get($key)->allocated_cost_minor ?? 0);
            $totalCost = $roy + $alloc;

            return [
                'content_type' => $type ?: null,
                'content_id' => $id ? (int) $id : null,
                'revenue_minor' => $rev,
                'royalty_cost_minor' => $roy,
                'allocated_cost_minor' => $alloc,
                'total_cost_minor' => $totalCost,
                'contribution_profit_minor' => $rev - $totalCost,
                'roi_pct' => $totalCost > 0 ? round((($rev - $totalCost) / $totalCost) * 100, 2) : null,
                'cost_completeness' => $alloc > 0 || $roy > 0 ? 'recorded' : 'incomplete_costs',
            ];
        })->all();

        return [
            'period' => $period,
            'attribution_policies' => $this->repository->listAttributionPolicies(),
            'items' => $rows,
        ];
    }

    public function storeContentCost(User $actor, array $data): void
    {
        $this->repository->insertContentCostAllocation([
            'id' => (string) Str::uuid7(),
            'period' => $data['period'],
            'content_type' => $data['content_type'],
            'content_id' => (int) $data['content_id'],
            'cost_category' => $data['cost_category'],
            'amount_minor' => (int) $data['amount_minor'],
            'currency' => strtoupper((string) ($data['currency'] ?? 'BDT')),
            'source_ref' => $data['source_ref'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->getKey(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->audit->record($actor, 'analytics.content_cost.recorded', 'analytics_content_cost_allocation', (string) $data['content_id'], null, $data);
    }

    public function attributionPolicies(): Collection
    {
        return $this->repository->listAttributionPolicies();
    }

    public function saveAttributionPolicy(User $actor, string $policyKey, array $data): object
    {
        $policy = $this->repository->upsertAttributionPolicy($policyKey, [
            'id' => (string) Str::uuid7(),
            'policy_key' => $policyKey,
            'method' => $data['method'],
            'is_active' => (bool) $data['is_active'],
            'config' => isset($data['config']) ? json_encode($data['config']) : null,
            'version' => 1,
            'updated_by' => $actor->getKey(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->audit->record($actor, 'analytics.attribution_policy.saved', 'analytics_attribution_policy', $policyKey, null, $data);

        return $policy;
    }

    public function subscriptionIntelligence(string $from, string $to): array
    {
        $now = now('UTC');
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        $byStatus = DB::table('subscriptions')
            ->whereNull('deleted_at')
            ->selectRaw("status, SUM(CASE WHEN payment_id LIKE 'governed:%' THEN 1 ELSE 0 END) as governed_count, SUM(CASE WHEN is_trial = 1 THEN 1 ELSE 0 END) as trial_count, SUM(CASE WHEN (payment_id IS NULL OR payment_id NOT LIKE 'governed:%') AND (is_trial = 0 OR is_trial IS NULL) THEN 1 ELSE 0 END) as paid_count")
            ->groupBy('status')
            ->get();

        $planDistribution = DB::table('subscriptions as s')
            ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->where(fn ($q) => $q->whereNull('s.end_date')->orWhere('s.end_date', '>', $now))
            ->selectRaw('s.plan_id, COALESCE(p.name, s.name, CONCAT("Plan #", s.plan_id)) as plan_name, COUNT(*) as active_count')
            ->groupBy('s.plan_id', 'p.name', 's.name')
            ->orderByDesc('active_count')
            ->get();

        $couponRedemptions = Schema::hasTable('subscription_coupon_reservations')
            ? DB::table('subscription_coupon_reservations')
                ->whereBetween('created_at', [$startUtc, $endUtc])
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->get()
            : collect();

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'status_breakdown' => $byStatus,
            'plan_distribution' => $planDistribution,
            'coupon_redemptions' => $couponRedemptions,
        ];
    }

    public function audienceIntelligence(string $from, string $to): array
    {
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        $dailyActive = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw("DATE(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as metric_date, COUNT(DISTINCT viewer_key) as dau, COUNT(DISTINCT user_id) as authenticated_dau")
            ->groupBy('metric_date')
            ->orderBy('metric_date')
            ->get();

        $devices = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->whereNotNull('device_class')
            ->selectRaw('device_class, COUNT(DISTINCT viewer_key) as viewers')
            ->groupBy('device_class')
            ->orderByDesc('viewers')
            ->get();

        $geography = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->whereNotNull('country_code')
            ->selectRaw('country_code, division_name, COUNT(DISTINCT viewer_key) as viewers')
            ->groupBy('country_code', 'division_name')
            ->having('viewers', '>=', 1)
            ->orderByDesc('viewers')
            ->limit(50)
            ->get();

        $dhakaHeatmap = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw("DAYOFWEEK(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as weekday, HOUR(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as hour_of_day, COUNT(*) as events_count")
            ->groupBy('weekday', 'hour_of_day')
            ->get();

        $topSearches = DB::table('analytics_events')
            ->where('event_category', 'search')
            ->whereNotNull('search_query')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw('search_query, COUNT(*) as searches, SUM(CASE WHEN search_results_count = 0 THEN 1 ELSE 0 END) as zero_results')
            ->groupBy('search_query')
            ->orderByDesc('searches')
            ->limit(30)
            ->get();

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'daily_active' => $dailyActive,
            'devices' => $devices,
            'geography' => $geography,
            'dhaka_heatmap' => $dhakaHeatmap,
            'top_searches' => $topSearches,
        ];
    }

    public function streamingAndInfraIntelligence(int $hours = 24): array
    {
        $now = now('UTC');
        $since = $now->copy()->subHours($hours);

        $activeSessions = DB::table('playback_sessions')
            ->whereNull('ended_at')
            ->where('expires_at', '>', $now)
            ->selectRaw('content_type, COUNT(*) as sessions, COUNT(DISTINCT user_id) as viewers')
            ->groupBy('content_type')
            ->get();

        $qoeErrors = DB::table('playback_diagnostic_events')
            ->where('created_at', '>=', $since)
            ->selectRaw('event_code, COUNT(*) as total')
            ->groupBy('event_code')
            ->orderByDesc('total')
            ->get();

        $mediaJobs = DB::table('media_processing_jobs')
            ->where('created_at', '>=', $since)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();

        $infra = [
            'failed_jobs' => DB::table('failed_jobs')->count(),
            'open_incidents' => Schema::hasTable('operations_incidents') ? DB::table('operations_incidents')->whereIn('status', ['open', 'acknowledged'])->count() : 0,
            'open_alerts' => DB::table('analytics_alert_events')->where('status', 'open')->count(),
            'last_rollup' => DB::table('analytics_aggregation_runs')->orderByDesc('started_at')->first(),
        ];

        return [
            'window_hours' => $hours,
            'active_sessions' => $activeSessions,
            'qoe_events' => $qoeErrors,
            'media_jobs' => $mediaJobs,
            'infrastructure' => $infra,
        ];
    }

    public function commercialAndAdvertisingIntelligence(string $from, string $to): array
    {
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        $adCampaigns = DB::table('ad_display_campaigns')
            ->select('id', 'name', 'format', 'budget_minor', 'daily_budget_minor', 'currency', 'status')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        $adEvents = DB::table('ad_delivery_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw('consent_verified, event_type, COUNT(*) as total')
            ->groupBy('consent_verified', 'event_type')
            ->get();

        $expiringContracts = DB::table('content_rights_contracts')
            ->whereNotNull('ends_at')
            ->where('ends_at', '>=', now('UTC'))
            ->where('ends_at', '<=', now('UTC')->addDays(60))
            ->orderBy('ends_at')
            ->limit(25)
            ->get(['id', 'content_type', 'content_id', 'starts_at', 'ends_at', 'status']);

        $royaltySummary = DB::table('royalty_statements')
            ->selectRaw('status, currency, COUNT(*) as statements, COALESCE(SUM(net_payable_minor), 0) as total_minor')
            ->groupBy('status', 'currency')
            ->get();

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'ad_campaigns' => $adCampaigns,
            'ad_events' => $adEvents,
            'expiring_contracts' => $expiringContracts,
            'royalty_summary' => $royaltySummary,
        ];
    }

    public function listDashboards(User $actor): Collection
    {
        $deptIds = Schema::hasTable('admin_department_staff')
            ? DB::table('admin_department_staff')->where('user_id', $actor->getKey())->pluck('department_id')->all()
            : [];

        return $this->repository->listDashboardViews((int) $actor->getKey(), $deptIds);
    }

    public function storeDashboard(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertDashboardView([
            'id' => $id,
            'name' => trim($data['name']),
            'scope' => $data['scope'] ?? 'personal',
            'department_id' => $data['department_id'] ?? null,
            'owner_id' => $actor->getKey(),
            'widgets' => json_encode($data['widgets']),
            'filters' => isset($data['filters']) ? json_encode($data['filters']) : null,
            'is_default' => (bool) ($data['is_default'] ?? false),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->repository->findDashboardView($id);
    }

    public function deleteDashboard(User $actor, string $id): void
    {
        $deleted = $this->repository->deleteDashboardView($id, (int) $actor->getKey());
        abort_unless($deleted > 0, 404, 'Custom dashboard not found or not owned by you.');
    }

    public function alertsOverview(?string $status = null): array
    {
        return [
            'rules' => $this->repository->listAlertRules(),
            'events' => $this->repository->listAlertEvents($status, 100),
        ];
    }

    public function storeAlertRule(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertAlertRule([
            'id' => $id,
            'name' => trim($data['name']),
            'metric_key' => trim($data['metric_key']),
            'operator' => $data['operator'] ?? 'gte',
            'warning_threshold' => (int) $data['warning_threshold'],
            'critical_threshold' => (int) $data['critical_threshold'],
            'window_minutes' => (int) ($data['window_minutes'] ?? 60),
            'min_sample_size' => (int) ($data['min_sample_size'] ?? 10),
            'cooldown_minutes' => (int) ($data['cooldown_minutes'] ?? 60),
            'department_id' => $data['department_id'] ?? null,
            'severity' => $data['severity'] ?? 'warning',
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'analytics.alert_rule.created', 'analytics_alert_rule', $id, null, $data);

        return DB::table('analytics_alert_rules')->where('id', $id)->first();
    }

    public function decideAlertEvent(User $actor, string $eventId, string $action): object
    {
        return DB::transaction(function () use ($actor, $eventId, $action): object {
            $event = $this->repository->findAlertEvent($eventId, true);
            abort_unless((bool) $event, 404, 'Alert event not found.');
            $now = now('UTC');
            $updates = $action === 'acknowledge'
                ? ['status' => 'acknowledged', 'acknowledged_by' => $actor->getKey(), 'acknowledged_at' => $now, 'updated_at' => $now]
                : ['status' => 'resolved', 'resolved_by' => $actor->getKey(), 'resolved_at' => $now, 'updated_at' => $now];

            $this->repository->updateAlertEvent($eventId, $updates);
            $this->audit->record($actor, 'analytics.alert.'.$action, 'analytics_alert_event', $eventId, ['status' => $event->status], ['status' => $updates['status']]);

            return $this->repository->findAlertEvent($eventId);
        }, 3);
    }
}
