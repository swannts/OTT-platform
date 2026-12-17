<?php

namespace App\Services\Analytics;

use App\Contracts\Repositories\EnterpriseAnalyticsRepositoryInterface;
use App\Contracts\Services\EnterpriseAnalyticsHubServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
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
        $normalizedType = $contentType === 'tv_show' ? 'tvshow' : $contentType;
        $cacheKey = "analytics:hub:content:v3:{$from}:{$to}:".($normalizedType ?: 'all');

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($from, $to, $normalizedType): array {
            $typeFilter = fn ($q) => $normalizedType === 'tvshow'
                ? $q->whereIn('content_type', ['tvshow', 'tv_show'])
                : ($normalizedType ? $q->where('content_type', $normalizedType) : $q);

            $uniqueMap = DB::table('analytics_daily_viewer_uniques')
                ->whereBetween('metric_date', [$from, $to])
                ->tap($typeFilter)
                ->selectRaw('content_type, content_id, COUNT(DISTINCT viewer_key) as unique_viewers')
                ->groupBy('content_type', 'content_id')
                ->get()
                ->keyBy(fn (object $r): string => "{$r->content_type}:{$r->content_id}");

            $uniqueAnalysis = app(ViewerIdentityPolicy::class)->analyzeDistinctViewers('analytics_daily_viewer_uniques', $from, $to, $typeFilter);
            $windowUniqueViewers = $uniqueAnalysis['distinct_viewers'];

            $rawLeaderboard = DB::table('analytics_content_daily')
                ->whereBetween('metric_date', [$from, $to])
                ->tap($typeFilter)
                ->selectRaw('content_type, content_id, SUM(impressions) as impressions, SUM(detail_visits) as detail_visits, SUM(playback_requests) as playback_requests, SUM(playback_starts) as playback_starts, SUM(qualified_views) as qualified_views, SUM(total_watch_seconds) as total_watch_seconds, SUM(completions) as completions, SUM(early_abandonments) as early_abandonments, SUM(watchlist_adds) as watchlist_adds, SUM(favorites) as favorites, SUM(playback_errors) as playback_errors')
                ->groupBy('content_type', 'content_id')
                ->orderByDesc('qualified_views')
                ->limit(50)
                ->get();

            $metaMap = $this->resolveContentMetadata($rawLeaderboard->map(fn ($r) => [(string) $r->content_type, (string) $r->content_id])->all());

            $leaderboard = $rawLeaderboard->map(function (object $row) use ($uniqueMap, $metaMap): array {
                $starts = (int) $row->playback_starts;
                $impressions = (int) $row->impressions;
                $key = "{$row->content_type}:{$row->content_id}";
                $meta = $metaMap[$key] ?? ['title' => ucfirst((string) $row->content_type)." #{$row->content_id}", 'poster_url' => null];

                return [
                    'content_type' => $row->content_type,
                    'content_id' => (string) $row->content_id,
                    'title' => $meta['title'],
                    'poster_url' => $meta['poster_url'],
                    'impressions' => $impressions,
                    'detail_visits' => (int) $row->detail_visits,
                    'selection_rate_pct' => $impressions > 0 ? round(((int) $row->detail_visits / $impressions) * 100, 2) : null,
                    'playback_requests' => (int) $row->playback_requests,
                    'playback_starts' => $starts,
                    'qualified_views' => (int) $row->qualified_views,
                    'unique_viewers' => (int) ($uniqueMap->get($key)->unique_viewers ?? 0),
                    'watch_seconds' => (int) $row->total_watch_seconds,
                    'watch_hours' => round(((int) $row->total_watch_seconds) / 3600, 2),
                    'completion_rate_pct' => $starts > 0 ? round(((int) $row->completions / $starts) * 100, 2) : null,
                    'early_abandonments' => (int) $row->early_abandonments,
                    'watchlist_adds' => (int) $row->watchlist_adds,
                    'favorites' => (int) $row->favorites,
                    'playback_errors' => (int) $row->playback_errors,
                ];
            })->all();

            $dailyTrend = DB::table('analytics_content_daily')
                ->whereBetween('metric_date', [$from, $to])
                ->tap($typeFilter)
                ->selectRaw('metric_date, SUM(impressions) as impressions, SUM(playback_starts) as playback_starts, SUM(qualified_views) as qualified_views, SUM(total_watch_seconds) as total_watch_seconds, SUM(total_watch_seconds) as watch_seconds, SUM(completions) as completions')
                ->groupBy('metric_date')
                ->orderBy('metric_date')
                ->get()
                ->map(function (object $row): array {
                    $sec = (int) $row->total_watch_seconds;

                    return [
                        'metric_date' => $row->metric_date,
                        'impressions' => (int) $row->impressions,
                        'playback_starts' => (int) $row->playback_starts,
                        'qualified_views' => (int) $row->qualified_views,
                        'total_watch_seconds' => $sec,
                        'watch_seconds' => $sec,
                        'watch_hours' => round($sec / 3600, 2),
                        'completions' => (int) $row->completions,
                    ];
                })
                ->all();

            $windowDays = max(1, (int) Carbon::parse($from, 'Asia/Dhaka')->diffInDays(Carbon::parse($to, 'Asia/Dhaka')) + 1);
            $prevFrom = Carbon::parse($from, 'Asia/Dhaka')->subDays($windowDays)->toDateString();
            $prevTo = Carbon::parse($from, 'Asia/Dhaka')->subDay()->toDateString();
            $currTotals = DB::table('analytics_content_daily')
                ->whereBetween('metric_date', [$from, $to])
                ->tap($typeFilter)
                ->selectRaw('COALESCE(SUM(qualified_views), 0) as views, COALESCE(SUM(total_watch_seconds), 0) as sec')
                ->first();
            $prevTotals = DB::table('analytics_content_daily')
                ->whereBetween('metric_date', [$prevFrom, $prevTo])
                ->tap($typeFilter)
                ->selectRaw('COALESCE(SUM(qualified_views), 0) as views, COALESCE(SUM(total_watch_seconds), 0) as sec')
                ->first();
            $prevUnique = (int) DB::table('analytics_daily_viewer_uniques')
                ->whereBetween('metric_date', [$prevFrom, $prevTo])
                ->tap($typeFilter)
                ->distinct()
                ->count('viewer_key');
            $currViews = (int) ($currTotals->views ?? 0);
            $prevViews = (int) ($prevTotals->views ?? 0);

            $catalogCounts = [
                'published_movies' => Schema::hasTable('entertainments') ? DB::table('entertainments')->where('type', 'movie')->where('status', 1)->whereNull('deleted_at')->count() : 0,
                'published_series' => Schema::hasTable('entertainments') ? DB::table('entertainments')->whereIn('type', ['tvshow', 'tv_show'])->where('status', 1)->whereNull('deleted_at')->count() : 0,
                'published_episodes' => Schema::hasTable('episodes') ? DB::table('episodes')->where('status', 1)->whereNull('deleted_at')->count() : 0,
                'active_livetv_channels' => Schema::hasTable('live_tv_channel') ? DB::table('live_tv_channel')->where('status', 1)->whereNull('deleted_at')->count() : 0,
            ];

            $dhakaToday = now('Asia/Dhaka')->toDateString();
            $releaseCohorts = DB::table('entertainments as e')
                ->join('analytics_content_daily as d', function ($j): void {
                    $j->on('d.content_id', '=', 'e.id')
                        ->whereIn('d.content_type', ['movie', 'tvshow', 'tv_show'])
                        ->whereRaw("(d.content_type = e.type OR (d.content_type = 'tvshow' AND e.type = 'tv_show'))");
                })
                ->when($normalizedType === 'movie', fn ($q) => $q->where('e.type', 'movie'))
                ->when($normalizedType === 'tvshow', fn ($q) => $q->whereIn('e.type', ['tvshow', 'tv_show']))
                ->whereNotNull('e.release_date')
                ->whereNull('e.deleted_at')
                ->whereRaw('d.metric_date BETWEEN e.release_date AND DATE_ADD(e.release_date, INTERVAL 6 DAY)')
                ->selectRaw('e.id as content_id, e.type as content_type, e.name as title, e.release_date, DATEDIFF(?, e.release_date) + 1 as days_since_release, COALESCE(SUM(d.qualified_views), 0) as first_7d_qualified_views, COALESCE(SUM(d.total_watch_seconds), 0) as first_7d_watch_seconds, COALESCE(SUM(d.completions), 0) as first_7d_completions, COALESCE(SUM(d.playback_starts), 0) as first_7d_starts', [$dhakaToday])
                ->groupBy('e.id', 'e.type', 'e.name', 'e.release_date')
                ->orderByDesc('e.release_date')
                ->limit(15)
                ->get()
                ->map(fn (object $r): array => [
                    'content_type' => $r->content_type,
                    'content_id' => (string) $r->content_id,
                    'title' => $r->title,
                    'release_date' => $r->release_date,
                    'exposure_days' => min(7, max(1, (int) $r->days_since_release)),
                    'cohort_status' => ((int) $r->days_since_release) >= 7 ? 'complete_7d' : 'incomplete_under_7d',
                    'qualified_views' => (int) $r->first_7d_qualified_views,
                    'watch_hours' => round(((int) $r->first_7d_watch_seconds) / 3600, 2),
                    'completion_rate_pct' => (int) $r->first_7d_starts > 0 ? round(((int) $r->first_7d_completions / (int) $r->first_7d_starts) * 100, 2) : null,
                ])
                ->all();

            return [
                'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
                'window_unique_viewers' => $windowUniqueViewers,
                'window_unique_viewers_status' => $uniqueAnalysis['status'],
                'identity_continuity' => $uniqueAnalysis['identity_continuity'],
                'identity_boundary_cutoff_date' => $uniqueAnalysis['boundary_cutoff_date'],
                'previous_period' => [
                    'from' => $prevFrom,
                    'to' => $prevTo,
                    'qualified_views' => $prevViews,
                    'unique_viewers' => $prevUnique,
                    'watch_hours' => round(((int) ($prevTotals->sec ?? 0)) / 3600, 2),
                    'views_growth_pct' => $prevViews > 0 ? round((($currViews - $prevViews) / $prevViews) * 100, 2) : null,
                    'unique_viewers_growth_pct' => ($prevUnique > 0 && $windowUniqueViewers !== null) ? round((($windowUniqueViewers - $prevUnique) / $prevUnique) * 100, 2) : null,
                ],
                'catalog_counts' => $catalogCounts,
                'daily_trend' => $dailyTrend,
                'leaderboard' => $leaderboard,
                'release_cohorts' => $releaseCohorts,
            ];
        });
    }

    public function contentRetention(string $contentType, string $contentId, string $mediaVersion = 'v1', ?string $from = null, ?string $to = null): array
    {
        $availableVersions = DB::table('analytics_content_retention')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->distinct()
            ->pluck('media_version')
            ->values()
            ->all();

        $buckets = ($from !== null && $to !== null)
            ? DB::table('analytics_content_retention_daily')
                ->where('content_type', $contentType)
                ->where('content_id', $contentId)
                ->where('media_version', $mediaVersion)
                ->whereBetween('metric_date', [$from, $to])
                ->selectRaw('bucket_index, MIN(bucket_start_sec) as bucket_start_sec, MIN(bucket_end_sec) as bucket_end_sec, SUM(watch_seconds) as watch_seconds, SUM(replay_count) as replay_count, SUM(seek_forward_count) as seek_forward_count, SUM(seek_backward_count) as seek_backward_count, SUM(abandonment_count) as abandonment_count')
                ->groupBy('bucket_index')
                ->orderBy('bucket_index')
                ->get()
            : DB::table('analytics_content_retention')
                ->where('content_type', $contentType)
                ->where('content_id', $contentId)
                ->where('media_version', $mediaVersion)
                ->orderBy('bucket_index')
                ->get();

        $reachByBucket = [];
        if ($from !== null && $to !== null) {
            $reachByBucket = DB::table('analytics_retention_viewer_reach')
                ->where('content_type', $contentType)
                ->where('content_id', $contentId)
                ->where('media_version', $mediaVersion)
                ->whereBetween('metric_date', [$from, $to])
                ->selectRaw('bucket_index, COUNT(DISTINCT viewer_key) as viewers_reached')
                ->groupBy('bucket_index')
                ->pluck('viewers_reached', 'bucket_index')
                ->all();
        }

        $totalDistinctRetentionViewers = (int) DB::table('analytics_retention_viewer_reach')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->where('media_version', $mediaVersion)
            ->when($from && $to, fn ($q) => $q->whereBetween('metric_date', [$from, $to]))
            ->distinct()
            ->count('viewer_key');

        $totalContentViewers = (int) DB::table('analytics_daily_viewer_uniques')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->when($from && $to, fn ($q) => $q->whereBetween('metric_date', [$from, $to]))
            ->distinct()
            ->count('viewer_key');

        $mapped = $buckets->map(function (object $b) use ($reachByBucket, $from, $to): array {
            $reached = ($from !== null && $to !== null)
                ? (int) ($reachByBucket[$b->bucket_index] ?? 0)
                : (int) $b->viewers_reached;

            return [
                'bucket_index' => (int) $b->bucket_index,
                'bucket_start_sec' => (int) $b->bucket_start_sec,
                'bucket_end_sec' => (int) $b->bucket_end_sec,
                'viewers_reached' => $reached,
                'watch_seconds' => (int) $b->watch_seconds,
                'replay_count' => (int) $b->replay_count,
                'seek_forward_count' => (int) $b->seek_forward_count,
                'seek_backward_count' => (int) $b->seek_backward_count,
                'abandonment_count' => (int) $b->abandonment_count,
            ];
        })->all();

        $baseline = $totalDistinctRetentionViewers > 0
            ? $totalDistinctRetentionViewers
            : (int) (collect($mapped)->max('viewers_reached') ?? 0);

        foreach ($mapped as &$item) {
            $item['retention_pct'] = $baseline > 0 ? round(($item['viewers_reached'] / $baseline) * 100, 2) : null;
        }
        unset($item);

        $meta = $this->resolveContentMetadata([[$contentType, $contentId]])["{$contentType}:{$contentId}"] ?? null;

        return [
            'content_type' => $contentType,
            'content_id' => $contentId,
            'title' => $meta['title'] ?? ucfirst($contentType)." #{$contentId}",
            'poster_url' => $meta['poster_url'] ?? null,
            'media_version' => $mediaVersion,
            'available_versions' => $availableVersions !== [] ? $availableVersions : [$mediaVersion],
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'sample_size' => $baseline,
            'telemetry_coverage_pct' => $totalContentViewers > 0 ? min(100.0, round(($baseline / $totalContentViewers) * 100, 2)) : null,
            'starting_viewers' => $baseline,
            'buckets' => $mapped,
        ];
    }

    public function authorizedContentPreview(User $actor, string $contentType, string $contentId, int $positionSeconds = 0): array
    {
        $meta = $this->resolveContentMetadata([[$contentType, $contentId]])["{$contentType}:{$contentId}"] ?? null;
        if ($meta === null) {
            abort(404, 'Content item not found.');
        }

        $assetId = match ($contentType) {
            'movie', 'tvshow', 'trailer', 'clip' => DB::table('entertainments')->where('id', $contentId)->value('media_asset_id'),
            'episode' => DB::table('episodes')->where('id', $contentId)->value('media_asset_id'),
            'video' => DB::table('videos')->where('id', $contentId)->value('media_asset_id'),
            default => null,
        };

        $this->audit->record($actor, 'analytics.retention.preview_opened', $contentType, (string) $contentId, null, [
            'position_seconds' => $positionSeconds,
            'media_asset_id' => $assetId,
        ]);

        return [
            'content_type' => $contentType,
            'content_id' => $contentId,
            'title' => $meta['title'],
            'position_seconds' => max(0, $positionSeconds),
            'media_asset_id' => $assetId,
            'preview_available' => $assetId !== null,
            'admin_media_endpoint' => $assetId !== null ? "/api/admin/media/assets/{$assetId}" : null,
        ];
    }

    public function searchContentCatalog(?string $query = null, ?string $contentType = null, int $limit = 25): array
    {
        $q = trim((string) $query);
        $items = [];
        $types = $contentType ? [$contentType] : ['movie', 'tvshow', 'episode', 'video', 'livetv'];

        foreach ($types as $type) {
            if (in_array($type, ['movie', 'tvshow'], true)) {
                $rows = DB::table('entertainments')
                    ->where('type', $type)
                    ->whereNull('deleted_at')
                    ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('id', (int) $q)))
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get(['id', 'name', 'poster_url', 'type']);
                foreach ($rows as $r) {
                    $items[] = ['content_type' => $type, 'content_id' => (string) $r->id, 'title' => $r->name, 'poster_url' => $r->poster_url];
                }
            } elseif ($type === 'episode') {
                $rows = DB::table('episodes')
                    ->whereNull('deleted_at')
                    ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('id', $q)))
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get(['id', 'name', 'poster_url']);
                foreach ($rows as $r) {
                    $items[] = ['content_type' => 'episode', 'content_id' => (string) $r->id, 'title' => $r->name, 'poster_url' => $r->poster_url];
                }
            } elseif ($type === 'video') {
                $rows = DB::table('videos')
                    ->whereNull('deleted_at')
                    ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('id', (int) $q)))
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get(['id', 'name', 'poster_url']);
                foreach ($rows as $r) {
                    $items[] = ['content_type' => 'video', 'content_id' => (string) $r->id, 'title' => $r->name, 'poster_url' => $r->poster_url];
                }
            } elseif ($type === 'livetv') {
                $rows = DB::table('live_tv_channel')
                    ->whereNull('deleted_at')
                    ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('id', $q)))
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get(['id', 'name', 'poster_url']);
                foreach ($rows as $r) {
                    $items[] = ['content_type' => 'livetv', 'content_id' => (string) $r->id, 'title' => $r->name, 'poster_url' => $r->poster_url];
                }
            }
        }

        return array_slice($items, 0, $limit);
    }

    /**
     * @param list<array{0: string, 1: int}> $pairs
     * @return array<string, array{title: string, poster_url: ?string}>
     */
    private function resolveContentMetadata(array $pairs): array
    {
        $byType = [];
        foreach ($pairs as [$type, $id]) {
            $byType[$type][] = $id;
        }
        $map = [];

        $entIds = array_values(array_unique(array_merge($byType['movie'] ?? [], $byType['tvshow'] ?? [], $byType['trailer'] ?? [], $byType['clip'] ?? [])));
        if ($entIds !== []) {
            foreach (DB::table('entertainments')->whereIn('id', $entIds)->get(['id', 'name', 'poster_url']) as $r) {
                foreach (['movie', 'tvshow', 'trailer', 'clip'] as $t) {
                    $map["{$t}:{$r->id}"] = ['title' => (string) $r->name, 'poster_url' => $r->poster_url];
                }
            }
        }
        if (! empty($byType['episode'])) {
            foreach (DB::table('episodes')->whereIn('id', array_unique($byType['episode']))->get(['id', 'name', 'poster_url']) as $r) {
                $map["episode:{$r->id}"] = ['title' => (string) $r->name, 'poster_url' => $r->poster_url];
            }
        }
        if (! empty($byType['video'])) {
            foreach (DB::table('videos')->whereIn('id', array_unique($byType['video']))->get(['id', 'name', 'poster_url']) as $r) {
                $map["video:{$r->id}"] = ['title' => (string) $r->name, 'poster_url' => $r->poster_url];
            }
        }
        if (! empty($byType['livetv'])) {
            foreach (DB::table('live_tv_channel')->whereIn('id', array_unique($byType['livetv']))->get(['id', 'name', 'poster_url']) as $r) {
                $map["livetv:{$r->id}"] = ['title' => (string) $r->name, 'poster_url' => $r->poster_url];
            }
        }

        return $map;
    }

    public function seriesProgression(string $entertainmentId, ?string $from = null, ?string $to = null): array
    {
        $fromUtc = $from !== null && $to !== null
            ? Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString()
            : null;
        $toUtc = $from !== null && $to !== null
            ? Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString()
            : null;
        $episodes = DB::table('episodes')
            ->leftJoin('seasons as series_seasons', 'series_seasons.id', '=', 'episodes.season_id')
            ->where('episodes.entertainment_id', $entertainmentId)
            ->whereNull('episodes.deleted_at')
            ->orderByRaw('COALESCE(CAST(series_seasons.season_index AS UNSIGNED), 0)')
            ->orderByRaw('COALESCE(CAST(episodes.episode_number AS UNSIGNED), 0)')
            ->orderBy('episodes.id')
            ->get(['episodes.id', 'episodes.name', 'episodes.season_id', 'episodes.episode_number']);

        if ($episodes->isEmpty()) {
            return ['entertainment_id' => $entertainmentId, 'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'], 'episodes' => []];
        }

        $epIds = $episodes->pluck('id')->map(fn ($v) => (string) $v)->all();
        $firstEpisodeId = (string) $episodes->first()->id;
        $cohortStarts = DB::table('analytics_events')
            ->where('content_type', 'episode')
            ->where('content_id', $firstEpisodeId)
            ->where('event_type', 'playback_started')
            ->when($fromUtc !== null && $toUtc !== null, fn ($q) => $q->whereBetween('occurred_at', [$fromUtc, $toUtc]))
            ->selectRaw('viewer_key, MIN(occurred_at) as baseline_started_at')
            ->groupBy('viewer_key');
        $cohortSize = (int) DB::query()->fromSub(clone $cohortStarts, 'series_cohort')->count();

        $stats = DB::table('analytics_content_daily')
            ->where('content_type', 'episode')
            ->whereIn('content_id', $epIds)
            ->when($from !== null && $to !== null, fn ($q) => $q->whereBetween('metric_date', [$from, $to]))
            ->selectRaw('content_id, SUM(playback_starts) as starts, SUM(completions) as completions, SUM(total_watch_seconds) as watch_seconds')
            ->groupBy('content_id')
            ->get()
            ->keyBy('content_id');

        $retainedCounts = $cohortSize > 0
            ? DB::table('analytics_events as episode_events')
                ->joinSub($cohortStarts, 'series_cohort', function ($join): void {
                    $join->on('episode_events.viewer_key', '=', 'series_cohort.viewer_key')
                        ->whereColumn('episode_events.occurred_at', '>=', 'series_cohort.baseline_started_at');
                })
                ->where('episode_events.content_type', 'episode')
                ->where('episode_events.event_type', 'playback_started')
                ->whereIn('episode_events.content_id', $epIds)
                ->when($fromUtc !== null && $toUtc !== null, fn ($q) => $q->whereBetween('episode_events.occurred_at', [$fromUtc, $toUtc]))
                ->selectRaw('episode_events.content_id, COUNT(DISTINCT episode_events.viewer_key) as retained_viewers')
                ->groupBy('episode_events.content_id')
                ->pluck('retained_viewers', 'content_id')
                ->map(fn ($count): int => (int) $count)
                ->all()
            : [];

        return [
            'entertainment_id' => $entertainmentId,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'cohort_baseline_episode_id' => $firstEpisodeId,
            'cohort_size' => $cohortSize,
            'episodes' => $episodes->map(function (object $ep) use ($stats, $retainedCounts, $cohortSize): array {
                $epId = (string) $ep->id;
                $s = $stats->get($epId);
                $cohortViewers = (int) ($retainedCounts[$epId] ?? 0);

                return [
                    'episode_id' => $epId,
                    'episode_number' => $ep->episode_number,
                    'name' => $ep->name,
                    'season_id' => $ep->season_id ? (string) $ep->season_id : null,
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

        $refundsByCurrency = DB::table('refund_requests')
            ->where('status', 'succeeded')
            ->whereBetween('executed_at', [$startUtc, $endUtc])
            ->selectRaw('currency, COUNT(*) as refund_count, COALESCE(SUM(amount_minor), 0) as refund_minor')
            ->groupBy('currency')
            ->get()
            ->keyBy('currency');
        $refundTotalMinor = (int) ($refundsByCurrency->get('BDT')->refund_minor ?? 0);

        $windowDays = max(1, (int) Carbon::parse($from, 'Asia/Dhaka')->diffInDays(Carbon::parse($to, 'Asia/Dhaka')) + 1);
        $prevFromUtc = Carbon::parse($from, 'Asia/Dhaka')->subDays($windowDays)->startOfDay()->utc()->toDateTimeString();
        $prevToUtc = Carbon::parse($from, 'Asia/Dhaka')->subDay()->endOfDay()->utc()->toDateTimeString();

        $currGrossMinor = (int) $series->where('currency', 'BDT')->sum('gross_minor');
        $prevGrossMinor = (int) DB::table('verified_payments')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$prevFromUtc, $prevToUtc])
            ->where('currency', 'BDT')
            ->sum('amount_minor');
        $prevRefundMinor = (int) DB::table('refund_requests')
            ->where('status', 'succeeded')
            ->whereBetween('executed_at', [$prevFromUtc, $prevToUtc])
            ->where('currency', 'BDT')
            ->sum('amount_minor');
        $currNetMinor = $currGrossMinor - $refundTotalMinor;
        $prevNetMinor = $prevGrossMinor - $prevRefundMinor;
        $growthPct = $prevNetMinor > 0 ? round((($currNetMinor - $prevNetMinor) / $prevNetMinor) * 100, 2) : null;
        $grossGrowthPct = $prevGrossMinor > 0 ? round((($currGrossMinor - $prevGrossMinor) / $prevGrossMinor) * 100, 2) : null;

        $byPlan = DB::table('verified_payments as vp')
            ->leftJoin('plan as p', 'p.id', '=', 'vp.purchase_id')
            ->where('vp.purchase_type', 'subscription')
            ->whereNotNull('vp.fulfilled_at')
            ->whereBetween('vp.fulfilled_at', [$startUtc, $endUtc])
            ->selectRaw('vp.purchase_id as plan_id, COALESCE(p.name, CONCAT("Plan #", vp.purchase_id)) as plan_name, vp.currency, COUNT(*) as purchases, COALESCE(SUM(vp.amount_minor), 0) as gross_minor')
            ->groupBy('vp.purchase_id', 'p.name', 'vp.currency')
            ->orderByDesc('gross_minor')
            ->get();

        $paymentStatusBreakdown = DB::table('verified_payments')
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->selectRaw("gateway, currency, CASE WHEN fulfilled_at IS NOT NULL THEN 'fulfilled' ELSE 'unfulfilled' END as state, COUNT(*) as total, COALESCE(SUM(amount_minor), 0) as amount_minor")
            ->groupBy('gateway', 'currency', 'state')
            ->get();

        $apArAging = DB::table('finance_ap_ar_documents')
            ->whereIn('status', ['pending_approval', 'approved'])
            ->selectRaw('doc_type, currency, COUNT(*) as doc_count, (COALESCE(SUM(total_minor), 0) - COALESCE(SUM(settled_minor), 0)) as open_minor')
            ->groupBy('doc_type', 'currency')
            ->get();

        $settlement = DB::table('finance_settlement_lines as line')
            ->join('finance_settlement_batches as batch', 'batch.id', '=', 'line.batch_id')
            ->where('batch.status', 'posted')
            ->whereNotNull('line.settled_at')
            ->whereBetween('line.settled_at', [$startUtc, $endUtc])
            ->where('line.currency', 'BDT')
            ->where('line.match_status', 'matched')
            ->selectRaw('COALESCE(SUM(line.gross_minor), 0) as gross_minor, COALESCE(SUM(line.net_minor), 0) as net_minor, COALESCE(SUM(line.gateway_fee_minor), 0) as fee_minor')
            ->first();
        $settlementsByCurrency = DB::table('finance_settlement_lines as line')
            ->join('finance_settlement_batches as batch', 'batch.id', '=', 'line.batch_id')
            ->where('batch.status', 'posted')
            ->whereNotNull('line.settled_at')
            ->whereBetween('line.settled_at', [$startUtc, $endUtc])
            ->where('line.match_status', 'matched')
            ->selectRaw('line.currency, COUNT(*) as line_count, COALESCE(SUM(line.gross_minor), 0) as gross_minor, COALESCE(SUM(line.net_minor), 0) as net_minor, COALESCE(SUM(line.gateway_fee_minor), 0) as fee_minor')
            ->groupBy('line.currency')
            ->get();
        $gatewayFeesMinor = (int) ($settlement->fee_minor ?? 0);

        $collectedByCurrency = $series->groupBy('currency')->map(function ($payments, string $currency) use ($refundsByCurrency): array {
            $gross = (int) $payments->sum('gross_minor');
            $refund = (int) ($refundsByCurrency->get($currency)->refund_minor ?? 0);

            return [
                'currency' => $currency,
                'transaction_count' => (int) $payments->sum('tx_count'),
                'gross_minor' => $gross,
                'refund_minor' => $refund,
                'net_collected_minor' => $gross - $refund,
            ];
        })->values();
        // Refunds can occur in a window with no new collections. Keep those
        // currencies visible and preserve negative net cash for that period.
        foreach ($refundsByCurrency as $currency => $refund) {
            if (! $collectedByCurrency->contains(fn (array $row): bool => $row['currency'] === $currency)) {
                $collectedByCurrency->push([
                    'currency' => $currency,
                    'transaction_count' => 0,
                    'gross_minor' => 0,
                    'refund_minor' => (int) $refund->refund_minor,
                    'net_collected_minor' => -((int) $refund->refund_minor),
                ]);
            }
        }

        $refundSeries = DB::table('refund_requests')
            ->where('status', 'succeeded')
            ->whereBetween('executed_at', [$startUtc, $endUtc])
            ->where('currency', 'BDT')
            ->selectRaw("DATE_FORMAT(CONVERT_TZ(executed_at, '+00:00', '+06:00'), " . match ($granularity) {
                'monthly' => "'%Y-%m'",
                'weekly' => "'%x-W%v'",
                default => "'%Y-%m-%d'",
            } . ') as bucket, COUNT(*) as refund_count, COALESCE(SUM(amount_minor), 0) as refund_minor')
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get();

        $settlementDateExpr = match ($granularity) {
            'monthly' => "DATE_FORMAT(CONVERT_TZ(line.settled_at, '+00:00', '+06:00'), '%Y-%m')",
            'weekly' => "DATE_FORMAT(CONVERT_TZ(line.settled_at, '+00:00', '+06:00'), '%x-W%v')",
            default => "DATE(CONVERT_TZ(line.settled_at, '+00:00', '+06:00'))",
        };
        $settlementSeries = DB::table('finance_settlement_lines as line')
            ->join('finance_settlement_batches as batch', 'batch.id', '=', 'line.batch_id')
            ->where('batch.status', 'posted')
            ->whereNotNull('line.settled_at')
            ->whereBetween('line.settled_at', [$startUtc, $endUtc])
            ->where('line.currency', 'BDT')
            ->where('line.match_status', 'matched')
            ->selectRaw("{$settlementDateExpr} as bucket, COALESCE(SUM(line.gross_minor), 0) as gross_minor, COALESCE(SUM(line.net_minor), 0) as net_minor, COALESCE(SUM(line.gateway_fee_minor), 0) as fee_minor")
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get();

        $expenseByCategory = Schema::hasTable('finance_expense_claims')
            ? DB::table('finance_expense_claims')
                ->where('status', 'approved')
                ->whereBetween('incurred_on', [$from, $to])
                ->where('currency', 'BDT')
                ->selectRaw("category, CASE WHEN paid_at IS NOT NULL THEN 'paid' ELSE 'approved_unpaid' END as status, COUNT(*) as claim_count, COALESCE(SUM(amount_minor), 0) as amount_minor")
                ->groupBy('category', 'status')
                ->orderByDesc('amount_minor')
                ->get()
            : collect();

        $paidExpensesMinor = (int) $expenseByCategory->where('status', 'paid')->sum('amount_minor');
        $approvedUnpaidExpensesMinor = (int) $expenseByCategory->where('status', 'approved_unpaid')->sum('amount_minor');

        $recognizedMinor = null;
        $recognizedStatus = 'recognition_policy_not_configured';
        if (Schema::hasTable('finance_gl_entries')) {
            $glQuery = DB::table('finance_gl_entries')
                ->whereBetween('entry_date', [$from, $to])
                ->where('currency', 'BDT')
                ->whereIn('account_code', ['4000', '4100', '4200']);
            if ((clone $glQuery)->exists()) {
                $recognizedMinor = (int) $glQuery->selectRaw('(COALESCE(SUM(credit_minor), 0) - COALESCE(SUM(debit_minor), 0)) as rec_minor')->value('rec_minor');
                $recognizedStatus = 'gl_posted';
            }
        }

        $adPaidRevenueMinor = Schema::hasTable('ad_invoices')
            ? (int) DB::table('ad_invoices')
                ->where('currency', 'BDT')
                ->where('status', 'paid')
                ->whereBetween('billing_period_end', [$from, $to])
                ->sum('amount_minor')
            : 0;

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka', 'granularity' => $granularity],
            'previous_period' => [
                'gross_minor' => $prevGrossMinor,
                'refund_minor' => $prevRefundMinor,
                'net_minor' => $prevNetMinor,
                'growth_pct' => $growthPct,
                'net_growth_pct' => $growthPct,
                'gross_growth_pct' => $grossGrowthPct,
            ],
            'series' => $series,
            'refund_series' => $refundSeries,
            'settlement_series' => $settlementSeries,
            'expense_by_category' => $expenseByCategory,
            'paid_expenses_minor' => $paidExpensesMinor,
            'approved_unpaid_expenses_minor' => $approvedUnpaidExpensesMinor,
            'ad_paid_revenue_minor' => $adPaidRevenueMinor,
            'refund_total_minor' => $refundTotalMinor,
            'refunds_by_currency' => $refundsByCurrency->values(),
            'collected_by_currency' => $collectedByCurrency,
            'settlements_by_currency' => $settlementsByCurrency,
            'gateway_fees_minor' => $gatewayFeesMinor,
            'settled_gross_minor' => (int) ($settlement->gross_minor ?? 0),
            'settled_net_minor' => (int) ($settlement->net_minor ?? 0),
            'recognized_revenue_minor' => $recognizedMinor,
            'recognized_revenue_status' => $recognizedStatus,
            'by_plan' => $byPlan,
            'payment_status_breakdown' => $paymentStatusBreakdown,
            'ap_ar_aging' => $apArAging,
        ];
    }

    public function contentProfitability(string $period): array
    {
        $periodStartDhaka = Carbon::createFromFormat('Y-m', $period, 'Asia/Dhaka')->startOfMonth();
        $periodEndDhaka = $periodStartDhaka->copy()->endOfMonth();
        $startUtc = $periodStartDhaka->copy()->utc()->toDateTimeString();
        $endUtc = $periodEndDhaka->copy()->utc()->toDateTimeString();

        // 1. Direct PPV / content revenue from authoritative verified_payments minus refunds executed in this period (BDT)
        $directPayments = DB::table('verified_payments as vp')
            ->leftJoin('pay_per_views as ppv', function ($j): void {
                $j->on('ppv.id', '=', 'vp.fulfillment_id')
                    ->whereIn('vp.fulfillment_type', ['pay_per_view', 'ppv_entitlement']);
            })
            ->whereNotNull('vp.fulfilled_at')
            ->whereBetween('vp.fulfilled_at', [$startUtc, $endUtc])
            ->where('vp.currency', 'BDT')
            ->where(function ($q): void {
                $q->whereIn('vp.purchase_type', ['ppv', 'pay_per_view', 'movie', 'episode', 'video'])
                    ->orWhereIn('vp.fulfillment_type', ['ppv_entitlement', 'pay_per_view']);
            })
            ->selectRaw('COALESCE(vp.content_type, ppv.type, vp.purchase_type) as resolved_type, COALESCE(ppv.movie_id, vp.purchase_id) as resolved_id, COALESCE(SUM(vp.amount_minor), 0) as gross_minor')
            ->groupBy('resolved_type', 'resolved_id')
            ->get();

        $directRefunds = DB::table('refund_requests as rr')
            ->join('verified_payments as vp', 'vp.id', '=', 'rr.verified_payment_id')
            ->leftJoin('pay_per_views as ppv', function ($j): void {
                $j->on('ppv.id', '=', 'vp.fulfillment_id')
                    ->whereIn('vp.fulfillment_type', ['pay_per_view', 'ppv_entitlement']);
            })
            ->where('rr.status', 'succeeded')
            ->whereBetween('rr.executed_at', [$startUtc, $endUtc])
            ->where('vp.currency', 'BDT')
            ->where(function ($q): void {
                $q->whereIn('vp.purchase_type', ['ppv', 'pay_per_view', 'movie', 'episode', 'video'])
                    ->orWhereIn('vp.fulfillment_type', ['ppv_entitlement', 'pay_per_view']);
            })
            ->selectRaw('COALESCE(vp.content_type, ppv.type, vp.purchase_type) as resolved_type, COALESCE(ppv.movie_id, vp.purchase_id) as resolved_id, COALESCE(SUM(rr.amount_minor), 0) as refunded_minor')
            ->groupBy('resolved_type', 'resolved_id')
            ->get();

        $directMap = [];
        foreach ($directPayments as $dp) {
            $cType = in_array((string) $dp->resolved_type, ['ppv', 'pay_per_view'], true) ? 'movie' : (string) $dp->resolved_type;
            $key = "{$cType}:{$dp->resolved_id}";
            $directMap[$key] = ($directMap[$key] ?? 0) + (int) $dp->gross_minor;
        }
        foreach ($directRefunds as $dr) {
            $cType = in_array((string) $dr->resolved_type, ['ppv', 'pay_per_view'], true) ? 'movie' : (string) $dr->resolved_type;
            $key = "{$cType}:{$dr->resolved_id}";
            $directMap[$key] = ($directMap[$key] ?? 0) - (int) $dr->refunded_minor;
        }

        // 2. Subscription & Advertising revenue pools + active approved attribution policy (with pool caps)
        $subGross = (int) DB::table('verified_payments')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
            ->where('currency', 'BDT')
            ->where('purchase_type', 'subscription')
            ->sum('amount_minor');

        $subRefunds = (int) DB::table('refund_requests as rr')
            ->join('verified_payments as vp', 'vp.id', '=', 'rr.verified_payment_id')
            ->where('rr.status', 'succeeded')
            ->whereBetween('rr.executed_at', [$startUtc, $endUtc])
            ->where('vp.currency', 'BDT')
            ->where('vp.purchase_type', 'subscription')
            ->sum('rr.amount_minor');

        $subPoolMinor = max(0, $subGross - $subRefunds);
        $adPoolMinor = Schema::hasTable('ad_invoices')
            ? (int) DB::table('ad_invoices')
                ->whereIn('status', ['issued', 'paid'])
                ->where('currency', 'BDT')
                ->whereBetween('billing_period_end', [$periodStartDhaka->toDateString(), $periodEndDhaka->toDateString()])
                ->sum('amount_minor')
            : 0;

        $policies = $this->repository->listAttributionPolicies();
        $activePolicy = $policies->firstWhere('is_active', true);
        $attributedSubMap = [];
        $attributedAdMap = [];

        if ($activePolicy && ($subPoolMinor > 0 || $adPoolMinor > 0) && in_array($activePolicy->method, ['qualified_watch_time', 'qualified_views'], true)) {
            $existingSnapshots = Schema::hasTable('analytics_revenue_snapshots')
                ? DB::table('analytics_revenue_snapshots')
                    ->where('period', $period)
                    ->where('policy_key', $activePolicy->policy_key)
                    ->where('policy_version', $activePolicy->version)
                    ->get()
                : collect();

            if ($existingSnapshots->isNotEmpty()) {
                foreach ($existingSnapshots as $snap) {
                    $k = "{$snap->content_type}:{$snap->content_id}";
                    $attributedSubMap[$k] = (int) $snap->attributed_subscription_minor;
                    $attributedAdMap[$k] = (int) $snap->attributed_advertising_minor;
                }
            } else {
                $metricCol = $activePolicy->method === 'qualified_watch_time' ? 'SUM(total_watch_seconds)' : 'SUM(qualified_views)';
                $shares = DB::table('analytics_content_daily')
                    ->whereBetween('metric_date', [$periodStartDhaka->toDateString(), $periodEndDhaka->toDateString()])
                    ->selectRaw("content_type, content_id, {$metricCol} as weight")
                    ->groupBy('content_type', 'content_id')
                    ->having('weight', '>', 0)
                    ->get();

                $totalWeight = (int) $shares->sum('weight');
                if ($totalWeight > 0) {
                    $allocSubSum = 0;
                    $allocAdSum = 0;
                    $snapRows = [];
                    $now = now('UTC');
                    foreach ($shares as $share) {
                        $k = "{$share->content_type}:{$share->content_id}";
                        $subAlloc = $subPoolMinor > 0 ? (int) floor($subPoolMinor * ((int) $share->weight / $totalWeight)) : 0;
                        if ($allocSubSum + $subAlloc > $subPoolMinor) {
                            $subAlloc = max(0, $subPoolMinor - $allocSubSum);
                        }
                        $allocSubSum += $subAlloc;
                        $attributedSubMap[$k] = $subAlloc;

                        $adAlloc = $adPoolMinor > 0 ? (int) floor($adPoolMinor * ((int) $share->weight / $totalWeight)) : 0;
                        if ($allocAdSum + $adAlloc > $adPoolMinor) {
                            $adAlloc = max(0, $adPoolMinor - $allocAdSum);
                        }
                        $allocAdSum += $adAlloc;
                        $attributedAdMap[$k] = $adAlloc;

                        if ($activePolicy->approved_by !== null && Schema::hasTable('analytics_revenue_snapshots')) {
                            $snapRows[] = [
                                'id' => (string) Str::uuid7(),
                                'period' => $period,
                                'policy_key' => $activePolicy->policy_key,
                                'policy_version' => (int) $activePolicy->version,
                                'content_type' => (string) $share->content_type,
                                'content_id' => (string) $share->content_id,
                                'currency' => 'BDT',
                                'direct_revenue_minor' => (int) ($directMap[$k] ?? 0),
                                'attributed_subscription_minor' => $subAlloc,
                                'attributed_advertising_minor' => $adAlloc,
                                'subscription_pool_minor' => $subPoolMinor,
                                'advertising_pool_minor' => $adPoolMinor,
                                'calculation_inputs' => json_encode(['weight' => (int) $share->weight, 'total_weight' => $totalWeight]),
                                'approved_by' => $activePolicy->approved_by,
                                'approved_at' => $activePolicy->approved_at,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    if ($snapRows !== []) {
                        DB::table('analytics_revenue_snapshots')->insertOrIgnore($snapRows);
                    }
                }
            }
        }

        // 3. Approved/settled royalty obligations (cost, not revenue)
        $royalties = DB::table('royalty_statements as s')
            ->join('royalty_rules as r', 'r.id', '=', 's.rule_id')
            ->where('s.period', $period)
            ->whereIn('s.status', ['approved', 'settled'])
            ->selectRaw('r.content_type, r.content_id, COALESCE(SUM(s.eligible_revenue_minor), 0) as royalty_eligible_minor, COALESCE(SUM(s.net_payable_minor), 0) as royalty_cost_minor')
            ->groupBy('r.content_type', 'r.content_id')
            ->get()
            ->keyBy(fn (object $r): string => "{$r->content_type}:{$r->content_id}");

        // 4. Recorded content cost allocations
        $costs = DB::table('analytics_content_cost_allocations')
            ->where('period', $period)
            ->selectRaw('content_type, content_id, COALESCE(SUM(amount_minor), 0) as allocated_cost_minor')
            ->groupBy('content_type', 'content_id')
            ->get()
            ->keyBy(fn (object $c): string => "{$c->content_type}:{$c->content_id}");

        $keys = collect(array_keys($directMap))
            ->merge(array_keys($attributedSubMap))
            ->merge(array_keys($attributedAdMap))
            ->merge($royalties->keys())
            ->merge($costs->keys())
            ->unique()
            ->values();

        $pairs = $keys->map(function (string $k): array {
            [$t, $i] = explode(':', $k, 2);

            return [$t, (string) $i];
        })->all();
        $metaMap = $this->resolveContentMetadata($pairs);

        $rows = $keys->map(function (string $key) use ($directMap, $attributedSubMap, $attributedAdMap, $royalties, $costs, $metaMap): array {
            [$type, $id] = explode(':', $key, 2);
            $directRev = (int) ($directMap[$key] ?? 0);
            $attrSubRev = (int) ($attributedSubMap[$key] ?? 0);
            $attrAdRev = (int) ($attributedAdMap[$key] ?? 0);
            $rev = $directRev + $attrSubRev + $attrAdRev;
            $roy = (int) ($royalties->get($key)->royalty_cost_minor ?? 0);
            $royEligible = (int) ($royalties->get($key)->royalty_eligible_minor ?? 0);
            $alloc = (int) ($costs->get($key)->allocated_cost_minor ?? 0);
            $totalCost = $roy + $alloc;
            $meta = $metaMap[$key] ?? ['title' => ucfirst($type)." #{$id}", 'poster_url' => null];

            return [
                'content_type' => $type ?: null,
                'content_id' => $id !== '' ? (string) $id : null,
                'title' => $meta['title'],
                'poster_url' => $meta['poster_url'],
                'currency' => 'BDT',
                'direct_revenue_minor' => $directRev,
                'attributed_subscription_revenue_minor' => $attrSubRev,
                'attributed_advertising_revenue_minor' => $attrAdRev,
                'revenue_minor' => $rev,
                'royalty_eligible_revenue_minor' => $royEligible,
                'royalty_cost_minor' => $roy,
                'allocated_cost_minor' => $alloc,
                'total_cost_minor' => $totalCost,
                'contribution_profit_minor' => $rev - $totalCost,
                'roi_pct' => $totalCost > 0 ? round((($rev - $totalCost) / $totalCost) * 100, 2) : null,
                'cost_completeness' => ($alloc > 0 || $roy > 0) ? 'recorded' : 'incomplete_costs',
            ];
        })->sortByDesc('revenue_minor')->values()->all();

        return [
            'period' => $period,
            'currency' => 'BDT',
            'subscription_pool_minor' => $subPoolMinor,
            'advertising_pool_minor' => $adPoolMinor,
            'active_attribution_policy' => $activePolicy,
            'attribution_policies' => $policies,
            'items' => $rows,
        ];
    }

    public function storeContentCost(User $actor, array $data): void
    {
        $this->repository->insertContentCostAllocation([
            'id' => (string) Str::uuid7(),
            'period' => $data['period'],
            'content_type' => $data['content_type'],
            'content_id' => (string) $data['content_id'],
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
        $existing = DB::table('analytics_attribution_policies')->where('policy_key', $policyKey)->first();
        $nextVersion = $existing ? ((int) $existing->version + 1) : 1;
        $wantsActive = (bool) ($data['is_active'] ?? false);
        $canApprove = $existing !== null && (int) $existing->updated_by !== (int) $actor->getKey();
        $now = now('UTC');

        $policy = $this->repository->upsertAttributionPolicy($policyKey, [
            'id' => (string) ($existing->id ?? Str::uuid7()),
            'policy_key' => $policyKey,
            'method' => $data['method'],
            'is_active' => $wantsActive && $canApprove,
            'config' => isset($data['config']) ? json_encode($data['config']) : null,
            'version' => $nextVersion,
            'updated_by' => $actor->getKey(),
            'approved_by' => ($wantsActive && $canApprove) ? $actor->getKey() : ($existing->approved_by ?? null),
            'approved_at' => ($wantsActive && $canApprove) ? $now : ($existing->approved_at ?? null),
            'created_at' => $existing->created_at ?? $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'analytics.attribution_policy.saved', 'analytics_attribution_policy', $policyKey, null, $data + ['version' => $nextVersion]);

        return $policy;
    }

    public function subscriptionIntelligence(string $from, string $to): array
    {
        $now = now('UTC');
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        $refundedSubIds = DB::table('refund_requests as rr')
            ->join('verified_payments as vp', 'vp.id', '=', 'rr.verified_payment_id')
            ->where('rr.status', 'succeeded')
            ->where('rr.revoke_entitlement', 1)
            ->where('vp.fulfillment_type', 'subscription')
            ->pluck('vp.fulfillment_id')
            ->filter()
            ->map(fn ($v) => (int) $v)
            ->all();

        $byStatus = DB::table('subscriptions')
            ->whereNull('deleted_at')
            ->selectRaw("status, SUM(CASE WHEN payment_id LIKE 'governed:%' OR is_manual = 1 THEN 1 ELSE 0 END) as governed_count, SUM(CASE WHEN is_trial = 1 THEN 1 ELSE 0 END) as trial_count, SUM(CASE WHEN (payment_id IS NULL OR payment_id NOT LIKE 'governed:%') AND (is_manual = 0 OR is_manual IS NULL) AND (is_trial = 0 OR is_trial IS NULL) THEN 1 ELSE 0 END) as paid_count")
            ->groupBy('status')
            ->get();

        $activePaidSubsQuery = DB::table('subscriptions as s')
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->where(fn ($q) => $q->whereNull('s.start_date')->orWhere('s.start_date', '<=', $now))
            ->where(fn ($q) => $q->whereNull('s.end_date')->orWhere('s.end_date', '>', $now))
            ->where(fn ($q) => $q->whereNull('s.payment_id')->orWhere('s.payment_id', 'not like', 'governed:%'))
            ->where(fn ($q) => $q->where('s.is_manual', 0)->orWhereNull('s.is_manual'))
            ->where(fn ($q) => $q->where('s.is_trial', 0)->orWhereNull('s.is_trial'))
            ->whereExists(function ($vp): void {
                $vp->selectRaw('1')
                    ->from('verified_payments as vp')
                    ->where('vp.fulfillment_type', 'subscription')
                    ->whereColumn('vp.fulfillment_id', 's.id')
                    ->whereNotNull('vp.fulfilled_at');
            });

        if ($refundedSubIds !== []) {
            $activePaidSubsQuery->whereNotIn('s.id', $refundedSubIds);
        }

        $activePaidUniqueUsers = (int) (clone $activePaidSubsQuery)->distinct()->count('s.user_id');

        $activeTrialsUniqueUsers = (int) DB::table('subscriptions')
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->where('is_trial', 1)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>', $now))
            ->distinct()
            ->count('user_id');

        $scheduledCount = (int) DB::table('subscriptions')
            ->whereNull('deleted_at')
            ->where('start_date', '>', $now)
            ->whereIn('status', ['active', 'scheduled', 'pending'])
            ->count();

        $governedStats = Schema::hasTable('governed_entitlement_periods')
            ? [
                'active_complimentary_users' => (int) DB::table('governed_entitlement_periods')
                    ->whereNull('revoked_at')
                    ->where('period_start_at', '<=', $now)
                    ->where('period_end_at', '>', $now)
                    ->distinct()
                    ->count('user_id'),
                'scheduled_governed_grants' => (int) DB::table('governed_entitlement_periods')
                    ->whereNull('revoked_at')
                    ->where('period_start_at', '>', $now)
                    ->count(),
                'revoked_governed_grants' => (int) DB::table('governed_entitlement_periods')
                    ->whereNotNull('revoked_at')
                    ->count(),
            ]
            : ['active_complimentary_users' => 0, 'scheduled_governed_grants' => 0, 'revoked_governed_grants' => 0];

        // Prepaid renewal cohort: users whose paid subscription ended within [$startUtc, $endUtc]
        $expiringUsers = DB::table('subscriptions')
            ->whereNull('deleted_at')
            ->whereBetween('end_date', [$startUtc, $endUtc])
            ->where(fn ($q) => $q->whereNull('payment_id')->orWhere('payment_id', 'not like', 'governed:%'))
            ->where(fn ($q) => $q->where('is_manual', 0)->orWhereNull('is_manual'))
            ->where(fn ($q) => $q->where('is_trial', 0)->orWhereNull('is_trial'))
            ->when($refundedSubIds !== [], fn ($q) => $q->whereNotIn('id', $refundedSubIds))
            ->selectRaw('user_id, MAX(end_date) as expired_at')
            ->groupBy('user_id')
            ->get();

        $renewedUsers = 0;
        if ($expiringUsers->isNotEmpty()) {
            $expiringMap = $expiringUsers->pluck('expired_at', 'user_id')->all();
            $subsequent = DB::table('subscriptions')
                ->whereNull('deleted_at')
                ->whereIn('user_id', array_keys($expiringMap))
                ->whereIn('status', ['active', 'scheduled', 'expired'])
                ->where(fn ($q) => $q->whereNull('payment_id')->orWhere('payment_id', 'not like', 'governed:%'))
                ->where(fn ($q) => $q->where('is_manual', 0)->orWhereNull('is_manual'))
                ->where(fn ($q) => $q->where('is_trial', 0)->orWhereNull('is_trial'))
                ->when($refundedSubIds !== [], fn ($q) => $q->whereNotIn('id', $refundedSubIds))
                ->get(['user_id', 'created_at', 'start_date']);
            $renewedSet = [];
            foreach ($subsequent as $s) {
                $exp = $expiringMap[$s->user_id] ?? null;
                if ($exp && ($s->created_at >= $exp || $s->start_date >= $exp)) {
                    $renewedSet[$s->user_id] = true;
                }
            }
            $renewedUsers = count($renewedSet);
        }

        $eligibleExpiries = $expiringUsers->count();
        $renewalRatePct = $eligibleExpiries > 0 ? round(($renewedUsers / $eligibleExpiries) * 100, 2) : null;
        $churnRatePct = $eligibleExpiries > 0 ? round((($eligibleExpiries - $renewedUsers) / $eligibleExpiries) * 100, 2) : null;

        // Net subscription revenue & ARPU in BDT minor units
        $subGrossMinor = (int) DB::table('verified_payments')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
            ->where('currency', 'BDT')
            ->where('purchase_type', 'subscription')
            ->sum('amount_minor');

        $subRefundMinor = (int) DB::table('refund_requests as rr')
            ->join('verified_payments as vp', 'vp.id', '=', 'rr.verified_payment_id')
            ->where('rr.status', 'succeeded')
            ->whereBetween('rr.executed_at', [$startUtc, $endUtc])
            ->where('vp.currency', 'BDT')
            ->where('vp.purchase_type', 'subscription')
            ->sum('rr.amount_minor');

        $netSubRevenueMinor = $subGrossMinor - $subRefundMinor;
        $payingUsersInWindow = (int) DB::table('verified_payments')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
            ->where('currency', 'BDT')
            ->where('purchase_type', 'subscription')
            ->distinct()
            ->count('user_id');

        $planDistribution = DB::table('subscriptions as s')
            ->leftJoin('plan as p', 'p.id', '=', 's.plan_id')
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->where(fn ($q) => $q->whereNull('s.end_date')->orWhere('s.end_date', '>', $now))
            ->selectRaw('s.plan_id, COALESCE(p.name, s.name, CONCAT("Plan #", s.plan_id)) as plan_name, COUNT(*) as active_count, COUNT(DISTINCT s.user_id) as unique_users')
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

        $dailyGrowth = DB::table('subscriptions')
            ->whereNull('deleted_at')
            ->whereBetween('start_date', [$startUtc, $endUtc])
            ->selectRaw("DATE(CONVERT_TZ(start_date, '+00:00', '+06:00')) as metric_date,
                SUM(CASE WHEN (is_trial = 0 OR is_trial IS NULL) AND (is_manual = 0 OR is_manual IS NULL) AND (payment_id IS NULL OR payment_id NOT LIKE 'governed:%') THEN 1 ELSE 0 END) as paid_starts,
                SUM(CASE WHEN payment_id LIKE 'governed:%' OR is_manual = 1 THEN 1 ELSE 0 END) as governed_starts,
                SUM(CASE WHEN is_trial = 1 THEN 1 ELSE 0 END) as trial_starts")
            ->groupBy('metric_date')
            ->orderBy('metric_date')
            ->get();

        $monthlyRefunds = DB::table('refund_requests as rr')
            ->join('verified_payments as vp', 'vp.id', '=', 'rr.verified_payment_id')
            ->where('rr.status', 'succeeded')
            ->whereBetween('rr.executed_at', [$startUtc, $endUtc])
            ->where('vp.currency', 'BDT')
            ->where('vp.purchase_type', 'subscription')
            ->selectRaw("DATE_FORMAT(CONVERT_TZ(rr.executed_at, '+00:00', '+06:00'), '%Y-%m') as month, COALESCE(SUM(rr.amount_minor), 0) as refund_minor")
            ->groupBy('month')
            ->pluck('refund_minor', 'month');

        $monthlyPaymentArpu = DB::table('verified_payments')
            ->whereNotNull('fulfilled_at')
            ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
            ->where('currency', 'BDT')
            ->where('purchase_type', 'subscription')
            ->selectRaw("DATE_FORMAT(CONVERT_TZ(fulfilled_at, '+00:00', '+06:00'), '%Y-%m') as month, COUNT(DISTINCT user_id) as paying_users, COALESCE(SUM(amount_minor), 0) as gross_minor")
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(function ($row) use ($monthlyRefunds): array {
                $pu = (int) $row->paying_users;
                $gross = (int) $row->gross_minor;
                $refund = (int) ($monthlyRefunds->get($row->month) ?? 0);
                $net = $gross - $refund;

                return [
                    'month' => $row->month,
                    'paying_users' => $pu,
                    'gross_minor' => $gross,
                    'refund_minor' => $refund,
                    'net_minor' => $net,
                    'arpu_minor' => $pu > 0 ? (int) round($net / $pu) : null,
                ];
            })
            ->values();

        $windowDays = max(1, (int) Carbon::parse($from, 'Asia/Dhaka')->diffInDays(Carbon::parse($to, 'Asia/Dhaka')) + 1);
        $prevStartUtc = Carbon::parse($from, 'Asia/Dhaka')->subDays($windowDays)->startOfDay()->utc()->toDateTimeString();
        $prevEndUtc = Carbon::parse($from, 'Asia/Dhaka')->subDay()->endOfDay()->utc()->toDateTimeString();
        $currPaidStarts = (int) $dailyGrowth->sum('paid_starts');
        $prevPaidStarts = (int) DB::table('subscriptions')
            ->whereNull('deleted_at')
            ->whereBetween('start_date', [$prevStartUtc, $prevEndUtc])
            ->where(fn ($q) => $q->where('is_trial', 0)->orWhereNull('is_trial'))
            ->where(fn ($q) => $q->where('is_manual', 0)->orWhereNull('is_manual'))
            ->where(fn ($q) => $q->whereNull('payment_id')->orWhere('payment_id', 'not like', 'governed:%'))
            ->count();

        $cohortMatrix = app(\App\Contracts\Repositories\ExecutiveAnalyticsRepositoryInterface::class)
            ->subscriberCohorts(6)
            ->values()
            ->all();

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'previous_period' => [
                'paid_starts' => $prevPaidStarts,
                'growth_pct' => $prevPaidStarts > 0 ? round((($currPaidStarts - $prevPaidStarts) / $prevPaidStarts) * 100, 2) : null,
            ],
            'summary' => [
                'active_paid_unique_users' => $activePaidUniqueUsers,
                'active_complimentary_users' => $governedStats['active_complimentary_users'],
                'active_trial_users' => $activeTrialsUniqueUsers,
                'scheduled_subscriptions' => $scheduledCount + $governedStats['scheduled_governed_grants'],
                'refunded_subscriptions' => count($refundedSubIds),
                'revoked_governed_grants' => $governedStats['revoked_governed_grants'],
                'eligible_expiries' => $eligibleExpiries,
                'renewed_users' => $renewedUsers,
                'renewal_rate_pct' => $renewalRatePct,
                'churn_rate_pct' => $churnRatePct,
                'net_subscription_revenue_minor' => $netSubRevenueMinor,
                'paying_users_in_window' => $payingUsersInWindow,
                'arpu_minor' => $payingUsersInWindow > 0 ? (int) round($netSubRevenueMinor / $payingUsersInWindow) : null,
                'currency' => 'BDT',
            ],
            'daily_growth' => $dailyGrowth,
            'arpu_trend' => $monthlyPaymentArpu,
            'cohort_retention_matrix' => $cohortMatrix,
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
            ->get()
            ->map(function (object $d): array {
                $v = (int) $d->viewers;
                $suppressed = $v > 0 && $v < 5;

                return [
                    'device_class' => $d->device_class,
                    'viewers' => $suppressed ? null : $v,
                    'display_viewers' => $suppressed ? '<5' : (string) $v,
                    'suppressed' => $suppressed,
                ];
            })
            ->all();

        $geography = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->whereNotNull('country_code')
            ->selectRaw('country_code, division_name, COUNT(DISTINCT viewer_key) as viewers')
            ->groupBy('country_code', 'division_name')
            ->having('viewers', '>=', 1)
            ->orderByDesc('viewers')
            ->limit(50)
            ->get()
            ->map(function (object $g): array {
                $v = (int) $g->viewers;
                $suppressed = $v > 0 && $v < 5;

                return [
                    'country_code' => $g->country_code,
                    'division_name' => $g->division_name,
                    'viewers' => $suppressed ? null : $v,
                    'display_viewers' => $suppressed ? '<5' : (string) $v,
                    'suppressed' => $suppressed,
                ];
            })
            ->all();

        $dhakaHeatmap = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw("DAYOFWEEK(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as weekday, HOUR(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as hour_of_day, COUNT(DISTINCT viewer_key) as distinct_viewers, COUNT(*) as events_count")
            ->groupBy('weekday', 'hour_of_day')
            ->get();

        $topSearches = DB::table('analytics_events')
            ->where('event_category', 'search')
            ->whereNotNull('search_query')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw('search_query, COUNT(*) as searches, COUNT(DISTINCT viewer_key) as distinct_viewers, SUM(CASE WHEN search_results_count = 0 THEN 1 ELSE 0 END) as zero_results')
            ->groupBy('search_query')
            ->havingRaw('COUNT(DISTINCT viewer_key) >= 5')
            ->orderByDesc('searches')
            ->limit(30)
            ->get();

        $wauStart = Carbon::parse($to, 'Asia/Dhaka')->subDays(6)->startOfDay()->utc()->toDateTimeString();
        $mauStart = Carbon::parse($to, 'Asia/Dhaka')->subDays(29)->startOfDay()->utc()->toDateTimeString();
        $wau = (int) DB::table('analytics_events')
            ->whereBetween('occurred_at', [$wauStart, $endUtc])
            ->distinct()
            ->count('viewer_key');
        $mau = (int) DB::table('analytics_events')
            ->whereBetween('occurred_at', [$mauStart, $endUtc])
            ->distinct()
            ->count('viewer_key');

        $browsers = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->whereNotNull('browser_name')
            ->selectRaw('browser_name, COUNT(DISTINCT viewer_key) as viewers')
            ->groupBy('browser_name')
            ->orderByDesc('viewers')
            ->limit(15)
            ->get()
            ->map(function (object $b): array {
                $v = (int) $b->viewers;
                $suppressed = $v > 0 && $v < 5;

                return [
                    'browser_name' => $b->browser_name,
                    'viewers' => $suppressed ? null : $v,
                    'display_viewers' => $suppressed ? '<5' : (string) $v,
                    'suppressed' => $suppressed,
                ];
            })
            ->all();

        $appVersions = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->whereNotNull('app_version')
            ->selectRaw('app_id, app_version, COUNT(DISTINCT viewer_key) as viewers')
            ->groupBy('app_id', 'app_version')
            ->orderByDesc('viewers')
            ->limit(15)
            ->get()
            ->map(function (object $a): array {
                $v = (int) $a->viewers;
                $suppressed = $v > 0 && $v < 5;

                return [
                    'app_id' => $a->app_id,
                    'app_version' => $a->app_version,
                    'viewers' => $suppressed ? null : $v,
                    'display_viewers' => $suppressed ? '<5' : (string) $v,
                    'suppressed' => $suppressed,
                ];
            })
            ->all();

        $searchTotals = DB::table('analytics_events')
            ->where('event_category', 'search')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw('COUNT(*) as total_searches, SUM(CASE WHEN search_results_count = 0 THEN 1 ELSE 0 END) as zero_result_searches')
            ->first();

        $windowDays = max(1, (int) Carbon::parse($from, 'Asia/Dhaka')->diffInDays(Carbon::parse($to, 'Asia/Dhaka')) + 1);
        $prevStartUtc = Carbon::parse($from, 'Asia/Dhaka')->subDays($windowDays)->startOfDay()->utc()->toDateTimeString();
        $prevEndUtc = Carbon::parse($from, 'Asia/Dhaka')->subDay()->endOfDay()->utc()->toDateTimeString();
        $identityCheck = app(ViewerIdentityPolicy::class)->analyzeDistinctViewersByOccurredAt('analytics_events', $startUtc, $endUtc);
        $currWindowViewers = $identityCheck['distinct_viewers'];
        $prevWindowViewers = (int) DB::table('analytics_events')
            ->whereBetween('occurred_at', [$prevStartUtc, $prevEndUtc])
            ->distinct()
            ->count('viewer_key');

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'previous_period' => [
                'unique_viewers' => $prevWindowViewers,
                'growth_pct' => ($prevWindowViewers > 0 && $currWindowViewers !== null) ? round((($currWindowViewers - $prevWindowViewers) / $prevWindowViewers) * 100, 2) : null,
            ],
            'summary' => [
                'unique_viewers' => $currWindowViewers,
                'unique_viewers_status' => $identityCheck['status'],
                'identity_continuity' => $identityCheck['identity_continuity'],
                'identity_boundary_cutoff_date' => $identityCheck['boundary_cutoff_date'],
                'wau' => $wau,
                'mau' => $mau,
                'total_searches' => (int) ($searchTotals->total_searches ?? 0),
                'zero_result_searches' => (int) ($searchTotals->zero_result_searches ?? 0),
            ],
            'daily_active' => $dailyActive,
            'devices' => $devices,
            'browsers' => $browsers,
            'app_versions' => $appVersions,
            'geography' => $geography,
            'dhaka_heatmap' => $dhakaHeatmap,
            'top_searches' => $topSearches,
        ];
    }

    public function streamingAndInfraIntelligence(int $hours = 24, ?string $from = null, ?string $to = null): array
    {
        $now = now('UTC');
        if ($from !== null && $to !== null) {
            $since = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc();
            $until = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc();
            if ($until->gt($now)) {
                $until = $now->copy();
            }
            $windowHours = max(1, (int) $since->diffInHours($until));
        } else {
            $until = $now->copy();
            $since = $now->copy()->subHours(max(1, $hours));
            $windowHours = max(1, $hours);
        }

        // 1. All unexpired authorized playback leases (not necessarily actively streaming)
        $authorizedActiveQuery = DB::table('playback_sessions')
            ->whereNull('ended_at')
            ->where('expires_at', '>', $now);
        $authorizedActiveSessions = (int) (clone $authorizedActiveQuery)->count();

        // 2. Estimated live concurrent sessions: fresh heartbeat or newly started within 5 minutes
        $freshHeartbeatCutoff = $now->copy()->subMinutes(5);
        $liveActiveQuery = (clone $authorizedActiveQuery)
            ->where(function ($q) use ($freshHeartbeatCutoff): void {
                $q->where('last_heartbeat_at', '>=', $freshHeartbeatCutoff)
                    ->orWhere(fn ($sub) => $sub->whereNull('last_heartbeat_at')->where('created_at', '>=', $freshHeartbeatCutoff));
            });

        $activeSessions = (clone $liveActiveQuery)
            ->selectRaw('content_type, COUNT(*) as sessions, COUNT(DISTINCT user_id) as viewers')
            ->groupBy('content_type')
            ->get();

        $totalConcurrentSessions = (int) (clone $liveActiveQuery)->count();
        $hasSessionViewerKey = Schema::hasColumn('playback_sessions', 'viewer_key');
        $liveRows = (clone $liveActiveQuery)->get($hasSessionViewerKey ? ['session_id', 'user_id', 'viewer_key'] : ['session_id', 'user_id']);
        $estimatedViewerSet = [];
        $liveSessionIds = [];
        foreach ($liveRows as $lr) {
            $liveSessionIds[] = (string) $lr->session_id;
            $vIdent = $lr->user_id !== null
                ? 'user:'.$lr->user_id
                : (($hasSessionViewerKey && ! empty($lr->viewer_key)) ? (string) $lr->viewer_key : 'sess:'.$lr->session_id);
            $estimatedViewerSet[$vIdent] = true;
        }
        $totalConcurrentViewers = count($estimatedViewerSet);

        // 3. Confirmed active playback: live sessions verified via rollup to have started and not be paused/buffering
        $confirmedActiveSessions = 0;
        $confirmedActiveViewers = 0;
        if ($liveSessionIds !== [] && Schema::hasTable('analytics_session_rollups')) {
            $confirmedRows = DB::table('analytics_session_rollups')
                ->whereIn('playback_session_id', $liveSessionIds)
                ->whereNotNull('first_started_at')
                ->where('is_paused', false)
                ->where('is_buffering', false)
                ->get(['playback_session_id', 'user_id', 'viewer_key']);
            $confirmedActiveSessions = $confirmedRows->count();
            $confirmedSet = [];
            foreach ($confirmedRows as $cr) {
                $confirmedSet[(string) ($cr->viewer_key ?: ($cr->user_id ? 'user:'.$cr->user_id : 'sess:'.$cr->playback_session_id))] = true;
            }
            $confirmedActiveViewers = count($confirmedSet);
        }

        $deviceConcurrency = $liveSessionIds !== []
            ? DB::table('analytics_events')
                ->whereIn('playback_session_id', $liveSessionIds)
                ->whereNotNull('device_class')
                ->selectRaw('device_class, COUNT(DISTINCT playback_session_id) as sessions, COUNT(DISTINCT viewer_key) as viewers')
                ->groupBy('device_class')
                ->orderByDesc('sessions')
                ->get()
            : collect();

        $qoeErrors = DB::table('playback_diagnostic_events')
            ->whereBetween('created_at', [$since, $until])
            ->selectRaw('event_code, COUNT(*) as total')
            ->groupBy('event_code')
            ->orderByDesc('total')
            ->get();

        // Matched session-level playback startup success & mid-stream failures (no subtraction of arbitrary errors)
        $sessionOutcomes = DB::table('analytics_events')
            ->where('event_category', 'playback')
            ->whereNotNull('playback_session_id')
            ->whereBetween('occurred_at', [$since, $until])
            ->selectRaw("playback_session_id,
                MAX(CASE WHEN event_type = 'playback_requested' THEN 1 ELSE 0 END) as has_request,
                MAX(CASE WHEN event_type = 'playback_started' THEN 1 ELSE 0 END) as has_start,
                MIN(CASE WHEN event_type = 'playback_started' THEN occurred_at END) as first_start_at,
                MAX(CASE WHEN event_type = 'playback_error' THEN 1 ELSE 0 END) as has_error,
                MAX(CASE WHEN event_type = 'playback_error' THEN occurred_at END) as last_error_at,
                COALESCE(SUM(buffer_ms), 0) as buf_ms")
            ->groupBy('playback_session_id')
            ->get();

        $attemptedSessions = 0;
        $startedSessions = 0;
        $startupFailedSessions = 0;
        $midStreamFailedSessions = 0;
        foreach ($sessionOutcomes as $so) {
            if ((int) $so->has_request === 1 || (int) $so->has_start === 1 || (int) $so->has_error === 1) {
                $attemptedSessions++;
            }
            if ((int) $so->has_start === 1) {
                $startedSessions++;
                if ((int) $so->has_error === 1 && ($so->last_error_at === null || $so->first_start_at === null || $so->last_error_at >= $so->first_start_at)) {
                    $midStreamFailedSessions++;
                }
            } elseif ((int) $so->has_error === 1) {
                $startupFailedSessions++;
            }
        }
        $playbackSuccessRate = $attemptedSessions > 0 ? round(($startedSessions / $attemptedSessions) * 100, 2) : null;
        $midStreamFailureRate = $startedSessions > 0 ? round(($midStreamFailedSessions / $startedSessions) * 100, 2) : null;

        // Startup latency percentiles (from playback_started.buffer_ms)
        $latencies = DB::table('analytics_events')
            ->where('event_type', 'playback_started')
            ->whereBetween('occurred_at', [$since, $until])
            ->whereNotNull('buffer_ms')
            ->orderBy('buffer_ms')
            ->pluck('buffer_ms')
            ->map(fn ($v) => (int) $v)
            ->all();
        $latCount = count($latencies);
        $startupLatencyP50 = $latCount > 0 ? $latencies[(int) floor(($latCount - 1) * 0.50)] : null;
        $startupLatencyP95 = $latCount > 0 ? $latencies[(int) floor(($latCount - 1) * 0.95)] : null;
        $startupLatencyP99 = $latCount > 0 ? $latencies[(int) floor(($latCount - 1) * 0.99)] : null;

        $contentQoe = DB::table('analytics_events')
            ->where('event_category', 'playback')
            ->whereBetween('occurred_at', [$since, $until])
            ->whereNotNull('content_id')
            ->selectRaw("content_type, content_id,
                COUNT(DISTINCT playback_session_id) as sessions,
                COUNT(DISTINCT CASE WHEN event_type='playback_started' THEN playback_session_id END) as started_sessions,
                SUM(CASE WHEN event_type='playback_error' THEN 1 ELSE 0 END) as errors,
                COALESCE(SUM(buffer_ms), 0) as total_buffer_ms")
            ->groupBy('content_type', 'content_id')
            ->orderByDesc('errors')
            ->orderByDesc('total_buffer_ms')
            ->limit(10)
            ->get();

        $mediaJobs = DB::table('media_processing_jobs')
            ->whereBetween('created_at', [$since, $until])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();

        // Explicit session-start count (kept separate from simultaneous overlap concurrency)
        $hourlySessionStarts = DB::table('playback_sessions')
            ->whereBetween('created_at', [$since, $until])
            ->selectRaw("DATE_FORMAT(CONVERT_TZ(created_at, '+00:00', '+06:00'), '%Y-%m-%d %H:00') as hour_bucket, content_type, COUNT(*) as sessions, COUNT(DISTINCT user_id) as viewers")
            ->groupBy('hour_bucket', 'content_type')
            ->orderBy('hour_bucket')
            ->get();

        // True interval-overlap concurrency over authorized active playback intervals (UTC-safe)
        $overlapSelectCols = $hasSessionViewerKey
            ? "session_id, user_id, viewer_key, content_type, created_at as start_utc, LEAST(?, COALESCE(ended_at, LEAST(DATE_ADD(COALESCE(last_heartbeat_at, created_at), INTERVAL 2 MINUTE), expires_at), expires_at)) as end_utc"
            : "session_id, user_id, content_type, created_at as start_utc, LEAST(?, COALESCE(ended_at, LEAST(DATE_ADD(COALESCE(last_heartbeat_at, created_at), INTERVAL 2 MINUTE), expires_at), expires_at)) as end_utc";

        $overlapRaw = DB::table('playback_sessions')
            ->where('created_at', '<=', $until)
            ->whereRaw("COALESCE(ended_at, LEAST(DATE_ADD(COALESCE(last_heartbeat_at, created_at), INTERVAL 2 MINUTE), expires_at), expires_at) >= ?", [$since->toDateTimeString()])
            ->selectRaw($overlapSelectCols, [$until->toDateTimeString()])
            ->get();

        $bucketAnchorStart = $windowHours <= 168
            ? $since->copy()->setTimezone('Asia/Dhaka')->startOfHour()
            : $until->copy()->setTimezone('Asia/Dhaka')->subHours(168)->startOfHour();
        $bucketAnchorEnd = $until->copy()->setTimezone('Asia/Dhaka')->startOfHour();
        $hourlyConcurrency = [];
        $historicalPeak = 0;
        $sumHourlyPeak = 0;
        $sumHourlyAvg = 0.0;
        $bucketCount = 0;

        for ($cursor = $bucketAnchorStart->copy(); $cursor->lte($bucketAnchorEnd); $cursor->addHour()) {
            $bStartTs = $cursor->copy()->utc()->getTimestamp();
            $bEndTs = $bStartTs + 3600;
            $sweepEvents = [];
            $distinctUsers = [];
            $vodUsers = [];
            $liveUsers = [];
            $totalOverlapDuration = 0;

            foreach ($overlapRaw as $sess) {
                $sStart = strtotime(((string) $sess->start_utc).' UTC') ?: 0;
                $sEnd = max($sStart + 1, strtotime(((string) $sess->end_utc).' UTC') ?: ($sStart + 1));
                if ($sEnd < $bStartTs || $sStart >= $bEndTs) {
                    continue;
                }
                $cStart = max($bStartTs, $sStart);
                $cEnd = min($bEndTs, $sEnd);
                $totalOverlapDuration += max(0, $cEnd - $cStart);
                $sweepEvents[] = [$cStart, 1];
                $sweepEvents[] = [$cEnd, -1];
                $viewerIdent = $sess->user_id !== null
                    ? 'user:'.$sess->user_id
                    : (($hasSessionViewerKey && ! empty($sess->viewer_key)) ? (string) $sess->viewer_key : 'sess:'.$sess->session_id);
                $distinctUsers[$viewerIdent] = true;
                if (in_array(strtolower((string) $sess->content_type), ['live_tv', 'livetv'], true)) {
                    $liveUsers[$viewerIdent] = true;
                } else {
                    $vodUsers[$viewerIdent] = true;
                }
            }

            if ($sweepEvents !== []) {
                usort($sweepEvents, fn (array $a, array $b): int => $a[0] === $b[0] ? ($a[1] <=> $b[1]) : ($a[0] <=> $b[0]));
            }
            $running = 0;
            $peakInHour = 0;
            foreach ($sweepEvents as [, $delta]) {
                $running += $delta;
                if ($running > $peakInHour) {
                    $peakInHour = $running;
                }
            }
            $avgInHour = round($totalOverlapDuration / 3600, 2);
            $historicalPeak = max($historicalPeak, $peakInHour);
            $sumHourlyPeak += $peakInHour;
            $sumHourlyAvg += $avgInHour;
            $bucketCount++;

            if ($sweepEvents !== [] || $windowHours <= 48) {
                $hourlyConcurrency[] = [
                    'hour_bucket' => $cursor->format('Y-m-d H:00'),
                    'peak_sessions' => $peakInHour,
                    'avg_sessions' => $avgInHour,
                    'concurrent_viewers' => count($distinctUsers),
                    'vod_viewers' => count($vodUsers),
                    'livetv_viewers' => count($liveUsers),
                ];
            }
        }

        $errorTrend = DB::table('playback_diagnostic_events')
            ->whereBetween('created_at', [$since, $until])
            ->selectRaw("DATE_FORMAT(CONVERT_TZ(created_at, '+00:00', '+06:00'), '%Y-%m-%d %H:00') as hour_bucket, COUNT(*) as total")
            ->groupBy('hour_bucket')
            ->orderBy('hour_bucket')
            ->get();

        $resolutionDistribution = DB::table('analytics_events')
            ->whereBetween('occurred_at', [$since, $until])
            ->whereNotNull('resolution')
            ->selectRaw('resolution, COUNT(*) as events_count')
            ->groupBy('resolution')
            ->orderByDesc('events_count')
            ->get();

        $liveTvChannels = Schema::hasTable('live_tv_channel')
            ? DB::table('live_tv_channel')
                ->whereNull('deleted_at')
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->get()
            : collect();

        $lastRollup = DB::table('analytics_aggregation_runs')->orderByDesc('started_at')->first();
        $infra = [
            'failed_jobs' => DB::table('failed_jobs')->count(),
            'open_incidents' => Schema::hasTable('operations_incidents') ? DB::table('operations_incidents')->whereIn('status', ['open', 'acknowledged'])->count() : 0,
            'open_alerts' => DB::table('analytics_alert_events')->where('status', 'open')->count(),
            'last_rollup' => $lastRollup,
            'data_completeness' => ($lastRollup && isset($lastRollup->is_authoritative) && ! (bool) $lastRollup->is_authoritative)
                ? 'partial_pruned'
                : 'authoritative',
        ];

        return [
            'window_hours' => $windowHours,
            'window' => [
                'from' => $since->copy()->setTimezone('Asia/Dhaka')->toDateString(),
                'to' => $until->copy()->setTimezone('Asia/Dhaka')->toDateString(),
                'timezone' => 'Asia/Dhaka',
            ],
            'summary' => [
                'authorized_active_sessions' => $authorizedActiveSessions,
                'total_concurrent_sessions' => $totalConcurrentSessions,
                'total_concurrent_viewers' => $totalConcurrentViewers,
                'estimated_concurrent_viewers' => $totalConcurrentViewers,
                'confirmed_active_playback_sessions' => $confirmedActiveSessions,
                'confirmed_active_viewers' => $confirmedActiveViewers,
                'historical_peak_concurrency' => $historicalPeak,
                'historical_avg_concurrency' => $bucketCount > 0 ? round($sumHourlyAvg / $bucketCount, 2) : 0,
                'attempted_sessions' => $attemptedSessions,
                'started_sessions' => $startedSessions,
                'startup_failed_sessions' => $startupFailedSessions,
                'mid_stream_failed_sessions' => $midStreamFailedSessions,
                'playback_success_rate_pct' => $playbackSuccessRate,
                'mid_stream_failure_rate_pct' => $midStreamFailureRate,
                'startup_latency_p50_ms' => $startupLatencyP50,
                'startup_latency_p95_ms' => $startupLatencyP95,
                'startup_latency_p99_ms' => $startupLatencyP99,
            ],
            'active_sessions' => $activeSessions,
            'device_concurrency' => $deviceConcurrency,
            'hourly_concurrency' => $hourlyConcurrency,
            'hourly_overlap_concurrency' => $hourlyConcurrency,
            'hourly_session_starts' => $hourlySessionStarts,
            'qoe_events' => $qoeErrors,
            'content_qoe' => $contentQoe,
            'error_trend' => $errorTrend,
            'resolution_distribution' => $resolutionDistribution,
            'media_jobs' => $mediaJobs,
            'live_tv_summary' => $liveTvChannels,
            'infrastructure' => $infra,
        ];
    }

    public function commercialAndAdvertisingIntelligence(string $from, string $to): array
    {
        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();
        $fromMonth = substr($from, 0, 7);
        $toMonth = substr($to, 0, 7);
        $dhakaToday = now('Asia/Dhaka')->toDateString();

        $hasCampaignWindow = Schema::hasColumns('ad_display_campaigns', ['starts_at', 'ends_at']);
        $adCampaigns = DB::table('ad_display_campaigns')
            ->when($hasCampaignWindow, function ($q) use ($from, $to): void {
                $q->where(function ($inner) use ($from, $to): void {
                    $inner->where(fn ($sub) => $sub->whereNull('starts_at')->orWhere('starts_at', '<=', $to.' 23:59:59'))
                        ->where(fn ($sub) => $sub->whereNull('ends_at')->orWhere('ends_at', '>=', $from.' 00:00:00'));
                });
            }, function ($q) use ($endUtc): void {
                $q->where('created_at', '<=', $endUtc);
            })
            ->select('id', 'name', 'format', 'budget_minor', 'daily_budget_minor', 'currency', 'status')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        $activeAdCampaignCount = DB::table('ad_display_campaigns')
            ->where('status', 'active')
            ->count();

        $adEvents = DB::table('ad_delivery_events')
            ->whereBetween('occurred_at', [$startUtc, $endUtc])
            ->selectRaw('consent_verified, event_type, COUNT(*) as total')
            ->groupBy('consent_verified', 'event_type')
            ->get();

        $adInvoicesSummary = Schema::hasTable('ad_invoices')
            ? DB::table('ad_invoices')
                ->whereBetween('billing_period_end', [$from, $to])
                ->selectRaw('status, currency, COUNT(*) as invoice_count, COALESCE(SUM(amount_minor), 0) as amount_minor, COALESCE(SUM(verified_impressions), 0) as impressions, COALESCE(SUM(verified_clicks), 0) as clicks')
                ->groupBy('status', 'currency')
                ->get()
            : collect();

        $expiringContracts = DB::table('content_rights_contracts')
            ->whereNotNull('rights_end_date')
            ->where('rights_end_date', '>=', $dhakaToday)
            ->where('rights_end_date', '<=', now('Asia/Dhaka')->addDays(60)->toDateString())
            ->orderBy('rights_end_date')
            ->limit(25)
            ->get(['id', 'licensor', 'contract_reference', 'content_type', 'content_id', 'rights_start_date', 'rights_end_date', 'status']);

        $royaltySummary = DB::table('royalty_statements')
            ->whereBetween('period', [$fromMonth, $toMonth])
            ->selectRaw('status, currency, COUNT(*) as statements, COALESCE(SUM(net_payable_minor), 0) as total_minor')
            ->groupBy('status', 'currency')
            ->get();

        $royaltyTrend = DB::table('royalty_statements')
            ->where('currency', 'BDT')
            ->whereBetween('period', [$fromMonth, $toMonth])
            ->selectRaw('period, status, COALESCE(SUM(eligible_revenue_minor), 0) as eligible_minor, COALESCE(SUM(net_payable_minor), 0) as net_payable_minor')
            ->groupBy('period', 'status')
            ->orderBy('period')
            ->get();

        $acquisitionPipeline = Schema::hasTable('content_acquisition_opportunities')
            ? DB::table('content_acquisition_opportunities')
                ->whereBetween('created_at', [$startUtc, $endUtc])
                ->selectRaw('stage, COUNT(*) as total')
                ->groupBy('stage')
                ->get()
            : collect();

        $partnerCommissions = Schema::hasTable('commercial_partners') && Schema::hasTable('commercial_partner_commissions')
            ? DB::table('commercial_partner_commissions as c')
                ->join('commercial_partners as p', 'p.id', '=', 'c.partner_id')
                ->selectRaw('COALESCE(p.display_name, p.legal_name) as partner_name, c.commission_type, c.rate_bps, c.fixed_minor, c.currency, c.status')
                ->orderBy('partner_name')
                ->get()
            : collect();

        return [
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'active_campaign_count' => $activeAdCampaignCount,
            'ad_campaigns' => $adCampaigns,
            'ad_events' => $adEvents,
            'ad_invoices_summary' => $adInvoicesSummary,
            'expiring_contracts' => $expiringContracts,
            'royalty_summary' => $royaltySummary,
            'royalty_trend' => $royaltyTrend,
            'acquisition_pipeline' => $acquisitionPipeline,
            'partner_commissions' => $partnerCommissions,
        ];
    }

    public function listDashboards(User $actor): Collection
    {
        $deptIds = Schema::hasTable('admin_department_staff')
            ? DB::table('admin_department_staff')->where('user_id', $actor->getKey())->pluck('department_id')->all()
            : [];

        return $this->repository->listDashboardViews((int) $actor->getKey(), $deptIds);
    }

    public function resolveCanonicalMetricWidget(User $actor, string $metricKey, string $from, string $to): array
    {
        $def = $this->registry->listAll()->firstWhere('metric_key', $metricKey);
        abort_unless($def !== null, 404, "Unknown canonical metric '{$metricKey}'.");

        $base = [
            'metric_key' => $def->metric_key,
            'display_name' => $def->display_name,
            'definition' => $def->definition,
            'data_source' => $def->data_source,
            'aggregation_method' => $def->aggregation_method,
            'unit' => $def->unit,
            'currency' => $def->unit === 'BDT' ? 'BDT' : null,
            'permission_name' => $def->permission_name,
            'version' => (int) ($def->version ?? 1),
            'classification' => $def->classification,
            'limitations' => $def->limitations,
            'window' => ['from' => $from, 'to' => $to, 'timezone' => 'Asia/Dhaka'],
            'freshness_at' => now('UTC')->toIso8601String(),
            'supported_visualizations' => match ($metricKey) {
                'concurrent_viewer', 'active_paid_subscriber', 'renewal_rate', 'subscriber_churn', 'revenue_churn', 'arpu', 'cac', 'clv', 'content_roi', 'advertising_cpm', 'advertising_ctr', 'playback_success_rate', 'rebuffering_ratio' => ['kpi', 'line', 'bar'],
                'audience_retention' => ['line', 'area', 'bar', 'kpi'],
                default => ['kpi', 'area', 'line', 'bar'],
            },
        ];

        if (! ExplicitPermission::allows($actor, (string) $def->permission_name)) {
            return $base + [
                'status' => 'unauthorized',
                'value' => null,
                'series' => ['categories' => [], 'values' => []],
            ];
        }

        $startUtc = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
        $endUtc = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();

        switch ($metricKey) {
            case 'qualified_view':
            case 'watch_time':
            case 'completion_rate':
                $rows = DB::table('analytics_content_daily')
                    ->whereBetween('metric_date', [$from, $to])
                    ->selectRaw('metric_date, SUM(qualified_views) as qualified_views, SUM(total_watch_seconds) as watch_seconds, SUM(completions) as completions, SUM(playback_starts) as starts')
                    ->groupBy('metric_date')
                    ->orderBy('metric_date')
                    ->get();

                $categories = $rows->pluck('metric_date')->all();
                if ($metricKey === 'qualified_view') {
                    $values = $rows->map(fn ($r) => (int) $r->qualified_views)->all();
                    $val = array_sum($values);
                } elseif ($metricKey === 'watch_time') {
                    $values = $rows->map(fn ($r) => round(((int) $r->watch_seconds) / 3600, 2))->all();
                    $val = round($rows->sum('watch_seconds') / 3600, 2);
                } else {
                    $values = $rows->map(fn ($r) => (int) $r->starts > 0 ? round(((int) $r->completions / (int) $r->starts) * 100, 2) : 0)->all();
                    $totalStarts = (int) $rows->sum('starts');
                    $val = $totalStarts > 0 ? round(((int) $rows->sum('completions') / $totalStarts) * 100, 2) : null;
                }

                return $base + [
                    'status' => $val === null && $categories === [] ? 'unavailable' : 'ready',
                    'value' => $val,
                    'series' => ['categories' => $categories, 'values' => $values],
                ];

            case 'audience_retention':
                $buckets = DB::table('analytics_content_retention_daily')
                    ->whereBetween('metric_date', [$from, $to])
                    ->selectRaw('bucket_index, MIN(bucket_start_sec) as bucket_start_sec, SUM(watch_seconds) as watch_sec')
                    ->groupBy('bucket_index')
                    ->orderBy('bucket_index')
                    ->limit(60)
                    ->get();
                $reachByBucket = DB::table('analytics_retention_viewer_reach')
                    ->whereBetween('metric_date', [$from, $to])
                    ->selectRaw('bucket_index, COUNT(DISTINCT viewer_key) as viewers')
                    ->groupBy('bucket_index')
                    ->pluck('viewers', 'bucket_index');
                $baseline = (int) ($reachByBucket->max() ?? 0);
                if ($baseline === 0 || $buckets->isEmpty()) {
                    return $base + ['status' => 'unavailable', 'value' => null, 'series' => ['categories' => [], 'values' => []]];
                }
                $categories = $buckets->map(fn ($b) => "{$b->bucket_start_sec}s")->all();
                $values = $buckets->map(fn ($b) => round(((int) ($reachByBucket[$b->bucket_index] ?? 0) / $baseline) * 100, 2))->all();
                $midIdx = min(count($values) - 1, 3);

                return $base + [
                    'status' => 'ready',
                    'value' => $values[$midIdx] ?? $values[0],
                    'series' => ['categories' => $categories, 'values' => $values],
                ];

            case 'unique_viewer':
                $rows = DB::table('analytics_daily_viewer_uniques')
                    ->whereBetween('metric_date', [$from, $to])
                    ->selectRaw('metric_date, COUNT(DISTINCT viewer_key) as unique_viewers')
                    ->groupBy('metric_date')
                    ->orderBy('metric_date')
                    ->get();
                $identityAnalysis = app(ViewerIdentityPolicy::class)->analyzeDistinctViewers('analytics_daily_viewer_uniques', $from, $to);

                if ($rows->isEmpty()) {
                    return $base + [
                        'status' => 'unavailable',
                        'value' => null,
                        'identity_continuity' => $identityAnalysis['identity_continuity'],
                        'series' => ['categories' => [], 'values' => []],
                    ];
                }

                return $base + [
                    'status' => $identityAnalysis['status'],
                    'value' => $identityAnalysis['distinct_viewers'],
                    'identity_continuity' => $identityAnalysis['identity_continuity'],
                    'boundary_cutoff_date' => $identityAnalysis['boundary_cutoff_date'],
                    'explanation' => $identityAnalysis['explanation'],
                    'series' => [
                        'categories' => $rows->pluck('metric_date')->all(),
                        'values' => $rows->map(fn ($r) => (int) $r->unique_viewers)->all(),
                    ],
                ];

            case 'net_collected_revenue':
                $payRows = DB::table('verified_payments')
                    ->whereNotNull('fulfilled_at')
                    ->whereBetween('fulfilled_at', [$startUtc, $endUtc])
                    ->where('currency', 'BDT')
                    ->selectRaw("DATE(CONVERT_TZ(fulfilled_at, '+00:00', '+06:00')) as d, SUM(amount_minor) as gross_minor")
                    ->groupBy('d')
                    ->orderBy('d')
                    ->pluck('gross_minor', 'd')
                    ->all();
                $refRows = DB::table('refund_requests')
                    ->where('status', 'succeeded')
                    ->whereBetween('executed_at', [$startUtc, $endUtc])
                    ->where('currency', 'BDT')
                    ->selectRaw("DATE(CONVERT_TZ(executed_at, '+00:00', '+06:00')) as d, SUM(amount_minor) as ref_minor")
                    ->groupBy('d')
                    ->pluck('ref_minor', 'd')
                    ->all();

                $dates = collect(array_keys($payRows))->merge(array_keys($refRows))->unique()->sort()->values()->all();
                $netValues = array_map(fn (string $d): float => round((((int) ($payRows[$d] ?? 0)) - ((int) ($refRows[$d] ?? 0))) / 100, 2), $dates);
                $netTotalMinor = array_sum($payRows) - array_sum($refRows);

                return $base + [
                    'status' => 'ready',
                    'value' => round($netTotalMinor / 100, 2),
                    'value_minor' => $netTotalMinor,
                    'series' => ['categories' => $dates, 'values' => $netValues],
                ];

            case 'recognized_revenue':
                $glRows = DB::table('finance_gl_entries')
                    ->whereBetween('entry_date', [$from, $to])
                    ->where('currency', 'BDT')
                    ->whereIn('account_code', ['4000', '4100', '4200'])
                    ->selectRaw('entry_date, (COALESCE(SUM(credit_minor), 0) - COALESCE(SUM(debit_minor), 0)) as rec_minor')
                    ->groupBy('entry_date')
                    ->orderBy('entry_date')
                    ->get();
                $totalMinor = (int) $glRows->sum('rec_minor');

                return $base + [
                    'status' => $glRows->isEmpty() ? 'unavailable' : 'ready',
                    'value' => $glRows->isEmpty() ? null : round($totalMinor / 100, 2),
                    'value_minor' => $glRows->isEmpty() ? null : $totalMinor,
                    'series' => [
                        'categories' => $glRows->pluck('entry_date')->all(),
                        'values' => $glRows->map(fn ($r) => round(((int) $r->rec_minor) / 100, 2))->all(),
                    ],
                ];

            case 'settled_revenue':
                $setRows = DB::table('finance_settlement_lines as line')
                    ->join('finance_settlement_batches as batch', 'batch.id', '=', 'line.batch_id')
                    ->where('batch.status', 'posted')
                    ->where('line.currency', 'BDT')
                    ->where('line.match_status', 'matched')
                    ->whereNotNull('line.settled_at')
                    ->whereBetween('line.settled_at', [$startUtc, $endUtc])
                    ->selectRaw("DATE(CONVERT_TZ(line.settled_at, '+00:00', '+06:00')) as d, SUM(line.net_minor) as net_minor")
                    ->groupBy('d')
                    ->orderBy('d')
                    ->get();
                $totalMinor = (int) $setRows->sum('net_minor');

                return $base + [
                    'status' => $setRows->isEmpty() ? 'unavailable' : 'ready',
                    'value' => $setRows->isEmpty() ? null : round($totalMinor / 100, 2),
                    'value_minor' => $setRows->isEmpty() ? null : $totalMinor,
                    'series' => [
                        'categories' => $setRows->pluck('d')->all(),
                        'values' => $setRows->map(fn ($r) => round(((int) $r->net_minor) / 100, 2))->all(),
                    ],
                ];

            case 'active_paid_subscriber':
                $subIntel = $this->subscriptionIntelligence($from, $to);
                $val = $subIntel['summary']['active_paid_unique_users'];
                $growth = collect($subIntel['daily_growth'] ?? []);

                return $base + [
                    'status' => 'ready',
                    'value' => $val,
                    'series' => [
                        'categories' => $growth->isNotEmpty() ? $growth->pluck('metric_date')->all() : [$to],
                        'values' => $growth->isNotEmpty() ? $growth->map(fn ($r) => (int) ($r->paid_starts ?? 0))->all() : [$val],
                    ],
                ];

            case 'renewal_rate':
            case 'subscriber_churn':
                $subIntel = $this->subscriptionIntelligence($from, $to);
                $subs = $subIntel['summary'];
                $val = $metricKey === 'renewal_rate' ? $subs['renewal_rate_pct'] : $subs['churn_rate_pct'];
                $cohorts = collect($subIntel['cohort_retention_matrix'] ?? []);

                return $base + [
                    'status' => $val === null ? 'unavailable' : 'ready',
                    'value' => $val,
                    'series' => [
                        'categories' => $cohorts->isNotEmpty() ? $cohorts->pluck('cohort_month')->all() : [$to],
                        'values' => $cohorts->isNotEmpty()
                            ? $cohorts->map(fn ($c) => $metricKey === 'renewal_rate'
                                ? ($c->months[1]['retention_pct'] ?? $c->months[0]['retention_pct'] ?? 0)
                                : max(0, 100 - ($c->months[1]['retention_pct'] ?? $c->months[0]['retention_pct'] ?? 100)))->all()
                            : ($val !== null ? [$val] : []),
                    ],
                ];

            case 'arpu':
                $subIntel = $this->subscriptionIntelligence($from, $to);
                $val = $subIntel['summary']['arpu_minor'] !== null ? round($subIntel['summary']['arpu_minor'] / 100, 2) : null;
                $arpuTrend = collect($subIntel['arpu_trend'] ?? []);

                return $base + [
                    'status' => $val === null ? 'unavailable' : 'ready',
                    'value' => $val,
                    'value_minor' => $subIntel['summary']['arpu_minor'],
                    'series' => [
                        'categories' => $arpuTrend->isNotEmpty() ? $arpuTrend->pluck('month')->all() : [$to],
                        'values' => $arpuTrend->isNotEmpty() ? $arpuTrend->map(fn ($r) => round(((int) ($r['arpu_minor'] ?? 0)) / 100, 2))->all() : ($val !== null ? [$val] : []),
                    ],
                ];

            case 'revenue_churn':
                $windowDays = max(1, (int) Carbon::parse($from, 'Asia/Dhaka')->diffInDays(Carbon::parse($to, 'Asia/Dhaka')) + 1);
                $prevStartUtc = Carbon::parse($from, 'Asia/Dhaka')->subDays($windowDays)->startOfDay()->utc()->toDateTimeString();
                $prevEndUtc = Carbon::parse($from, 'Asia/Dhaka')->subDay()->endOfDay()->utc()->toDateTimeString();
                $priorSubMinor = (int) DB::table('verified_payments')
                    ->where('currency', 'BDT')
                    ->where('purchase_type', 'subscription')
                    ->whereNotNull('fulfilled_at')
                    ->whereBetween('fulfilled_at', [$prevStartUtc, $prevEndUtc])
                    ->sum('amount_minor');
                $currRefRows = DB::table('refund_requests as rr')
                    ->join('verified_payments as vp', 'vp.id', '=', 'rr.verified_payment_id')
                    ->where('rr.status', 'succeeded')
                    ->where('vp.currency', 'BDT')
                    ->where('vp.purchase_type', 'subscription')
                    ->whereBetween('rr.executed_at', [$startUtc, $endUtc])
                    ->selectRaw("DATE(CONVERT_TZ(rr.executed_at, '+00:00', '+06:00')) as d, SUM(rr.amount_minor) as ref_minor")
                    ->groupBy('d')
                    ->orderBy('d')
                    ->get();
                $refTotal = (int) $currRefRows->sum('ref_minor');
                if ($priorSubMinor <= 0) {
                    return $base + ['status' => 'unavailable', 'value' => null, 'series' => ['categories' => [], 'values' => []]];
                }
                $val = round(($refTotal / $priorSubMinor) * 100, 2);

                return $base + [
                    'status' => 'ready',
                    'value' => $val,
                    'series' => [
                        'categories' => $currRefRows->isNotEmpty() ? $currRefRows->pluck('d')->all() : [$to],
                        'values' => $currRefRows->isNotEmpty() ? $currRefRows->map(fn ($r) => round(((int) $r->ref_minor / $priorSubMinor) * 100, 2))->all() : [$val],
                    ],
                ];

            case 'cac':
                $exec = app(\App\Contracts\Services\ExecutiveAnalyticsServiceInterface::class)->overview(substr($to, 0, 7));
                $cacMinor = $exec['unit_economics']['cac_estimate_minor'] ?? null;

                return $base + [
                    'status' => $cacMinor === null ? 'unavailable' : 'ready',
                    'value' => $cacMinor !== null ? round($cacMinor / 100, 2) : null,
                    'value_minor' => $cacMinor,
                    'series' => ['categories' => [substr($to, 0, 7)], 'values' => $cacMinor !== null ? [round($cacMinor / 100, 2)] : []],
                ];

            case 'clv':
                $exec = app(\App\Contracts\Services\ExecutiveAnalyticsServiceInterface::class)->overview(substr($to, 0, 7));
                $clvMinor = $exec['unit_economics']['clv_estimate_minor'] ?? null;

                return $base + [
                    'status' => $clvMinor === null ? 'unavailable' : 'ready',
                    'value' => $clvMinor !== null ? round($clvMinor / 100, 2) : null,
                    'value_minor' => $clvMinor,
                    'series' => ['categories' => [substr($to, 0, 7)], 'values' => $clvMinor !== null ? [round($clvMinor / 100, 2)] : []],
                ];

            case 'content_profitability':
            case 'content_roi':
                $prof = $this->contentProfitability(substr($to, 0, 7));
                $items = collect($prof['items'] ?? []);
                if ($items->isEmpty()) {
                    return $base + ['status' => 'unavailable', 'value' => null, 'series' => ['categories' => [], 'values' => []]];
                }
                $topItems = $items->take(10);
                if ($metricKey === 'content_profitability') {
                    $totalProfitMinor = (int) $items->sum('contribution_profit_minor');

                    return $base + [
                        'status' => 'ready',
                        'value' => round($totalProfitMinor / 100, 2),
                        'value_minor' => $totalProfitMinor,
                        'series' => [
                            'categories' => $topItems->pluck('title')->all(),
                            'values' => $topItems->map(fn ($i) => round(((int) $i['contribution_profit_minor']) / 100, 2))->all(),
                        ],
                    ];
                }
                $totalRevMinor = (int) $items->sum('revenue_minor');
                $totalCostMinor = (int) $items->sum('total_cost_minor');
                if ($totalCostMinor <= 0) {
                    return $base + ['status' => 'unavailable', 'value' => null, 'series' => ['categories' => [], 'values' => []]];
                }
                $roi = round((($totalRevMinor - $totalCostMinor) / $totalCostMinor) * 100, 2);

                return $base + [
                    'status' => 'ready',
                    'value' => $roi,
                    'series' => [
                        'categories' => $topItems->pluck('title')->all(),
                        'values' => $topItems->map(fn ($i) => $i['roi_pct'] ?? 0)->all(),
                    ],
                ];

            case 'advertising_cpm':
            case 'advertising_ctr':
                $invMinor = Schema::hasTable('ad_invoices')
                    ? (int) DB::table('ad_invoices')
                        ->where('currency', 'BDT')
                        ->whereIn('status', ['issued', 'paid'])
                        ->whereBetween('billing_period_end', [$from, $to])
                        ->sum('amount_minor')
                    : 0;
                $adRows = DB::table('ad_delivery_events')
                    ->where('consent_verified', true)
                    ->whereBetween('occurred_at', [$startUtc, $endUtc])
                    ->selectRaw("DATE(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as d, SUM(CASE WHEN event_type='impression' THEN 1 ELSE 0 END) as imps, SUM(CASE WHEN event_type='click' THEN 1 ELSE 0 END) as clicks")
                    ->groupBy('d')
                    ->orderBy('d')
                    ->get();
                $totImps = (int) $adRows->sum('imps');
                $totClicks = (int) $adRows->sum('clicks');
                if ($totImps <= 0) {
                    return $base + ['status' => 'unavailable', 'value' => null, 'series' => ['categories' => [], 'values' => []]];
                }
                if ($metricKey === 'advertising_ctr') {
                    $val = round(($totClicks / $totImps) * 100, 2);

                    return $base + [
                        'status' => 'ready',
                        'value' => $val,
                        'series' => [
                            'categories' => $adRows->pluck('d')->all(),
                            'values' => $adRows->map(fn ($r) => (int) $r->imps > 0 ? round(((int) $r->clicks / (int) $r->imps) * 100, 2) : 0)->all(),
                        ],
                    ];
                }
                $cpmMinor = (int) round(($invMinor / $totImps) * 1000);

                return $base + [
                    'status' => 'ready',
                    'value' => round($cpmMinor / 100, 2),
                    'value_minor' => $cpmMinor,
                    'series' => [
                        'categories' => $adRows->pluck('d')->all(),
                        'values' => $adRows->map(fn ($r) => (int) $r->imps)->all(),
                    ],
                ];

            case 'concurrent_viewer':
                $streamData = $this->streamingAndInfraIntelligence(24, $from, $to);
                $active = (int) ($streamData['summary']['total_concurrent_viewers'] ?? 0);
                $hourly = collect($streamData['hourly_concurrency'] ?? []);

                return $base + [
                    'status' => 'ready',
                    'value' => $active,
                    'series' => [
                        'categories' => $hourly->isNotEmpty() ? $hourly->pluck('hour_bucket')->all() : [now('Asia/Dhaka')->format('H:i')],
                        'values' => $hourly->isNotEmpty() ? $hourly->pluck('concurrent_viewers')->map(fn ($v) => (int) $v)->all() : [$active],
                    ],
                ];

            case 'playback_success_rate':
                $qoeSessions = DB::table('analytics_events')
                    ->where('event_category', 'playback')
                    ->whereNotNull('playback_session_id')
                    ->whereBetween('occurred_at', [$startUtc, $endUtc])
                    ->selectRaw("DATE(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as d,
                        COUNT(DISTINCT CASE WHEN event_type IN ('playback_requested', 'playback_started', 'playback_error') THEN playback_session_id END) as attempted_sessions,
                        COUNT(DISTINCT CASE WHEN event_type = 'playback_started' THEN playback_session_id END) as started_sessions")
                    ->groupBy('d')
                    ->orderBy('d')
                    ->get();

                if ($qoeSessions->isEmpty()) {
                    return $base + ['status' => 'unavailable', 'value' => null, 'series' => ['categories' => [], 'values' => []]];
                }

                $values = $qoeSessions->map(fn ($r) => ((int) $r->attempted_sessions) > 0
                    ? round(((int) $r->started_sessions / (int) $r->attempted_sessions) * 100, 2)
                    : 0)->all();
                $totAttempted = (int) $qoeSessions->sum('attempted_sessions');
                $val = $totAttempted > 0 ? round(((int) $qoeSessions->sum('started_sessions') / $totAttempted) * 100, 2) : null;

                return $base + [
                    'status' => $val === null ? 'unavailable' : 'ready',
                    'value' => $val,
                    'series' => ['categories' => $qoeSessions->pluck('d')->all(), 'values' => $values],
                ];

            case 'rebuffering_ratio':
                $qoe = DB::table('analytics_events')
                    ->where('event_category', 'playback')
                    ->whereBetween('occurred_at', [$startUtc, $endUtc])
                    ->selectRaw("DATE(CONVERT_TZ(occurred_at, '+00:00', '+06:00')) as d, COALESCE(SUM(buffer_ms), 0) as buf_ms, COALESCE(SUM(watched_seconds), 0) as watch_sec")
                    ->groupBy('d')
                    ->orderBy('d')
                    ->get();

                if ($qoe->isEmpty()) {
                    return $base + ['status' => 'unavailable', 'value' => null, 'series' => ['categories' => [], 'values' => []]];
                }

                $values = $qoe->map(fn ($r) => (((int) $r->watch_sec * 1000) + (int) $r->buf_ms) > 0 ? round((int) $r->buf_ms / (((int) $r->watch_sec * 1000) + (int) $r->buf_ms) * 100, 2) : 0)->all();
                $totMs = ((int) $qoe->sum('watch_sec') * 1000) + (int) $qoe->sum('buf_ms');
                $val = $totMs > 0 ? round((int) $qoe->sum('buf_ms') / $totMs * 100, 2) : null;

                return $base + [
                    'status' => $val === null ? 'unavailable' : 'ready',
                    'value' => $val,
                    'series' => ['categories' => $qoe->pluck('d')->all(), 'values' => $values],
                ];

            default:
                return $base + [
                    'status' => 'unavailable',
                    'value' => null,
                    'series' => ['categories' => [], 'values' => []],
                ];
        }
    }

    public function domainSummary(User $actor, string $domain, string $from, string $to): array
    {
        return app(EnterpriseDomainAndEntityAnalyticsService::class)->domainSummary($actor, $domain, $from, $to, $this);
    }

    public function entityAnalytics(User $actor, string $entityType, string $entityId, string $from, string $to): array
    {
        return app(EnterpriseDomainAndEntityAnalyticsService::class)->entityAnalytics($actor, $entityType, $entityId, $from, $to, $this);
    }

    public function storeDashboard(User $actor, array $data): object
    {
        $scope = (string) ($data['scope'] ?? 'personal');
        $departmentId = $data['department_id'] ?? null;

        if ($scope === 'department') {
            abort_if(! $departmentId, 422, 'department_id is required for department dashboards.');
            $isMember = DB::table('admin_department_staff as ds')
                ->join('admin_departments as d', 'd.id', '=', 'ds.department_id')
                ->where('ds.user_id', $actor->getKey())
                ->where('ds.department_id', $departmentId)
                ->where('d.is_active', true)
                ->exists();
            $isSuper = ExplicitPermission::hasGlobalOverride($actor);
            abort_unless(ExplicitPermission::isAccountEligible($actor) && ($isMember || $isSuper), 403, 'You are not authorized to create a dashboard for another department.');
        }

        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertDashboardView([
            'id' => $id,
            'name' => trim($data['name']),
            'scope' => $scope,
            'department_id' => $scope === 'department' ? $departmentId : null,
            'owner_id' => $actor->getKey(),
            'widgets' => json_encode($data['widgets']),
            'filters' => isset($data['filters']) ? json_encode($data['filters']) : null,
            'is_default' => (bool) ($data['is_default'] ?? false),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'analytics.custom_dashboard.created', 'analytics_dashboard_view', $id, null, ['scope' => $scope, 'department_id' => $departmentId]);

        return $this->repository->findDashboardView($id);
    }

    public function updateDashboard(User $actor, string $id, array $data): object
    {
        $existing = $this->repository->findDashboardView($id);
        abort_unless($existing !== null && (int) $existing->owner_id === (int) $actor->getKey(), 404, 'Custom dashboard not found or not owned by you.');

        $scope = (string) ($data['scope'] ?? $existing->scope ?? 'personal');
        $departmentId = $data['department_id'] ?? $existing->department_id ?? null;

        if ($scope === 'department') {
            abort_if(! $departmentId, 422, 'department_id is required for department dashboards.');
            $isMember = DB::table('admin_department_staff as ds')
                ->join('admin_departments as d', 'd.id', '=', 'ds.department_id')
                ->where('ds.user_id', $actor->getKey())
                ->where('ds.department_id', $departmentId)
                ->where('d.is_active', true)
                ->exists();
            $isSuper = ExplicitPermission::hasGlobalOverride($actor);
            abort_unless(ExplicitPermission::isAccountEligible($actor) && ($isMember || $isSuper), 403, 'You are not authorized to assign a dashboard to another department.');
        }

        $updated = $this->repository->updateDashboardView($id, (int) $actor->getKey(), [
            'name' => trim($data['name']),
            'scope' => $scope,
            'department_id' => $scope === 'department' ? $departmentId : null,
            'widgets' => json_encode($data['widgets']),
            'filters' => isset($data['filters']) ? json_encode($data['filters']) : null,
            'is_default' => (bool) ($data['is_default'] ?? $existing->is_default ?? false),
            'updated_at' => now('UTC'),
        ]);
        abort_unless($updated > 0, 404, 'Custom dashboard not found or not owned by you.');
        $this->audit->record($actor, 'analytics.custom_dashboard.updated', 'analytics_dashboard_view', $id, null, ['scope' => $scope, 'department_id' => $departmentId]);

        return $this->repository->findDashboardView($id);
    }

    public function deleteDashboard(User $actor, string $id): void
    {
        $deleted = $this->repository->deleteDashboardView($id, (int) $actor->getKey());
        abort_unless($deleted > 0, 404, 'Custom dashboard not found or not owned by you.');
        $this->audit->record($actor, 'analytics.custom_dashboard.deleted', 'analytics_dashboard_view', $id);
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
