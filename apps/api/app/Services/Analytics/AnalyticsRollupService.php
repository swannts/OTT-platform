<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AnalyticsRollupService
{
    private const BUCKET_SECONDS = 30;
    private const QUALIFIED_VIEW_SECONDS = 30;
    private const MAX_CONTINUOUS_STEP_SECONDS = 90;

    public function runIncremental(int $batchSize = 1000): array
    {
        $lock = Cache::lock('analytics:rollup:incremental', 120);
        if (! $lock->get()) {
            return ['status' => 'skipped_locked', 'events_processed' => 0];
        }

        $startedAt = now('UTC');
        $claimToken = (string) Str::uuid7();

        try {
            // Recover stale unclaimed/abandoned claims older than 10 minutes
            DB::table('analytics_events')
                ->whereNull('processed_at')
                ->whereNotNull('claim_token')
                ->where('claimed_at', '<', $startedAt->copy()->subMinutes(10))
                ->update(['claim_token' => null, 'claimed_at' => null]);

            $ids = DB::table('analytics_events')
                ->whereNull('processed_at')
                ->whereNull('claim_token')
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->limit($batchSize)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                $runId = DB::table('analytics_aggregation_runs')->insertGetId([
                    'job_name' => 'analytics_rollup_incremental',
                    'window_start' => $startedAt,
                    'window_end' => $startedAt,
                    'status' => 'completed',
                    'events_processed' => 0,
                    'lock_owner' => $claimToken,
                    'started_at' => $startedAt,
                    'finished_at' => now('UTC'),
                    'created_at' => $startedAt,
                    'updated_at' => $startedAt,
                ]);

                return ['run_id' => $runId, 'status' => 'completed', 'events_processed' => 0];
            }

            DB::table('analytics_events')
                ->whereIn('id', $ids)
                ->whereNull('processed_at')
                ->whereNull('claim_token')
                ->update([
                    'claim_token' => $claimToken,
                    'claimed_at' => $startedAt,
                ]);

            $events = DB::table('analytics_events')
                ->where('claim_token', $claimToken)
                ->whereNull('processed_at')
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get();

            if ($events->isEmpty()) {
                return ['status' => 'completed', 'events_processed' => 0];
            }

            $runId = DB::table('analytics_aggregation_runs')->insertGetId([
                'job_name' => 'analytics_rollup_incremental',
                'window_start' => $events->first()->occurred_at,
                'window_end' => $events->last()->occurred_at,
                'status' => 'running',
                'events_processed' => 0,
                'lock_owner' => $claimToken,
                'started_at' => $startedAt,
                'created_at' => $startedAt,
                'updated_at' => $startedAt,
            ]);

            $processedCount = $this->processEventCollection($events, $claimToken);

            DB::table('analytics_aggregation_runs')->where('id', $runId)->update([
                'status' => 'completed',
                'events_processed' => $processedCount,
                'finished_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            return [
                'run_id' => $runId,
                'status' => 'completed',
                'events_processed' => $processedCount,
            ];
        } catch (\Throwable $e) {
            DB::table('analytics_events')
                ->where('claim_token', $claimToken)
                ->whereNull('processed_at')
                ->update(['claim_token' => null, 'claimed_at' => null]);

            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Reprocess a historical Asia/Dhaka date range safely via idempotent unique tables.
     */
    public function runBackfill(string $fromDate, string $toDate, int $chunkSize = 1000): array
    {
        $fromUtc = Carbon::parse($fromDate, 'Asia/Dhaka')->startOfDay()->utc();
        $toUtc = Carbon::parse($toDate, 'Asia/Dhaka')->endOfDay()->utc();
        $startedAt = now('UTC');
        $runId = DB::table('analytics_aggregation_runs')->insertGetId([
            'job_name' => 'analytics_rollup_backfill',
            'window_start' => $fromUtc,
            'window_end' => $toUtc,
            'status' => 'running',
            'events_processed' => 0,
            'checkpoint_cursor' => 0,
            'started_at' => $startedAt,
            'created_at' => $startedAt,
            'updated_at' => $startedAt,
        ]);

        $total = 0;
        $cursorTime = $fromUtc->copy();
        while (true) {
            $batch = DB::table('analytics_events')
                ->whereBetween('occurred_at', [$cursorTime, $toUtc])
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->limit($chunkSize)
                ->get();

            if ($batch->isEmpty()) {
                break;
            }

            $total += $this->processEventCollection($batch, null);
            $lastOccurred = Carbon::parse((string) $batch->last()->occurred_at, 'UTC');
            if ($batch->count() < $chunkSize) {
                break;
            }
            $cursorTime = $lastOccurred->addSecond();
            DB::table('analytics_aggregation_runs')->where('id', $runId)->update([
                'events_processed' => $total,
                'checkpoint_cursor' => $total,
                'updated_at' => now('UTC'),
            ]);
        }

        DB::table('analytics_aggregation_runs')->where('id', $runId)->update([
            'status' => 'completed',
            'events_processed' => $total,
            'finished_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        return ['run_id' => $runId, 'status' => 'completed', 'events_processed' => $total];
    }

    private function processEventCollection(\Illuminate\Support\Collection $events, ?string $claimToken): int
    {
        $dailyCounters = [];
        $dailyViewerRows = [];
        $affectedDailyKeys = [];
        $retentionReachRows = [];
        $retentionIncrements = [];
        $affectedRetentionKeys = [];

        $sessionIds = $events->pluck('playback_session_id')->filter()->unique()->values()->all();
        $existingSessions = $sessionIds !== []
            ? DB::table('analytics_session_rollups')->whereIn('playback_session_id', $sessionIds)->get()->keyBy('playback_session_id')
            : collect();

        $sessionUpdates = [];
        $now = now('UTC');

        foreach ($events as $event) {
            if (! $event->content_type || ! $event->content_id) {
                continue;
            }

            $dhakaDate = Carbon::parse((string) $event->occurred_at, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
            $dailyKey = $dhakaDate.'|'.$event->content_type.'|'.$event->content_id;

            if (! isset($dailyCounters[$dailyKey])) {
                $dailyCounters[$dailyKey] = [
                    'metric_date' => $dhakaDate,
                    'content_type' => $event->content_type,
                    'content_id' => (int) $event->content_id,
                    'impressions' => 0,
                    'detail_visits' => 0,
                    'playback_requests' => 0,
                    'playback_starts' => 0,
                    'qualified_views' => 0,
                    'total_watch_seconds' => 0,
                    'completions' => 0,
                    'early_abandonments' => 0,
                    'watchlist_adds' => 0,
                    'favorites' => 0,
                    'playback_errors' => 0,
                ];
            }

            $viewerKey = (string) ($event->viewer_key ?: ($event->user_id ? 'user:'.$event->user_id : 'anon:unknown'));

            switch ($event->event_type) {
                case 'content_impression':
                    $dailyCounters[$dailyKey]['impressions']++;
                    break;
                case 'content_detail_viewed':
                    $dailyCounters[$dailyKey]['detail_visits']++;
                    break;
                case 'content_watchlisted':
                    $dailyCounters[$dailyKey]['watchlist_adds']++;
                    break;
                case 'content_favorited':
                    $dailyCounters[$dailyKey]['favorites']++;
                    break;
                case 'playback_requested':
                    $dailyCounters[$dailyKey]['playback_requests']++;
                    break;
                case 'playback_error':
                    $dailyCounters[$dailyKey]['playback_errors']++;
                    break;
                case 'playback_started':
                    $dailyCounters[$dailyKey]['playback_starts']++;
                    $dailyViewerRows[$dailyKey.'|'.$viewerKey] = [
                        'metric_date' => $dhakaDate,
                        'content_type' => $event->content_type,
                        'content_id' => (int) $event->content_id,
                        'viewer_key' => $viewerKey,
                        'is_authenticated' => $event->user_id !== null,
                        'created_at' => $now,
                    ];
                    $affectedDailyKeys[$dailyKey] = [$dhakaDate, (string) $event->content_type, (int) $event->content_id];
                    break;
            }

            if ($event->event_category !== 'playback' || empty($event->playback_session_id)) {
                continue;
            }

            $sid = (string) $event->playback_session_id;
            if (! isset($sessionUpdates[$sid])) {
                $existing = $existingSessions->get($sid);
                $sessionUpdates[$sid] = [
                    'playback_session_id' => $sid,
                    'user_id' => $event->user_id ? (int) $event->user_id : ($existing->user_id ?? null),
                    'viewer_key' => $viewerKey,
                    'content_type' => (string) $event->content_type,
                    'content_id' => (int) $event->content_id,
                    'media_version' => (string) ($event->media_version ?: ($existing->media_version ?? 'v1')),
                    'accumulated_watched_seconds' => (int) ($existing->accumulated_watched_seconds ?? 0),
                    'qualified_counted' => (bool) ($existing->qualified_counted ?? false),
                    'last_position_seconds' => (int) ($existing->last_position_seconds ?? 0),
                    'max_position_seconds' => (int) ($existing->max_position_seconds ?? 0),
                    'watched_intervals' => $existing && $existing->watched_intervals ? (json_decode((string) $existing->watched_intervals, true) ?: []) : [],
                    'is_paused' => (bool) ($existing->is_paused ?? false),
                    'is_buffering' => (bool) ($existing->is_buffering ?? false),
                    'completed' => (bool) ($existing->completed ?? false),
                    'abandoned' => (bool) ($existing->abandoned ?? false),
                    'last_heartbeat_at' => $existing->last_heartbeat_at ?? null,
                ];
            }

            $session = &$sessionUpdates[$sid];
            $mediaVersion = $session['media_version'];
            $pos = $event->position_seconds !== null ? max(0, (int) $event->position_seconds) : $session['last_position_seconds'];
            $bucket = (int) floor($pos / self::BUCKET_SECONDS);
            $bucketStart = $bucket * self::BUCKET_SECONDS;
            $bucketEnd = $bucketStart + self::BUCKET_SECONDS;
            $retKey = $event->content_type.'|'.$event->content_id.'|'.$mediaVersion.'|'.$bucket;

            if (! isset($retentionIncrements[$retKey])) {
                $retentionIncrements[$retKey] = [
                    'content_type' => (string) $event->content_type,
                    'content_id' => (int) $event->content_id,
                    'media_version' => $mediaVersion,
                    'bucket_index' => $bucket,
                    'bucket_start_sec' => $bucketStart,
                    'bucket_end_sec' => $bucketEnd,
                    'watch_seconds' => 0,
                    'replay_count' => 0,
                    'seek_forward_count' => 0,
                    'seek_backward_count' => 0,
                    'abandonment_count' => 0,
                ];
            }

            switch ($event->event_type) {
                case 'playback_paused':
                    $session['is_paused'] = true;
                    $session['last_position_seconds'] = $pos;
                    break;
                case 'playback_resumed':
                    $session['is_paused'] = false;
                    $session['is_buffering'] = false;
                    $session['last_position_seconds'] = $pos;
                    break;
                case 'playback_buffering_started':
                    $session['is_buffering'] = true;
                    break;
                case 'playback_buffering_ended':
                    $session['is_buffering'] = false;
                    break;
                case 'playback_seeked':
                    if ($pos > $session['last_position_seconds'] + 5) {
                        $retentionIncrements[$retKey]['seek_forward_count']++;
                    } elseif ($pos + 5 < $session['last_position_seconds']) {
                        $retentionIncrements[$retKey]['seek_backward_count']++;
                        if ($pos < $session['max_position_seconds'] - 10) {
                            $retentionIncrements[$retKey]['replay_count']++;
                        }
                    }
                    $session['last_position_seconds'] = $pos;
                    break;
                case 'playback_heartbeat':
                    if ($session['is_paused'] || $session['is_buffering']) {
                        $session['last_position_seconds'] = $pos;
                        break;
                    }

                    $prevPos = $session['last_position_seconds'];
                    $reportedStep = $event->watched_seconds !== null ? min(60, max(0, (int) $event->watched_seconds)) : 0;

                    if ($pos > $prevPos && ($pos - $prevPos) <= self::MAX_CONTINUOUS_STEP_SECONDS) {
                        $intervalStart = $prevPos;
                        $intervalEnd = $pos;
                    } elseif ($pos === $prevPos) {
                        $intervalStart = $pos;
                        $intervalEnd = $pos;
                    } elseif ($reportedStep > 0 && $pos >= $reportedStep) {
                        $intervalStart = $pos - $reportedStep;
                        $intervalEnd = $pos;
                    } else {
                        $intervalStart = $pos;
                        $intervalEnd = $pos;
                    }

                    if ($intervalEnd > $intervalStart) {
                        $prevTotal = $this->sumIntervals($session['watched_intervals']);
                        $session['watched_intervals'] = $this->mergeInterval($session['watched_intervals'], [$intervalStart, $intervalEnd]);
                        $newTotal = $this->sumIntervals($session['watched_intervals']);
                        $delta = max(0, $newTotal - $prevTotal);

                        if ($delta > 0) {
                            $session['accumulated_watched_seconds'] = $newTotal;
                            $dailyCounters[$dailyKey]['total_watch_seconds'] += $delta;
                            $retentionIncrements[$retKey]['watch_seconds'] += $delta;
                        } elseif ($pos < $session['max_position_seconds'] - 15) {
                            // Rewatching an already watched segment
                            $retentionIncrements[$retKey]['replay_count']++;
                        }
                    }

                    $session['last_position_seconds'] = $pos;
                    $session['max_position_seconds'] = max($session['max_position_seconds'], $pos);
                    $session['last_heartbeat_at'] = $event->occurred_at;

                    // Record unique viewer reach for every bucket covered by this interval
                    $reachKey = $retKey.'|'.$viewerKey;
                    $retentionReachRows[$reachKey] = [
                        'metric_date' => $dhakaDate,
                        'content_type' => (string) $event->content_type,
                        'content_id' => (int) $event->content_id,
                        'media_version' => $mediaVersion,
                        'bucket_index' => $bucket,
                        'viewer_key' => $viewerKey,
                        'created_at' => $now,
                    ];
                    $affectedRetentionKeys[$retKey] = [(string) $event->content_type, (int) $event->content_id, $mediaVersion, $bucket];

                    $dailyViewerRows[$dailyKey.'|'.$viewerKey] = [
                        'metric_date' => $dhakaDate,
                        'content_type' => $event->content_type,
                        'content_id' => (int) $event->content_id,
                        'viewer_key' => $viewerKey,
                        'is_authenticated' => $event->user_id !== null,
                        'created_at' => $now,
                    ];
                    $affectedDailyKeys[$dailyKey] = [$dhakaDate, (string) $event->content_type, (int) $event->content_id];

                    if (! $session['qualified_counted'] && $session['accumulated_watched_seconds'] >= self::QUALIFIED_VIEW_SECONDS) {
                        $session['qualified_counted'] = true;
                        $dailyCounters[$dailyKey]['qualified_views']++;
                    }
                    break;
                case 'playback_completed':
                    if (! $session['completed']) {
                        $session['completed'] = true;
                        $dailyCounters[$dailyKey]['completions']++;
                    }
                    break;
                case 'playback_ended':
                    if (! $session['completed'] && ! $session['abandoned'] && $session['accumulated_watched_seconds'] < 120) {
                        $session['abandoned'] = true;
                        $dailyCounters[$dailyKey]['early_abandonments']++;
                        $retentionIncrements[$retKey]['abandonment_count']++;
                    }
                    break;
            }
            unset($session);
        }

        DB::transaction(function () use (
            $events,
            $claimToken,
            $sessionUpdates,
            $dailyViewerRows,
            $affectedDailyKeys,
            $dailyCounters,
            $retentionReachRows,
            $retentionIncrements,
            $affectedRetentionKeys,
            $now
        ): void {
            foreach ($sessionUpdates as $sid => $sRow) {
                DB::table('analytics_session_rollups')->updateOrInsert(
                    ['playback_session_id' => $sid],
                    [
                        'user_id' => $sRow['user_id'],
                        'viewer_key' => $sRow['viewer_key'],
                        'content_type' => $sRow['content_type'],
                        'content_id' => $sRow['content_id'],
                        'media_version' => $sRow['media_version'],
                        'accumulated_watched_seconds' => $sRow['accumulated_watched_seconds'],
                        'qualified_counted' => $sRow['qualified_counted'],
                        'last_position_seconds' => $sRow['last_position_seconds'],
                        'max_position_seconds' => $sRow['max_position_seconds'],
                        'watched_intervals' => json_encode($sRow['watched_intervals']),
                        'is_paused' => $sRow['is_paused'],
                        'is_buffering' => $sRow['is_buffering'],
                        'completed' => $sRow['completed'],
                        'abandoned' => $sRow['abandoned'],
                        'last_heartbeat_at' => $sRow['last_heartbeat_at'],
                        'updated_at' => $now,
                        'created_at' => $now,
                    ]
                );
            }

            if ($dailyViewerRows !== []) {
                foreach (array_chunk(array_values($dailyViewerRows), 500) as $chunk) {
                    DB::table('analytics_daily_viewer_uniques')->insertOrIgnore($chunk);
                }
            }

            foreach ($dailyCounters as $key => $counter) {
                DB::table('analytics_content_daily')->insertOrIgnore([
                    'metric_date' => $counter['metric_date'],
                    'content_type' => $counter['content_type'],
                    'content_id' => $counter['content_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $uniqueCount = isset($affectedDailyKeys[$key])
                    ? DB::table('analytics_daily_viewer_uniques')
                        ->where('metric_date', $counter['metric_date'])
                        ->where('content_type', $counter['content_type'])
                        ->where('content_id', $counter['content_id'])
                        ->count()
                    : null;

                $updates = [
                    'impressions' => DB::raw('impressions + '.(int) $counter['impressions']),
                    'detail_visits' => DB::raw('detail_visits + '.(int) $counter['detail_visits']),
                    'playback_requests' => DB::raw('playback_requests + '.(int) $counter['playback_requests']),
                    'playback_starts' => DB::raw('playback_starts + '.(int) $counter['playback_starts']),
                    'qualified_views' => DB::raw('qualified_views + '.(int) $counter['qualified_views']),
                    'total_watch_seconds' => DB::raw('total_watch_seconds + '.(int) $counter['total_watch_seconds']),
                    'completions' => DB::raw('completions + '.(int) $counter['completions']),
                    'early_abandonments' => DB::raw('early_abandonments + '.(int) $counter['early_abandonments']),
                    'watchlist_adds' => DB::raw('watchlist_adds + '.(int) $counter['watchlist_adds']),
                    'favorites' => DB::raw('favorites + '.(int) $counter['favorites']),
                    'playback_errors' => DB::raw('playback_errors + '.(int) $counter['playback_errors']),
                    'updated_at' => $now,
                ];

                if ($uniqueCount !== null) {
                    $updates['unique_viewers'] = $uniqueCount;
                }

                DB::table('analytics_content_daily')
                    ->where('metric_date', $counter['metric_date'])
                    ->where('content_type', $counter['content_type'])
                    ->where('content_id', $counter['content_id'])
                    ->update($updates);
            }

            if ($retentionReachRows !== []) {
                foreach (array_chunk(array_values($retentionReachRows), 500) as $chunk) {
                    DB::table('analytics_retention_viewer_reach')->insertOrIgnore($chunk);
                }
            }

            foreach ($retentionIncrements as $key => $ret) {
                DB::table('analytics_content_retention')->insertOrIgnore([
                    'content_type' => $ret['content_type'],
                    'content_id' => $ret['content_id'],
                    'media_version' => $ret['media_version'],
                    'bucket_index' => $ret['bucket_index'],
                    'bucket_start_sec' => $ret['bucket_start_sec'],
                    'bucket_end_sec' => $ret['bucket_end_sec'],
                    'updated_at' => $now,
                ]);

                $distinctReach = isset($affectedRetentionKeys[$key])
                    ? DB::table('analytics_retention_viewer_reach')
                        ->where('content_type', $ret['content_type'])
                        ->where('content_id', $ret['content_id'])
                        ->where('media_version', $ret['media_version'])
                        ->where('bucket_index', $ret['bucket_index'])
                        ->count()
                    : null;

                $retUpdates = [
                    'watch_seconds' => DB::raw('watch_seconds + '.(int) $ret['watch_seconds']),
                    'replay_count' => DB::raw('replay_count + '.(int) $ret['replay_count']),
                    'seek_forward_count' => DB::raw('seek_forward_count + '.(int) $ret['seek_forward_count']),
                    'seek_backward_count' => DB::raw('seek_backward_count + '.(int) $ret['seek_backward_count']),
                    'abandonment_count' => DB::raw('abandonment_count + '.(int) $ret['abandonment_count']),
                    'updated_at' => $now,
                ];

                if ($distinctReach !== null) {
                    $retUpdates['viewers_reached'] = $distinctReach;
                }

                DB::table('analytics_content_retention')
                    ->where('content_type', $ret['content_type'])
                    ->where('content_id', $ret['content_id'])
                    ->where('media_version', $ret['media_version'])
                    ->where('bucket_index', $ret['bucket_index'])
                    ->update($retUpdates);
            }

            if ($claimToken !== null) {
                DB::table('analytics_events')
                    ->whereIn('id', $events->pluck('id')->all())
                    ->where('claim_token', $claimToken)
                    ->update(['processed_at' => $now, 'claim_token' => null]);
            }
        });

        return $events->count();
    }

    /**
     * @param list<array{0: int, 1: int}> $intervals
     * @param array{0: int, 1: int} $newInterval
     * @return list<array{0: int, 1: int}>
     */
    private function mergeInterval(array $intervals, array $newInterval): array
    {
        $intervals[] = $newInterval;
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($intervals as $interval) {
            if ($merged === [] || $merged[count($merged) - 1][1] < $interval[0]) {
                $merged[] = $interval;
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $interval[1]);
            }
        }

        return $merged;
    }

    /**
     * @param list<array{0: int, 1: int}> $intervals
     */
    private function sumIntervals(array $intervals): int
    {
        $sum = 0;
        foreach ($intervals as $interval) {
            $sum += max(0, (int) $interval[1] - (int) $interval[0]);
        }

        return $sum;
    }
}
