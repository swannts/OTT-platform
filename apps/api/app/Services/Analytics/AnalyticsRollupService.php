<?php

namespace App\Services\Analytics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class AnalyticsRollupService
{
    public function runIncremental(int $batchSize = 1000): array
    {
        $runId = (string) Str::uuid7();
        $startedAt = now('UTC');

        DB::table('analytics_aggregation_runs')->insert([
            'id' => $runId,
            'job_name' => 'analytics:rollup',
            'window_start' => $startedAt->copy()->subHours(24),
            'window_end' => $startedAt,
            'status' => 'running',
            'events_processed' => 0,
            'started_at' => $startedAt,
            'created_at' => $startedAt,
            'updated_at' => $startedAt,
        ]);

        try {
            $events = DB::table('analytics_events')
                ->whereNull('processed_at')
                ->orderBy('occurred_at')
                ->limit($batchSize)
                ->get();

            if ($events->isEmpty()) {
                $finishedAt = now('UTC');
                DB::table('analytics_aggregation_runs')->where('id', $runId)->update([
                    'status' => 'completed',
                    'events_processed' => 0,
                    'finished_at' => $finishedAt,
                    'updated_at' => $finishedAt,
                ]);

                return ['run_id' => $runId, 'events_processed' => 0];
            }

            $dailyAggregates = [];
            $retentionAggregates = [];
            $eventIds = [];
            $seenHeartbeatPositions = [];

            foreach ($events as $event) {
                $eventIds[] = $event->id;
                if (empty($event->content_type) || empty($event->content_id)) {
                    continue;
                }

                $dhakaDate = Carbon::parse((string) $event->occurred_at, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
                $dailyKey = "{$dhakaDate}|{$event->content_type}|{$event->content_id}";
                if (! isset($dailyAggregates[$dailyKey])) {
                    $dailyAggregates[$dailyKey] = [
                        'metric_date' => $dhakaDate,
                        'content_type' => (string) $event->content_type,
                        'content_id' => (int) $event->content_id,
                        'impressions' => 0,
                        'detail_visits' => 0,
                        'playback_requests' => 0,
                        'playback_starts' => 0,
                        'qualified_views' => 0,
                        'viewers' => [],
                        'total_watch_seconds' => 0,
                        'completions' => 0,
                        'early_abandonments' => 0,
                        'watchlist_adds' => 0,
                        'favorites' => 0,
                        'playback_errors' => 0,
                        'ppv_conversions' => 0,
                        'subscription_conversions' => 0,
                    ];
                }

                $agg = &$dailyAggregates[$dailyKey];
                $agg['viewers'][(string) $event->viewer_key] = true;

                match ($event->event_type) {
                    'content_impression' => $agg['impressions']++,
                    'content_detail_viewed' => $agg['detail_visits']++,
                    'playback_requested' => $agg['playback_requests']++,
                    'playback_started' => $agg['playback_starts']++,
                    'playback_completed' => $agg['completions']++,
                    'content_watchlisted' => $agg['watchlist_adds']++,
                    'content_favorited' => $agg['favorites']++,
                    'playback_error' => $agg['playback_errors']++,
                    default => null,
                };

                if ($event->event_type === 'playback_heartbeat' && $event->watched_seconds !== null) {
                    $sessionKey = ($event->playback_session_id ?: $event->viewer_key).':'.(int) ($event->position_seconds ?? 0);
                    if (! isset($seenHeartbeatPositions[$sessionKey])) {
                        $seenHeartbeatPositions[$sessionKey] = true;
                        $watched = min(300, max(0, (int) $event->watched_seconds));
                        $agg['total_watch_seconds'] += $watched;
                        if ($watched >= 30) {
                            $agg['qualified_views']++;
                        }
                    }
                }

                if ($event->position_seconds !== null && in_array($event->event_type, ['playback_heartbeat', 'playback_seeked', 'playback_ended'], true)) {
                    $bucketSec = 10;
                    $pos = max(0, (int) $event->position_seconds);
                    $bucketIndex = (int) floor($pos / $bucketSec);
                    $mediaVersion = (string) ($event->media_version ?: 'v1');
                    $retKey = "{$event->content_type}|{$event->content_id}|{$mediaVersion}|{$bucketIndex}";
                    if (! isset($retentionAggregates[$retKey])) {
                        $retentionAggregates[$retKey] = [
                            'content_type' => (string) $event->content_type,
                            'content_id' => (int) $event->content_id,
                            'media_version' => $mediaVersion,
                            'bucket_index' => $bucketIndex,
                            'bucket_start_sec' => $bucketIndex * $bucketSec,
                            'bucket_end_sec' => ($bucketIndex + 1) * $bucketSec,
                            'viewers_reached' => 0,
                            'watch_seconds' => 0,
                            'replay_count' => 0,
                            'seek_forward_count' => 0,
                            'seek_backward_count' => 0,
                            'abandonment_count' => 0,
                        ];
                    }
                    if ($event->event_type === 'playback_heartbeat') {
                        $retentionAggregates[$retKey]['viewers_reached']++;
                        $retentionAggregates[$retKey]['watch_seconds'] += min(300, max(0, (int) ($event->watched_seconds ?? 0)));
                    } elseif ($event->event_type === 'playback_ended') {
                        $retentionAggregates[$retKey]['abandonment_count']++;
                    } elseif ($event->event_type === 'playback_seeked') {
                        $meta = $event->metadata ? json_decode((string) $event->metadata, true) : [];
                        $fromPos = (int) ($meta['from_seconds'] ?? 0);
                        if ($pos < $fromPos) {
                            $retentionAggregates[$retKey]['seek_backward_count']++;
                            $retentionAggregates[$retKey]['replay_count']++;
                        } else {
                            $retentionAggregates[$retKey]['seek_forward_count']++;
                        }
                    }
                }
            }

            DB::transaction(function () use ($dailyAggregates, $retentionAggregates, $eventIds, $runId): void {
                $now = now('UTC');
                foreach ($dailyAggregates as $row) {
                    $existing = DB::table('analytics_content_daily')
                        ->where('metric_date', $row['metric_date'])
                        ->where('content_type', $row['content_type'])
                        ->where('content_id', $row['content_id'])
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        DB::table('analytics_content_daily')->where('id', $existing->id)->update([
                            'impressions' => (int) $existing->impressions + $row['impressions'],
                            'detail_visits' => (int) $existing->detail_visits + $row['detail_visits'],
                            'playback_requests' => (int) $existing->playback_requests + $row['playback_requests'],
                            'playback_starts' => (int) $existing->playback_starts + $row['playback_starts'],
                            'qualified_views' => (int) $existing->qualified_views + $row['qualified_views'],
                            'unique_viewers' => (int) $existing->unique_viewers + count($row['viewers']),
                            'total_watch_seconds' => (int) $existing->total_watch_seconds + $row['total_watch_seconds'],
                            'completions' => (int) $existing->completions + $row['completions'],
                            'early_abandonments' => (int) $existing->early_abandonments + $row['early_abandonments'],
                            'watchlist_adds' => (int) $existing->watchlist_adds + $row['watchlist_adds'],
                            'favorites' => (int) $existing->favorites + $row['favorites'],
                            'playback_errors' => (int) $existing->playback_errors + $row['playback_errors'],
                            'updated_at' => $now,
                        ]);
                    } else {
                        DB::table('analytics_content_daily')->insert([
                            'id' => (string) Str::uuid7(),
                            'metric_date' => $row['metric_date'],
                            'content_type' => $row['content_type'],
                            'content_id' => $row['content_id'],
                            'impressions' => $row['impressions'],
                            'detail_visits' => $row['detail_visits'],
                            'playback_requests' => $row['playback_requests'],
                            'playback_starts' => $row['playback_starts'],
                            'qualified_views' => $row['qualified_views'],
                            'unique_viewers' => count($row['viewers']),
                            'total_watch_seconds' => $row['total_watch_seconds'],
                            'completions' => $row['completions'],
                            'early_abandonments' => $row['early_abandonments'],
                            'watchlist_adds' => $row['watchlist_adds'],
                            'favorites' => $row['favorites'],
                            'playback_errors' => $row['playback_errors'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }

                foreach ($retentionAggregates as $ret) {
                    $existing = DB::table('analytics_content_retention')
                        ->where('content_type', $ret['content_type'])
                        ->where('content_id', $ret['content_id'])
                        ->where('media_version', $ret['media_version'])
                        ->where('bucket_index', $ret['bucket_index'])
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        DB::table('analytics_content_retention')->where('id', $existing->id)->update([
                            'viewers_reached' => (int) $existing->viewers_reached + $ret['viewers_reached'],
                            'watch_seconds' => (int) $existing->watch_seconds + $ret['watch_seconds'],
                            'replay_count' => (int) $existing->replay_count + $ret['replay_count'],
                            'seek_forward_count' => (int) $existing->seek_forward_count + $ret['seek_forward_count'],
                            'seek_backward_count' => (int) $existing->seek_backward_count + $ret['seek_backward_count'],
                            'abandonment_count' => (int) $existing->abandonment_count + $ret['abandonment_count'],
                            'updated_at' => $now,
                        ]);
                    } else {
                        DB::table('analytics_content_retention')->insert([
                            'id' => (string) Str::uuid7(),
                            ...$ret,
                            'updated_at' => $now,
                        ]);
                    }
                }

                DB::table('analytics_events')->whereIn('id', $eventIds)->update(['processed_at' => $now]);
                DB::table('analytics_aggregation_runs')->where('id', $runId)->update([
                    'status' => 'completed',
                    'events_processed' => count($eventIds),
                    'finished_at' => $now,
                    'updated_at' => $now,
                ]);
            }, 3);

            return ['run_id' => $runId, 'events_processed' => count($eventIds), 'alerts_triggered' => $this->evaluateAlertRules()];
        } catch (Throwable $e) {
            DB::table('analytics_aggregation_runs')->where('id', $runId)->update([
                'status' => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
                'finished_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            throw $e;
        }
    }

    public function evaluateAlertRules(): int
    {
        $rules = DB::table('analytics_alert_rules')->where('is_active', true)->get();
        if ($rules->isEmpty()) {
            return 0;
        }

        $now = now('UTC');
        $triggered = 0;

        foreach ($rules as $rule) {
            $cooldownSince = $now->copy()->subMinutes((int) $rule->cooldown_minutes);
            $recentExists = DB::table('analytics_alert_events')
                ->where('rule_id', $rule->id)
                ->where('triggered_at', '>=', $cooldownSince)
                ->exists();
            if ($recentExists) {
                continue;
            }

            $observed = match ($rule->metric_key) {
                'failed_jobs' => DB::table('failed_jobs')->count(),
                'failed_media_jobs' => DB::table('media_processing_jobs')->where('status', 'failed')->count(),
                'open_incidents' => DB::table('operations_incidents')->whereIn('status', ['open', 'acknowledged'])->count(),
                default => null,
            };

            if ($observed === null) {
                continue;
            }

            $breachCritical = match ($rule->operator) {
                'lt' => $observed < (int) $rule->critical_threshold,
                'lte' => $observed <= (int) $rule->critical_threshold,
                'gt' => $observed > (int) $rule->critical_threshold,
                default => $observed >= (int) $rule->critical_threshold,
            };
            $breachWarning = match ($rule->operator) {
                'lt' => $observed < (int) $rule->warning_threshold,
                'lte' => $observed <= (int) $rule->warning_threshold,
                'gt' => $observed > (int) $rule->warning_threshold,
                default => $observed >= (int) $rule->warning_threshold,
            };

            if (! $breachCritical && ! $breachWarning) {
                continue;
            }

            DB::table('analytics_alert_events')->insert([
                'id' => (string) Str::uuid7(),
                'rule_id' => $rule->id,
                'severity' => $breachCritical ? 'critical' : 'warning',
                'metric_key' => $rule->metric_key,
                'observed_value' => $observed,
                'threshold_value' => $breachCritical ? (int) $rule->critical_threshold : (int) $rule->warning_threshold,
                'status' => 'open',
                'triggered_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $triggered++;
        }

        return $triggered;
    }
}
