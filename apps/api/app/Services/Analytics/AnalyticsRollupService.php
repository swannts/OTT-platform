<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AnalyticsRollupService
{
    private const BUCKET_SECONDS = 30;
    private const QUALIFIED_VIEW_SECONDS = 30;
    private const MAX_CONTINUOUS_STEP_SECONDS = 90;
    private const MAX_PLAYBACK_SPEED = 2.5;

    public function runIncremental(int $batchSize = 1000): array
    {
        $lease = $this->acquireProcessingLease();
        if ($lease === null) {
            return ['status' => 'skipped_locked', 'events_processed' => 0];
        }

        $startedAt = now('UTC');
        $claimToken = (string) Str::uuid7();

        try {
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

            $runId = (string) Str::uuid7();

            if ($ids === []) {
                DB::table('analytics_aggregation_runs')->insert([
                    'id' => $runId,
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

            DB::table('analytics_aggregation_runs')->insert([
                'id' => $runId,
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

            $processedCount = $this->processEventCollection($events, $claimToken, true, $lease);

            DB::transaction(function () use ($lease, $runId, $claimToken, $processedCount): void {
                $this->assertAndRenewProcessingLease($lease);
                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->where('lock_owner', $claimToken)
                    ->where('status', 'running')
                    ->update([
                        'status' => 'completed',
                        'events_processed' => $processedCount,
                        'finished_at' => now('UTC'),
                        'updated_at' => now('UTC'),
                    ]);
            });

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
            if (isset($runId)) {
                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->where('lock_owner', $claimToken)
                    ->where('status', 'running')
                    ->update([
                        'status' => 'failed',
                        'error_message' => $e::class,
                        'finished_at' => now('UTC'),
                        'updated_at' => now('UTC'),
                    ]);
            }

            throw $e;
        } finally {
            $this->releaseProcessingLease($lease);
        }
    }

    /**
     * Durable staged historical backfill with per-batch committed checkpoints and atomic final publication.
     */
    public function runBackfill(string $fromDate, string $toDate, int $chunkSize = 1000, ?string $resumeRunId = null): array
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The analytics backfill chunk size must be greater than zero.');
        }

        $lease = $this->acquireProcessingLease();
        if ($lease === null) {
            return ['status' => 'skipped_locked', 'events_processed' => 0];
        }

        $startedAt = now('UTC');
        $lockOwner = $lease['owner'];
        $useStaging = DB::getSchemaBuilder()->hasTable('analytics_content_daily_staging')
            && DB::getSchemaBuilder()->hasTable('analytics_content_retention_daily_staging');
        $hasCustomerStaging = $useStaging && DB::getSchemaBuilder()->hasTable('analytics_customer_daily_staging');

        try {
            $fromDhaka = Carbon::parse($fromDate, 'Asia/Dhaka')->toDateString();
            $toDhaka = Carbon::parse($toDate, 'Asia/Dhaka')->toDateString();
            $fromUtc = Carbon::parse($fromDate, 'Asia/Dhaka')->startOfDay()->utc();
            $toUtc = Carbon::parse($toDate, 'Asia/Dhaka')->endOfDay()->utc();
            if ($fromDhaka > $toDhaka) {
                throw new \InvalidArgumentException('The analytics backfill start date must not be after its end date.');
            }

            $runId = $resumeRunId ?: (string) Str::uuid7();
            $lastProcessedSessionId = null;
            $total = 0;
            $prunedHistoryDetected = false;

            if ($resumeRunId !== null) {
                $existingRun = DB::table('analytics_aggregation_runs')->where('id', $resumeRunId)->first();
                if (! $existingRun || $existingRun->stage_status !== 'staging') {
                    throw new \InvalidArgumentException("Analytics backfill run [{$resumeRunId}] is not resumable.");
                }
                $lastProcessedSessionId = $existingRun->last_processed_session_id;
                $total = (int) $existingRun->events_processed;
                $prunedHistoryDetected = (bool) ($existingRun->pruned_history_detected ?? false);
                $startedAt = $existingRun->started_at ? Carbon::parse((string) $existingRun->started_at, 'UTC') : $startedAt;

                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->update([
                        'status' => 'running',
                        'lock_owner' => $lockOwner,
                        'error_message' => null,
                        'updated_at' => now('UTC'),
                    ]);
            } else {
                DB::table('analytics_aggregation_runs')->insert([
                    'id' => $runId,
                    'job_name' => 'analytics_rollup_backfill',
                    'window_start' => $fromUtc,
                    'window_end' => $toUtc,
                    'status' => 'running',
                    'stage_status' => 'staging',
                    'events_processed' => 0,
                    'checkpoint_cursor' => 0,
                    'pruned_history_detected' => false,
                    'is_authoritative' => false,
                    'lock_owner' => $lockOwner,
                    'started_at' => $startedAt,
                    'created_at' => $startedAt,
                    'updated_at' => $startedAt,
                ]);
            }

            if (! $useStaging) {
                DB::transaction(function () use ($fromDhaka, $toDhaka, $lease): void {
                    $this->assertAndRenewProcessingLease($lease);
                    DB::table('analytics_content_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                    DB::table('analytics_content_retention_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                    if (DB::getSchemaBuilder()->hasTable('analytics_customer_daily')) {
                        DB::table('analytics_customer_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                    }
                });
            }

            $processEvents = function ($baseQuery, ?string $checkpointSessionId = null) use (&$total, &$prunedHistoryDetected, $chunkSize, $fromUtc, $toUtc, $runId, $lockOwner, $lease, $useStaging): void {
                $lastId = '';
                $firstOccurred = (clone $baseQuery)->min('occurred_at');
                $lastOccurred = $firstOccurred
                    ? Carbon::parse((string) $firstOccurred, 'UTC')->subMicrosecond()
                    : $fromUtc->copy()->subSecond();

                while (true) {
                    $batch = (clone $baseQuery)
                        ->where(function ($q) use ($lastOccurred, $lastId): void {
                            $q->where('occurred_at', '>', $lastOccurred)
                                ->orWhere(function ($eq) use ($lastOccurred, $lastId): void {
                                    $eq->where('occurred_at', '=', $lastOccurred)->where('id', '>', $lastId);
                                });
                        })
                        ->orderBy('occurred_at')
                        ->orderBy('id')
                        ->limit($chunkSize)
                        ->get();

                    if ($batch->isEmpty()) {
                        break;
                    }

                    $batchTotal = $batch->filter(fn ($event): bool => $event->processed_at === null
                        || Carbon::parse((string) $event->occurred_at, 'UTC')->betweenIncluded($fromUtc, $toUtc))->count();

                    DB::transaction(function () use ($batch, $lease, $fromUtc, $toUtc, $useStaging, $runId, $lockOwner, &$total, $batchTotal, $checkpointSessionId, &$prunedHistoryDetected): void {
                        $this->processEventCollection($batch, null, false, $lease, [$fromUtc, $toUtc], $useStaging ? $runId : null);
                        $total += $batchTotal;
                        $last = $batch->last();
                        $lastOccurred = Carbon::parse((string) $last->occurred_at, 'UTC');

                        $checkpointData = [
                            'events_processed' => $total,
                            'checkpoint_cursor' => $total,
                            'last_processed_event_at' => $lastOccurred->toDateTimeString(),
                            'last_processed_event_id' => (string) $last->id,
                            'pruned_history_detected' => $prunedHistoryDetected,
                            'updated_at' => now('UTC'),
                        ];
                        if ($checkpointSessionId !== null) {
                            $checkpointData['last_processed_session_id'] = $checkpointSessionId;
                        }
                        DB::table('analytics_aggregation_runs')
                            ->where('id', $runId)
                            ->where('lock_owner', $lockOwner)
                            ->update($checkpointData);
                    }, attempts: 1);

                    $last = $batch->last();
                    $lastOccurred = Carbon::parse((string) $last->occurred_at, 'UTC');
                    $lastId = (string) $last->id;

                    if ($batch->count() < $chunkSize) {
                        break;
                    }
                }
            };

            // Stage Phase: bounded session-ID batches committed independently so interrupted runs can resume from last_processed_session_id.
            $sessionQuery = DB::table('analytics_events')
                ->whereBetween('occurred_at', [$fromUtc, $toUtc])
                ->where('received_at', '<=', $startedAt)
                ->whereNotNull('playback_session_id');
            if ($lastProcessedSessionId !== null && $lastProcessedSessionId !== '') {
                $sessionQuery->where('playback_session_id', '>', $lastProcessedSessionId);
            }

            $sessionQuery->select('playback_session_id')
                ->distinct()
                ->orderBy('playback_session_id')
                ->chunk(250, function ($sessionRows) use ($startedAt, $processEvents, &$prunedHistoryDetected, $lease, $runId, $lockOwner): void {
                    $sessionIds = $sessionRows->pluck('playback_session_id')->all();
                    $lastSid = (string) end($sessionIds);

                    DB::transaction(function () use ($sessionIds, $startedAt, $lease): array {
                        $this->assertAndRenewProcessingLease($lease);
                        $snapshots = DB::table('analytics_session_rollups')
                            ->whereIn('playback_session_id', $sessionIds)
                            ->get();
                        DB::table('analytics_session_rollups')->whereIn('playback_session_id', $sessionIds)->delete();

                        return [$snapshots];
                    });

                    // Replay session history into staging + session rollups
                    $sessionSnapshots = DB::table('analytics_events')->whereRaw('1 = 0')->get();
                    $history = DB::table('analytics_events')
                        ->whereIn('playback_session_id', $sessionIds)
                        ->where('received_at', '<=', $startedAt);
                    $processEvents($history, $lastSid);

                    DB::transaction(function () use ($sessionIds, $startedAt, $lastSid, $runId, $lockOwner, $lease): void {
                        $this->assertAndRenewProcessingLease($lease);
                        DB::table('analytics_events')
                            ->whereIn('playback_session_id', $sessionIds)
                            ->where('received_at', '<=', $startedAt)
                            ->whereNull('processed_at')
                            ->update([
                                'processed_at' => now('UTC'),
                                'claim_token' => null,
                                'claimed_at' => null,
                            ]);
                        DB::table('analytics_aggregation_runs')
                            ->where('id', $runId)
                            ->where('lock_owner', $lockOwner)
                            ->update([
                                'last_processed_session_id' => $lastSid,
                                'updated_at' => now('UTC'),
                            ]);
                    });
                });

            // Detect pruned source event history against existing session rollups for the window
            $windowSessionIds = DB::table('analytics_events')
                ->whereBetween('occurred_at', [$fromUtc, $toUtc])
                ->where('received_at', '<=', $startedAt)
                ->whereNotNull('playback_session_id')
                ->distinct()
                ->pluck('playback_session_id')
                ->all();
            if ($windowSessionIds !== []) {
                $existingSnap = DB::table('analytics_session_rollups')->whereIn('playback_session_id', $windowSessionIds)->get();
                if ($this->restoreSessionSnapshots($existingSnap, $startedAt)) {
                    $prunedHistoryDetected = true;
                }
            }

            $nonSessionEvents = DB::table('analytics_events')
                ->whereBetween('occurred_at', [$fromUtc, $toUtc])
                ->where('received_at', '<=', $startedAt)
                ->whereNull('playback_session_id');
            $processEvents($nonSessionEvents);

            // Atomic Publication Phase: short lease-fenced transaction swapping staged aggregates into live tables
            DB::transaction(function () use ($fromDhaka, $toDhaka, $fromUtc, $toUtc, $startedAt, $runId, $lockOwner, $lease, $useStaging, $hasCustomerStaging, $total, $prunedHistoryDetected): void {
                $this->assertAndRenewProcessingLease($lease);

                if ($useStaging) {
                    DB::table('analytics_aggregation_runs')
                        ->where('id', $runId)
                        ->where('lock_owner', $lockOwner)
                        ->update(['stage_status' => 'publishing', 'updated_at' => now('UTC')]);

                    DB::table('analytics_content_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                    DB::table('analytics_content_daily_staging')
                        ->where('run_id', $runId)
                        ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                        ->orderBy('metric_date')
                        ->orderBy('content_type')
                        ->orderBy('content_id')
                        ->chunk(500, function ($stagedRows): void {
                            $now = now('UTC');
                            $inserts = [];
                            foreach ($stagedRows as $row) {
                                $inserts[] = [
                                    'id' => (string) Str::uuid7(),
                                    'metric_date' => $row->metric_date,
                                    'content_type' => $row->content_type,
                                    'content_id' => $row->content_id,
                                    'impressions' => (int) $row->impressions,
                                    'detail_visits' => (int) $row->detail_visits,
                                    'playback_requests' => (int) $row->playback_requests,
                                    'playback_starts' => (int) $row->playback_starts,
                                    'qualified_views' => (int) $row->qualified_views,
                                    'unique_viewers' => (int) $row->unique_viewers,
                                    'total_watch_seconds' => (int) $row->total_watch_seconds,
                                    'completions' => (int) $row->completions,
                                    'early_abandonments' => (int) $row->early_abandonments,
                                    'watchlist_adds' => (int) $row->watchlist_adds,
                                    'favorites' => (int) $row->favorites,
                                    'playback_errors' => (int) $row->playback_errors,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                            }
                            if ($inserts !== []) {
                                DB::table('analytics_content_daily')->insert($inserts);
                            }
                        });

                    DB::table('analytics_content_retention_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                    DB::table('analytics_content_retention_daily_staging')
                        ->where('run_id', $runId)
                        ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                        ->orderBy('metric_date')
                        ->orderBy('content_type')
                        ->orderBy('content_id')
                        ->chunk(500, function ($stagedRows): void {
                            $now = now('UTC');
                            $inserts = [];
                            foreach ($stagedRows as $row) {
                                $inserts[] = [
                                    'id' => (string) Str::uuid7(),
                                    'metric_date' => $row->metric_date,
                                    'content_type' => $row->content_type,
                                    'content_id' => $row->content_id,
                                    'media_version' => $row->media_version,
                                    'bucket_index' => (int) $row->bucket_index,
                                    'bucket_start_sec' => (int) $row->bucket_start_sec,
                                    'bucket_end_sec' => (int) $row->bucket_end_sec,
                                    'viewers_reached' => (int) $row->viewers_reached,
                                    'watch_seconds' => (int) $row->watch_seconds,
                                    'replay_count' => (int) $row->replay_count,
                                    'seek_forward_count' => (int) $row->seek_forward_count,
                                    'seek_backward_count' => (int) $row->seek_backward_count,
                                    'abandonment_count' => (int) $row->abandonment_count,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                            }
                            if ($inserts !== []) {
                                DB::table('analytics_content_retention_daily')->insert($inserts);
                            }
                        });

                    if ($hasCustomerStaging && DB::getSchemaBuilder()->hasTable('analytics_customer_daily')) {
                        DB::table('analytics_customer_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                        DB::table('analytics_customer_daily_staging')
                            ->where('run_id', $runId)
                            ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                            ->orderBy('metric_date')
                            ->orderBy('viewer_key')
                            ->chunk(500, function ($stagedRows): void {
                                $now = now('UTC');
                                $inserts = [];
                                foreach ($stagedRows as $row) {
                                    $inserts[] = [
                                        'id' => (string) Str::uuid7(),
                                        'metric_date' => $row->metric_date,
                                        'user_id' => $row->user_id,
                                        'viewer_key' => $row->viewer_key,
                                        'active_watch_seconds' => (int) $row->active_watch_seconds,
                                        'unique_coverage_seconds' => (int) $row->unique_coverage_seconds,
                                        'rewatch_seconds' => (int) $row->rewatch_seconds,
                                        'sessions_count' => (int) $row->sessions_count,
                                        'created_at' => $now,
                                        'updated_at' => $now,
                                    ];
                                }
                                if ($inserts !== []) {
                                    DB::table('analytics_customer_daily')->insert($inserts);
                                }
                            });
                    }

                    DB::table('analytics_content_daily_staging')->where('run_id', $runId)->delete();
                    DB::table('analytics_content_retention_daily_staging')->where('run_id', $runId)->delete();
                    if ($hasCustomerStaging) {
                        DB::table('analytics_customer_daily_staging')->where('run_id', $runId)->delete();
                    }
                }

                $this->rebuildCumulativeRetentionFromDaily();
                DB::table('analytics_events')
                    ->whereBetween('occurred_at', [$fromUtc, $toUtc])
                    ->where('received_at', '<=', $startedAt)
                    ->whereNull('processed_at')
                    ->update([
                        'processed_at' => now('UTC'),
                        'claim_token' => null,
                        'claimed_at' => null,
                    ]);
                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->where('lock_owner', $lockOwner)
                    ->update([
                        'status' => 'completed',
                        'stage_status' => 'published',
                        'events_processed' => $total,
                        'pruned_history_detected' => $prunedHistoryDetected,
                        'is_authoritative' => ! $prunedHistoryDetected,
                        'error_message' => $prunedHistoryDetected ? 'Completed with pruned source event history preserved from snapshots.' : null,
                        'finished_at' => now('UTC'),
                        'updated_at' => now('UTC'),
                    ]);
            }, attempts: 1);

            return [
                'run_id' => $runId,
                'status' => 'completed',
                'events_processed' => $total,
                'pruned_history_detected' => $prunedHistoryDetected,
            ];
        } catch (\Throwable $e) {
            if (isset($runId)) {
                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->where('lock_owner', $lockOwner)
                    ->where('status', 'running')
                    ->update([
                        'status' => 'failed',
                        'error_message' => $e::class.': '.$e->getMessage(),
                        'finished_at' => now('UTC'),
                        'updated_at' => now('UTC'),
                    ]);
            }

            throw $e;
        } finally {
            $this->releaseProcessingLease($lease);
        }
    }

    /** @return array{owner: string, generation: int}|null */
    private function acquireProcessingLease(): ?array
    {
        $owner = (string) Str::uuid7();
        $now = now('UTC');

        $lease = DB::transaction(function () use ($owner, $now): ?array {
            DB::table('analytics_rollup_leases')->insertOrIgnore([
                'lock_key' => 'analytics-rollup',
                'owner_token' => null,
                'generation' => 0,
                'expires_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $row = DB::table('analytics_rollup_leases')
                ->where('lock_key', 'analytics-rollup')
                ->lockForUpdate()
                ->first();
            if ($row && Carbon::parse((string) $row->expires_at, 'UTC')->isAfter($now)) {
                return null;
            }

            $generation = (int) ($row->generation ?? 0) + 1;
            DB::table('analytics_rollup_leases')
                ->where('lock_key', 'analytics-rollup')
                ->update([
                    'owner_token' => $owner,
                    'generation' => $generation,
                    'expires_at' => $now->copy()->addMinutes(20),
                    'updated_at' => $now,
                ]);

            return ['owner' => $owner, 'generation' => $generation];
        });

        if ($lease !== null) {
            // A crashed worker leaves its run record behind, but its lease expires.
            // Mark that run recoverable before a new owner starts publishing work.
            DB::table('analytics_aggregation_runs')
                ->whereIn('job_name', ['analytics_rollup_incremental', 'analytics_rollup_backfill'])
                ->where('status', 'running')
                ->where('started_at', '<', $now->copy()->subMinutes(20))
                ->update([
                    'status' => 'failed',
                    'error_message' => 'Worker lease expired; the run can be safely retried.',
                    'finished_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        return $lease;
    }

    /** The caller must be inside the transaction that protects its aggregate writes. */
    private function assertAndRenewProcessingLease(array $lease): void
    {
        $row = DB::table('analytics_rollup_leases')
            ->where('lock_key', 'analytics-rollup')
            ->lockForUpdate()
            ->first();
        $now = now('UTC');

        if (! $row
            || ! hash_equals((string) $row->owner_token, (string) $lease['owner'])
            || (int) $row->generation !== (int) $lease['generation']
            || ! Carbon::parse((string) $row->expires_at, 'UTC')->isAfter($now)) {
            throw new \RuntimeException('Analytics rollup lease was lost before aggregate publication.');
        }

        DB::table('analytics_rollup_leases')
            ->where('lock_key', 'analytics-rollup')
            ->where('owner_token', $lease['owner'])
            ->where('generation', $lease['generation'])
            ->update(['expires_at' => $now->copy()->addMinutes(20), 'updated_at' => $now]);
    }

    private function releaseProcessingLease(array $lease): void
    {
        DB::table('analytics_rollup_leases')
            ->where('lock_key', 'analytics-rollup')
            ->where('owner_token', $lease['owner'])
            ->where('generation', $lease['generation'])
            ->update(['expires_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    private function rebuildCumulativeRetentionFromDaily(): void
    {
        $now = now('UTC');
        DB::transaction(function () use ($now): void {
            DB::table('analytics_content_retention')->delete();

            DB::table('analytics_content_retention_daily')
                ->selectRaw('content_type, content_id, media_version, bucket_index, MIN(bucket_start_sec) as bucket_start_sec, MIN(bucket_end_sec) as bucket_end_sec, SUM(watch_seconds) as watch_seconds, SUM(replay_count) as replay_count, SUM(seek_forward_count) as seek_forward_count, SUM(seek_backward_count) as seek_backward_count, SUM(abandonment_count) as abandonment_count')
                ->groupBy('content_type', 'content_id', 'media_version', 'bucket_index')
                ->orderBy('content_type')
                ->orderBy('content_id')
                ->orderBy('media_version')
                ->orderBy('bucket_index')
                ->chunk(500, function ($aggregates) use ($now): void {
                    $rows = [];
                    $reachCounts = DB::table('analytics_retention_viewer_reach')
                        ->where(function ($query) use ($aggregates): void {
                            foreach ($aggregates as $aggregate) {
                                $query->orWhere(function ($key) use ($aggregate): void {
                                    $key->where('content_type', $aggregate->content_type)
                                        ->where('content_id', $aggregate->content_id)
                                        ->where('media_version', $aggregate->media_version)
                                        ->where('bucket_index', $aggregate->bucket_index);
                                });
                            }
                        })
                        ->selectRaw('content_type, content_id, media_version, bucket_index, COUNT(DISTINCT viewer_key) as reach_count')
                        ->groupBy('content_type', 'content_id', 'media_version', 'bucket_index')
                        ->get()
                        ->keyBy(fn ($reach): string => json_encode([$reach->content_type, $reach->content_id, $reach->media_version, (int) $reach->bucket_index]));

                    foreach ($aggregates as $agg) {
                        $reachKey = json_encode([$agg->content_type, $agg->content_id, $agg->media_version, (int) $agg->bucket_index]);
                        $distinctReach = (int) ($reachCounts->get($reachKey)->reach_count ?? 0);

                        $rows[] = [
                            'id' => (string) Str::uuid7(),
                            'content_type' => $agg->content_type,
                            'content_id' => $agg->content_id,
                            'media_version' => $agg->media_version,
                            'bucket_index' => (int) $agg->bucket_index,
                            'bucket_start_sec' => (int) $agg->bucket_start_sec,
                            'bucket_end_sec' => (int) $agg->bucket_end_sec,
                            'viewers_reached' => $distinctReach,
                            'watch_seconds' => (int) $agg->watch_seconds,
                            'replay_count' => (int) $agg->replay_count,
                            'seek_forward_count' => (int) $agg->seek_forward_count,
                            'seek_backward_count' => (int) $agg->seek_backward_count,
                            'abandonment_count' => (int) $agg->abandonment_count,
                            'updated_at' => $now,
                        ];
                    }
                    foreach (array_chunk($rows, 500) as $chunk) {
                        DB::table('analytics_content_retention')->insert($chunk);
                    }
                });
        });
    }

    private function restoreSessionSnapshots(\Illuminate\Support\Collection $snapshots, Carbon $receivedBefore): bool
    {
        $anyPruned = false;
        foreach ($snapshots as $snapshot) {
            $historyBounds = DB::table('analytics_events')
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->where('received_at', '<=', $receivedBefore)
                ->selectRaw('MIN(occurred_at) as first_event_at, MAX(CASE WHEN event_type = ? THEN occurred_at END) as last_heartbeat_at', ['playback_heartbeat'])
                ->first();
            $earliestPersistedEvent = $historyBounds->first_event_at ?? null;
            $latestPersistedHeartbeat = $historyBounds->last_heartbeat_at ?? null;
            $snapshotHeartbeat = $snapshot->last_heartbeat_at
                ? Carbon::parse((string) $snapshot->last_heartbeat_at, 'UTC')
                : null;
            $historyWasPruned = $snapshot->first_started_at !== null
                && ($earliestPersistedEvent === null || Carbon::parse((string) $earliestPersistedEvent, 'UTC')->greaterThan(Carbon::parse((string) $snapshot->first_started_at, 'UTC')));
            $historyWasPruned = $historyWasPruned || ($snapshotHeartbeat !== null
                && ($latestPersistedHeartbeat === null || $snapshotHeartbeat->greaterThan(Carbon::parse((string) $latestPersistedHeartbeat, 'UTC'))));
            if (! $historyWasPruned) {
                continue;
            }
            $anyPruned = true;

            $rebuilt = DB::table('analytics_session_rollups')
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->first();

            if (! $rebuilt) {
                $row = (array) $snapshot;
                unset($row['id']);
                DB::table('analytics_session_rollups')->insert($row);
                continue;
            }

            $rebuiltAt = $rebuilt->last_heartbeat_at
                ? Carbon::parse((string) $rebuilt->last_heartbeat_at, 'UTC')
                : null;

            // The retained event history is incomplete. Union known coverage,
            // retain authoritative replay totals, and keep mutable state from the
            // snapshot with the newer heartbeat.
            $intervals = json_decode((string) ($snapshot->watched_intervals ?? '[]'), true) ?: [];
            foreach (json_decode((string) ($rebuilt->watched_intervals ?? '[]'), true) ?: [] as $interval) {
                $intervals = $this->mergeInterval($intervals, $interval);
            }
            $uniqueCoverage = $this->sumIntervals($intervals);
            $rewatchCoverageSeconds = max((int) ($snapshot->rewatch_coverage_seconds ?? 0), (int) ($rebuilt->rewatch_coverage_seconds ?? 0));
            $rewatchSeconds = max((int) $snapshot->rewatch_seconds, (int) $rebuilt->rewatch_seconds);
            $snapshotIsNewer = $snapshotHeartbeat !== null && (! $rebuiltAt || $snapshotHeartbeat->greaterThanOrEqualTo($rebuiltAt));
            $latest = $snapshotIsNewer ? $snapshot : $rebuilt;
            $row = [
                'unique_coverage_seconds' => $uniqueCoverage,
                'rewatch_coverage_seconds' => $rewatchCoverageSeconds,
                'rewatch_seconds' => $rewatchSeconds,
                'accumulated_watched_seconds' => max((int) $snapshot->accumulated_watched_seconds, (int) $rebuilt->accumulated_watched_seconds),
                'paused_seconds' => max((int) ($snapshot->paused_seconds ?? 0), (int) ($rebuilt->paused_seconds ?? 0)),
                'buffering_seconds' => max((int) ($snapshot->buffering_seconds ?? 0), (int) ($rebuilt->buffering_seconds ?? 0)),
                'last_playback_speed' => (float) ($latest->last_playback_speed ?? 1.0),
                'watched_intervals' => json_encode($intervals),
                'max_position_seconds' => max((int) $snapshot->max_position_seconds, (int) $rebuilt->max_position_seconds),
                'last_position_seconds' => (int) $latest->last_position_seconds,
                'last_sequence' => max((int) $snapshot->last_sequence, (int) $rebuilt->last_sequence),
                'qualified_counted' => (bool) $snapshot->qualified_counted || (bool) $rebuilt->qualified_counted,
                'completed' => (bool) $snapshot->completed || (bool) $rebuilt->completed,
                'end_reached' => (bool) $snapshot->end_reached || (bool) $rebuilt->end_reached,
                'abandoned' => (bool) $snapshot->abandoned || (bool) $rebuilt->abandoned,
                'is_paused' => (bool) $latest->is_paused,
                'paused_started_at' => $latest->paused_started_at ?? null,
                'is_buffering' => (bool) $latest->is_buffering,
                'buffering_started_at' => $latest->buffering_started_at ?? null,
                'last_heartbeat_at' => $latest->last_heartbeat_at,
                'last_lifecycle_at' => $latest->last_lifecycle_at,
                'first_started_at' => $snapshot->first_started_at,
                'updated_at' => now('UTC'),
            ];
            DB::table('analytics_session_rollups')
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->update($row);
        }

        return $anyPruned;
    }

    private function processEventCollection(\Illuminate\Support\Collection $events, ?string $claimToken, bool $updateCumulativeRetention = true, ?array $lease = null, ?array $aggregateWindow = null, ?string $stagingRunId = null): int
    {
        return DB::transaction(function () use ($events, $claimToken, $updateCumulativeRetention, $lease, $aggregateWindow, $stagingRunId): int {
            if ($lease !== null) {
                $this->assertAndRenewProcessingLease($lease);
            }
            if ($claimToken !== null) {
                $eventIds = $events->pluck('id')->all();
                $validClaimedCount = DB::table('analytics_events')
                    ->whereIn('id', $eventIds)
                    ->where('claim_token', $claimToken)
                    ->whereNull('processed_at')
                    ->lockForUpdate()
                    ->count();

                if ($validClaimedCount !== count($eventIds)) {
                    return 0;
                }
            }

            $dailyCounters = [];
            $customerDailyCounters = [];
            $dailyViewerRows = [];
            $affectedDailyKeys = [];
            $retentionReachRows = [];
            $retentionDailyIncrements = [];
            $retentionIncrements = [];
            $affectedRetentionKeys = [];
            $durations = $this->resolveDurationsForEvents($events);

            $sessionIds = $events->pluck('playback_session_id')->filter()->unique()->values()->all();
            $existingSessions = $sessionIds !== []
                ? DB::table('analytics_session_rollups')->whereIn('playback_session_id', $sessionIds)->lockForUpdate()->get()->keyBy('playback_session_id')
                : collect();

            $sessionUpdates = [];
            $now = now('UTC');

            foreach ($events as $event) {
                if (! $event->content_type || $event->content_id === null || $event->content_id === '') {
                    continue;
                }

                $contentType = (string) $event->content_type;
                $contentId = (string) $event->content_id;
                $dhakaDate = Carbon::parse((string) $event->occurred_at, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
                $inAggregateWindow = $aggregateWindow === null
                    || Carbon::parse((string) $event->occurred_at, 'UTC')->betweenIncluded($aggregateWindow[0], $aggregateWindow[1])
                    || ($aggregateWindow !== null && $event->processed_at === null);
                $dailyKey = $dhakaDate.'|'.$contentType.'|'.$contentId;

                if ($inAggregateWindow && ! isset($dailyCounters[$dailyKey])) {
                    $dailyCounters[$dailyKey] = [
                        'metric_date' => $dhakaDate,
                        'content_type' => $contentType,
                        'content_id' => $contentId,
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
                $custDailyKey = $dhakaDate.'|'.$viewerKey;
                if ($inAggregateWindow && $event->event_category === 'playback' && ! isset($customerDailyCounters[$custDailyKey])) {
                    $customerDailyCounters[$custDailyKey] = [
                        'metric_date' => $dhakaDate,
                        'user_id' => $event->user_id ? (int) $event->user_id : null,
                        'viewer_key' => $viewerKey,
                        'active_watch_seconds' => 0,
                        'unique_coverage_seconds' => 0,
                        'rewatch_seconds' => 0,
                        'sessions_count' => 0,
                    ];
                }

                if ($inAggregateWindow) {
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
                            if (isset($customerDailyCounters[$custDailyKey])) {
                                $customerDailyCounters[$custDailyKey]['sessions_count']++;
                            }
                            $dailyViewerRows[$dailyKey.'|'.$viewerKey] = [
                                'metric_date' => $dhakaDate,
                                'content_type' => $contentType,
                                'content_id' => $contentId,
                                'viewer_key' => $viewerKey,
                                'is_authenticated' => $event->user_id !== null,
                                'created_at' => $now,
                            ];
                            $affectedDailyKeys[$dailyKey] = [$dhakaDate, $contentType, $contentId];
                            break;
                    }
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
                        'content_type' => $contentType,
                        'content_id' => $contentId,
                        'media_version' => (string) ($event->media_version ?: ($existing->media_version ?? 'v1')),
                        'content_duration_seconds' => $existing->content_duration_seconds ?? ($durations[$contentType.':'.$contentId] ?? null),
                        'accumulated_watched_seconds' => (int) ($existing->accumulated_watched_seconds ?? 0),
                        'unique_coverage_seconds' => (int) ($existing->unique_coverage_seconds ?? 0),
                        'rewatch_coverage_seconds' => (int) ($existing->rewatch_coverage_seconds ?? 0),
                        'rewatch_seconds' => (int) ($existing->rewatch_seconds ?? 0),
                        'paused_seconds' => (int) ($existing->paused_seconds ?? 0),
                        'buffering_seconds' => (int) ($existing->buffering_seconds ?? 0),
                        'last_playback_speed' => (float) ($existing->last_playback_speed ?? 1.0),
                        'qualified_counted' => (bool) ($existing->qualified_counted ?? false),
                        'last_position_seconds' => (int) ($existing->last_position_seconds ?? 0),
                        'last_sequence' => (int) ($existing->last_sequence ?? 0),
                        'max_position_seconds' => (int) ($existing->max_position_seconds ?? 0),
                        'watched_intervals' => $existing && $existing->watched_intervals ? (json_decode((string) $existing->watched_intervals, true) ?: []) : [],
                        'is_paused' => (bool) ($existing->is_paused ?? false),
                        'paused_started_at' => $existing->paused_started_at ?? null,
                        'is_buffering' => (bool) ($existing->is_buffering ?? false),
                        'buffering_started_at' => $existing->buffering_started_at ?? null,
                        'completed' => (bool) ($existing->completed ?? false),
                        'end_reached' => (bool) ($existing->end_reached ?? false),
                        'abandoned' => (bool) ($existing->abandoned ?? false),
                        'last_heartbeat_at' => $existing->last_heartbeat_at ?? null,
                        'last_lifecycle_at' => $existing->last_lifecycle_at ?? null,
                        'first_started_at' => $existing->first_started_at ?? ($event->event_type === 'playback_started' ? $event->occurred_at : null),
                    ];
                }

                $session = &$sessionUpdates[$sid];
                $mediaVersion = $session['media_version'];
                $pos = $event->position_seconds !== null ? max(0, (int) $event->position_seconds) : $session['last_position_seconds'];
                $sequence = (int) ($event->sequence_number ?? 0);
                $eventAt = Carbon::parse((string) $event->occurred_at, 'UTC');
                $statefulLifecycleEvents = [
                    'playback_started', 'playback_paused', 'playback_resumed',
                    'playback_seeked', 'playback_buffering_started', 'playback_buffering_ended',
                    'playback_completed', 'playback_ended',
                ];
                $isStatefulLifecycleEvent = in_array($event->event_type, $statefulLifecycleEvents, true);
                $lastLifecycleAt = $session['last_lifecycle_at'] !== null
                    ? Carbon::parse((string) $session['last_lifecycle_at'], 'UTC')
                    : null;
                $isOlderLifecycleEvent = $isStatefulLifecycleEvent && (
                    ($sequence > 0 && $session['last_sequence'] > 0 && $sequence <= $session['last_sequence'])
                    || ($lastLifecycleAt !== null && $eventAt->lt($lastLifecycleAt))
                );
                if ($isOlderLifecycleEvent) {
                    unset($session);
                    continue;
                }
                if ($isStatefulLifecycleEvent) {
                    $session['last_lifecycle_at'] = $event->occurred_at;
                    $session['last_sequence'] = max($session['last_sequence'], $sequence);
                }
                $primaryBucket = (int) floor($pos / self::BUCKET_SECONDS);
                $primaryRetKey = $contentType.'|'.$contentId.'|'.$mediaVersion.'|'.$primaryBucket;
                $primaryDailyRetKey = $dhakaDate.'|'.$primaryRetKey;

                $ensureBucket = static function (int $bIdx) use (&$retentionIncrements, &$retentionDailyIncrements, $dhakaDate, $contentType, $contentId, $mediaVersion): array {
                    $bKey = $contentType.'|'.$contentId.'|'.$mediaVersion.'|'.$bIdx;
                    $dKey = $dhakaDate.'|'.$bKey;
                    $bStart = $bIdx * self::BUCKET_SECONDS;
                    if (! isset($retentionIncrements[$bKey])) {
                        $retentionIncrements[$bKey] = [
                            'content_type' => $contentType,
                            'content_id' => $contentId,
                            'media_version' => $mediaVersion,
                            'bucket_index' => $bIdx,
                            'bucket_start_sec' => $bStart,
                            'bucket_end_sec' => $bStart + self::BUCKET_SECONDS,
                            'watch_seconds' => 0,
                            'replay_count' => 0,
                            'seek_forward_count' => 0,
                            'seek_backward_count' => 0,
                            'abandonment_count' => 0,
                        ];
                    }
                    if (! isset($retentionDailyIncrements[$dKey])) {
                        $retentionDailyIncrements[$dKey] = [
                            'metric_date' => $dhakaDate,
                            'content_type' => $contentType,
                            'content_id' => $contentId,
                            'media_version' => $mediaVersion,
                            'bucket_index' => $bIdx,
                            'bucket_start_sec' => $bStart,
                            'bucket_end_sec' => $bStart + self::BUCKET_SECONDS,
                            'watch_seconds' => 0,
                            'replay_count' => 0,
                            'seek_forward_count' => 0,
                            'seek_backward_count' => 0,
                            'abandonment_count' => 0,
                        ];
                    }

                    return [$bKey, $dKey];
                };

                if ($inAggregateWindow) {
                    $ensureBucket($primaryBucket);
                }

                switch ($event->event_type) {
                    case 'playback_started':
                        if ($session['first_started_at'] === null) {
                            $session['first_started_at'] = $event->occurred_at;
                        }
                        break;
                    case 'playback_paused':
                        if (! $session['is_paused']) {
                            $session['is_paused'] = true;
                            $session['paused_started_at'] = $event->occurred_at;
                        }
                        $session['last_position_seconds'] = $pos;
                        $session['last_heartbeat_at'] = $event->occurred_at;
                        break;
                    case 'playback_resumed':
                        if ($session['is_paused'] && $session['paused_started_at'] !== null) {
                            $session['paused_seconds'] += max(0, (int) Carbon::parse((string) $session['paused_started_at'], 'UTC')->diffInSeconds($eventAt, false));
                        }
                        if ($session['is_buffering'] && $session['buffering_started_at'] !== null) {
                            $session['buffering_seconds'] += max(0, (int) Carbon::parse((string) $session['buffering_started_at'], 'UTC')->diffInSeconds($eventAt, false));
                        }
                        $session['is_paused'] = false;
                        $session['paused_started_at'] = null;
                        $session['is_buffering'] = false;
                        $session['buffering_started_at'] = null;
                        $session['last_position_seconds'] = $pos;
                        $session['last_heartbeat_at'] = $event->occurred_at;
                        break;
                    case 'playback_buffering_started':
                        if (! $session['is_buffering']) {
                            $session['is_buffering'] = true;
                            $session['buffering_started_at'] = $event->occurred_at;
                        }
                        $session['last_heartbeat_at'] = $event->occurred_at;
                        break;
                    case 'playback_buffering_ended':
                        if ($session['is_buffering'] && $session['buffering_started_at'] !== null) {
                            $session['buffering_seconds'] += max(0, (int) Carbon::parse((string) $session['buffering_started_at'], 'UTC')->diffInSeconds($eventAt, false));
                        } elseif ($event->buffer_ms !== null) {
                            $session['buffering_seconds'] += max(0, (int) round(((int) $event->buffer_ms) / 1000));
                        }
                        $session['is_buffering'] = false;
                        $session['buffering_started_at'] = null;
                        $session['last_heartbeat_at'] = $event->occurred_at;
                        break;
                    case 'playback_seeked':
                        if ($inAggregateWindow && $pos > $session['last_position_seconds'] + 5) {
                            $retentionIncrements[$primaryRetKey]['seek_forward_count']++;
                            $retentionDailyIncrements[$primaryDailyRetKey]['seek_forward_count']++;
                        } elseif ($inAggregateWindow && $pos + 5 < $session['last_position_seconds']) {
                            $retentionIncrements[$primaryRetKey]['seek_backward_count']++;
                            $retentionDailyIncrements[$primaryDailyRetKey]['seek_backward_count']++;
                        }
                        $session['last_position_seconds'] = $pos;
                        $session['last_heartbeat_at'] = $event->occurred_at;
                        break;
                    case 'playback_heartbeat':
                        $seq = $sequence;
                        if ($seq > 0 && $session['last_sequence'] > 0 && $seq === $session['last_sequence']) {
                            // Duplicate sequence number: never create new viewing time
                            break;
                        }
                        if ($event->metadata) {
                            $meta = is_string($event->metadata) ? json_decode($event->metadata, true) : (array) $event->metadata;
                            if (is_array($meta) && isset($meta['playback_speed'])) {
                                $session['last_playback_speed'] = max(0.25, min(4.0, (float) $meta['playback_speed']));
                            }
                        }
                        $signedElapsed = $session['last_heartbeat_at'] !== null
                            ? (int) Carbon::parse((string) $session['last_heartbeat_at'], 'UTC')->diffInSeconds($eventAt, false)
                            : ($session['first_started_at'] !== null
                                ? max(0, (int) Carbon::parse((string) $session['first_started_at'], 'UTC')->diffInSeconds($eventAt, false))
                                : 15);

                        $isOutOfOrder = ($session['last_heartbeat_at'] !== null && $signedElapsed < 0)
                            || ($lastLifecycleAt !== null && $eventAt->lt($lastLifecycleAt))
                            || ($seq > 0 && $session['last_sequence'] > 0 && $seq < $session['last_sequence']);

                        if ($isOutOfOrder) {
                            // Delayed/out-of-order heartbeat: only fill missing unique coverage within known bounds using speed-aware elapsed watch time.
                            $speed = max(0.25, min(self::MAX_PLAYBACK_SPEED, (float) ($session['last_playback_speed'] ?? 1.0)));
                            $step = min(60, max(0, (int) ($event->watched_seconds ?? 0)));
                            if ($step > 0 && $pos >= $step && $pos <= $session['max_position_seconds']) {
                                $newSegments = $this->uncoveredIntervals($session['watched_intervals'], $pos - $step, $pos);
                                $session['watched_intervals'] = $this->mergeInterval($session['watched_intervals'], [$pos - $step, $pos]);
                                $uniqueDelta = $this->sumIntervals($newSegments);
                                $elapsedDelayed = $uniqueDelta > 0
                                    ? (int) min($step, max(1, (int) round($uniqueDelta / $speed)))
                                    : 0;
                                if ($uniqueDelta > 0) {
                                    $session['unique_coverage_seconds'] = $this->sumIntervals($session['watched_intervals']);
                                    $session['accumulated_watched_seconds'] += $elapsedDelayed;
                                    if ($inAggregateWindow) {
                                        $dailyCounters[$dailyKey]['total_watch_seconds'] += $elapsedDelayed;
                                        if (isset($customerDailyCounters[$custDailyKey])) {
                                            $customerDailyCounters[$custDailyKey]['active_watch_seconds'] += $elapsedDelayed;
                                            $customerDailyCounters[$custDailyKey]['unique_coverage_seconds'] += $uniqueDelta;
                                        }
                                        foreach ($newSegments as [$segmentStart, $segmentEnd]) {
                                            $firstB = (int) floor($segmentStart / self::BUCKET_SECONDS);
                                            $lastB = (int) floor(max($segmentStart, $segmentEnd - 1) / self::BUCKET_SECONDS);
                                            for ($b = $firstB; $b <= $lastB; $b++) {
                                                [$bKey, $dKey] = $ensureBucket($b);
                                                $bStart = $b * self::BUCKET_SECONDS;
                                                $bEnd = $bStart + self::BUCKET_SECONDS;
                                                $overlap = max(0, min($segmentEnd, $bEnd) - max($segmentStart, $bStart));
                                                $overlapElapsed = (int) max(0, round($overlap / $speed));
                                                $retentionIncrements[$bKey]['watch_seconds'] += $overlapElapsed;
                                                $retentionDailyIncrements[$dKey]['watch_seconds'] += $overlapElapsed;
                                                $reachKey = $dhakaDate.'|'.$bKey.'|'.$viewerKey;
                                                $retentionReachRows[$reachKey] = [
                                                    'metric_date' => $dhakaDate,
                                                    'content_type' => $contentType,
                                                    'content_id' => $contentId,
                                                    'media_version' => $mediaVersion,
                                                    'bucket_index' => $b,
                                                    'viewer_key' => $viewerKey,
                                                    'created_at' => $now,
                                                ];
                                                $affectedRetentionKeys[$bKey] = [$contentType, $contentId, $mediaVersion, $b];
                                            }
                                        }
                                    }
                                    if (! $session['qualified_counted'] && $session['accumulated_watched_seconds'] >= self::QUALIFIED_VIEW_SECONDS) {
                                        $session['qualified_counted'] = true;
                                        if ($inAggregateWindow) {
                                            $dailyCounters[$dailyKey]['qualified_views']++;
                                        }
                                    }
                                }
                            }
                            break;
                        }

                        if ($session['is_paused'] || $session['is_buffering']) {
                            $session['last_position_seconds'] = $pos;
                            $session['last_heartbeat_at'] = $event->occurred_at;
                            $session['last_sequence'] = max($session['last_sequence'], $seq);
                            $session['last_lifecycle_at'] = $event->occurred_at;
                            break;
                        }

                        $prevPos = $session['last_position_seconds'];
                        // Semantic duplicate at exact same timestamp & position
                        if ($signedElapsed === 0 && $pos === $prevPos) {
                            break;
                        }

                        $speed = max(0.25, min(self::MAX_PLAYBACK_SPEED, (float) ($session['last_playback_speed'] ?? 1.0)));
                        $validatedWallElapsed = $session['last_heartbeat_at'] !== null
                            ? (int) min(self::MAX_CONTINUOUS_STEP_SECONDS, max(0, $signedElapsed))
                            : (int) min(self::MAX_CONTINUOUS_STEP_SECONDS, max(1, (int) ($event->watched_seconds ?? 15)));
                        $maxAllowedDelta = $session['last_heartbeat_at'] !== null
                            ? (int) min(self::MAX_CONTINUOUS_STEP_SECONDS, max(10, ceil($validatedWallElapsed * $speed)))
                            : self::MAX_CONTINUOUS_STEP_SECONDS;

                        $intervalStart = $pos;
                        $intervalEnd = $pos;
                        if ($pos > $prevPos && ($pos - $prevPos) <= $maxAllowedDelta) {
                            $intervalStart = $prevPos;
                            $intervalEnd = $pos;
                        } elseif ($pos === $prevPos) {
                            $intervalStart = $pos;
                            $intervalEnd = $pos;
                        } elseif ($event->watched_seconds !== null && (int) $event->watched_seconds > 0) {
                            $step = min($maxAllowedDelta, (int) $event->watched_seconds);
                            if ($pos >= $step) {
                                $intervalStart = $pos - $step;
                                $intervalEnd = $pos;
                            }
                        }

                        if ($intervalEnd > $intervalStart) {
                            $rawCoverage = min($maxAllowedDelta, $intervalEnd - $intervalStart);
                            $positionElapsed = (int) round($rawCoverage / $speed);
                            $elapsedActiveDelta = $validatedWallElapsed > 0
                                ? (int) min($validatedWallElapsed, max(1, $positionElapsed))
                                : 0;

                            if ($elapsedActiveDelta > 0) {
                                $prevIntervals = $session['watched_intervals'];
                                $prevUnique = $this->sumIntervals($prevIntervals);
                                $session['watched_intervals'] = $this->mergeInterval($prevIntervals, [$intervalStart, $intervalEnd]);
                                $newUnique = $this->sumIntervals($session['watched_intervals']);
                                $uniqueDelta = max(0, $newUnique - $prevUnique);
                                $rewatchCoverageDelta = max(0, $rawCoverage - $uniqueDelta);
                                $uniqueElapsed = $rawCoverage > 0 ? (int) round($elapsedActiveDelta * ($uniqueDelta / $rawCoverage)) : 0;
                                $rewatchElapsedDelta = $rewatchCoverageDelta > 0 ? max(0, $elapsedActiveDelta - $uniqueElapsed) : 0;

                                $session['unique_coverage_seconds'] = $newUnique;
                                $session['rewatch_coverage_seconds'] += $rewatchCoverageDelta;
                                $session['rewatch_seconds'] += $rewatchElapsedDelta;
                                $session['accumulated_watched_seconds'] += $elapsedActiveDelta;
                                if ($inAggregateWindow) {
                                    $dailyCounters[$dailyKey]['total_watch_seconds'] += $elapsedActiveDelta;
                                    if (isset($customerDailyCounters[$custDailyKey])) {
                                        $customerDailyCounters[$custDailyKey]['active_watch_seconds'] += $elapsedActiveDelta;
                                        $customerDailyCounters[$custDailyKey]['unique_coverage_seconds'] += $uniqueDelta;
                                        $customerDailyCounters[$custDailyKey]['rewatch_seconds'] += $rewatchElapsedDelta;
                                    }
                                }

                                $firstB = (int) floor($intervalStart / self::BUCKET_SECONDS);
                                $lastB = (int) floor(max($intervalStart, $intervalEnd - 1) / self::BUCKET_SECONDS);
                                for ($b = $firstB; $inAggregateWindow && $b <= $lastB; $b++) {
                                    [$bKey, $dKey] = $ensureBucket($b);
                                    $bStart = $b * self::BUCKET_SECONDS;
                                    $bEnd = $bStart + self::BUCKET_SECONDS;
                                    $overlap = max(0, min($intervalEnd, $bEnd) - max($intervalStart, $bStart));
                                    $overlapElapsed = $rawCoverage > 0
                                        ? (int) max(0, round($elapsedActiveDelta * ($overlap / $rawCoverage)))
                                        : 0;
                                    $retentionIncrements[$bKey]['watch_seconds'] += $overlapElapsed;
                                    $retentionDailyIncrements[$dKey]['watch_seconds'] += $overlapElapsed;

                                    if ($rewatchCoverageDelta > 0 && $overlap > 0) {
                                        $uncoveredInBucket = $this->sumIntervals($this->uncoveredIntervals($prevIntervals, max($intervalStart, $bStart), min($intervalEnd, $bEnd)));
                                        if ($uncoveredInBucket < $overlap) {
                                            $retentionIncrements[$bKey]['replay_count']++;
                                            $retentionDailyIncrements[$dKey]['replay_count']++;
                                        }
                                    }

                                    $reachKey = $dhakaDate.'|'.$bKey.'|'.$viewerKey;
                                    $retentionReachRows[$reachKey] = [
                                        'metric_date' => $dhakaDate,
                                        'content_type' => $contentType,
                                        'content_id' => $contentId,
                                        'media_version' => $mediaVersion,
                                        'bucket_index' => $b,
                                        'viewer_key' => $viewerKey,
                                        'created_at' => $now,
                                    ];
                                    $affectedRetentionKeys[$bKey] = [$contentType, $contentId, $mediaVersion, $b];
                                }
                            }
                        }

                        $session['last_position_seconds'] = $pos;
                        $session['max_position_seconds'] = max($session['max_position_seconds'], $pos);
                        $session['last_heartbeat_at'] = $event->occurred_at;
                        $session['last_sequence'] = max($session['last_sequence'], $seq);

                        if ($inAggregateWindow) {
                            $dailyViewerRows[$dailyKey.'|'.$viewerKey] = [
                                'metric_date' => $dhakaDate,
                                'content_type' => $contentType,
                                'content_id' => $contentId,
                                'viewer_key' => $viewerKey,
                                'is_authenticated' => $event->user_id !== null,
                                'created_at' => $now,
                            ];
                            $affectedDailyKeys[$dailyKey] = [$dhakaDate, $contentType, $contentId];
                        }

                        if (! $session['qualified_counted'] && $session['accumulated_watched_seconds'] >= self::QUALIFIED_VIEW_SECONDS) {
                            $session['qualified_counted'] = true;
                            if ($inAggregateWindow) {
                                $dailyCounters[$dailyKey]['qualified_views']++;
                            }
                        }
                        break;
                    case 'playback_completed':
                        if ($session['is_paused'] && $session['paused_started_at'] !== null) {
                            $session['paused_seconds'] += max(0, (int) Carbon::parse((string) $session['paused_started_at'], 'UTC')->diffInSeconds($eventAt, false));
                        }
                        if ($session['is_buffering'] && $session['buffering_started_at'] !== null) {
                            $session['buffering_seconds'] += max(0, (int) Carbon::parse((string) $session['buffering_started_at'], 'UTC')->diffInSeconds($eventAt, false));
                        }
                        $session['is_paused'] = false;
                        $session['paused_started_at'] = null;
                        $session['is_buffering'] = false;
                        $session['buffering_started_at'] = null;
                        $session['end_reached'] = true;
                        break;
                    case 'playback_ended':
                        if ($session['is_paused'] && $session['paused_started_at'] !== null) {
                            $session['paused_seconds'] += max(0, (int) Carbon::parse((string) $session['paused_started_at'], 'UTC')->diffInSeconds($eventAt, false));
                        }
                        if ($session['is_buffering'] && $session['buffering_started_at'] !== null) {
                            $session['buffering_seconds'] += max(0, (int) Carbon::parse((string) $session['buffering_started_at'], 'UTC')->diffInSeconds($eventAt, false));
                        }
                        $session['is_paused'] = false;
                        $session['paused_started_at'] = null;
                        $session['is_buffering'] = false;
                        $session['buffering_started_at'] = null;
                        if (! $session['completed'] && ! $session['abandoned'] && $session['accumulated_watched_seconds'] < 120) {
                            $session['abandoned'] = true;
                            if ($inAggregateWindow) {
                                $dailyCounters[$dailyKey]['early_abandonments']++;
                                $retentionIncrements[$primaryRetKey]['abandonment_count']++;
                                $retentionDailyIncrements[$primaryDailyRetKey]['abandonment_count']++;
                            }
                        }
                        break;
                }

                // Unknown-duration content is not classified as complete until an
                // authoritative duration or approved content-type policy exists.
                $dur = $session['content_duration_seconds'];
                $isLive = in_array(strtolower($contentType), ['live_tv', 'livetv'], true);
                $requiredCoverage = $dur !== null && $dur > 0 ? max(1, (int) floor($dur * 0.85)) : null;
                if (! $isLive && $requiredCoverage !== null && ! $session['completed'] && $session['end_reached'] && $session['unique_coverage_seconds'] >= $requiredCoverage) {
                    $session['completed'] = true;
                    if ($inAggregateWindow) {
                        $dailyCounters[$dailyKey]['completions']++;
                    }
                }

                unset($session);
            }

            foreach ($sessionUpdates as $sid => $sRow) {
                DB::table('analytics_session_rollups')->updateOrInsert(
                    ['playback_session_id' => $sid],
                    [
                        'user_id' => $sRow['user_id'],
                        'viewer_key' => $sRow['viewer_key'],
                        'content_type' => $sRow['content_type'],
                        'content_id' => $sRow['content_id'],
                        'media_version' => $sRow['media_version'],
                        'content_duration_seconds' => $sRow['content_duration_seconds'],
                        'accumulated_watched_seconds' => $sRow['accumulated_watched_seconds'],
                        'unique_coverage_seconds' => $sRow['unique_coverage_seconds'],
                        'rewatch_coverage_seconds' => $sRow['rewatch_coverage_seconds'],
                        'rewatch_seconds' => $sRow['rewatch_seconds'],
                        'paused_seconds' => $sRow['paused_seconds'],
                        'buffering_seconds' => $sRow['buffering_seconds'],
                        'last_playback_speed' => $sRow['last_playback_speed'],
                        'qualified_counted' => $sRow['qualified_counted'],
                        'last_position_seconds' => $sRow['last_position_seconds'],
                        'last_sequence' => $sRow['last_sequence'],
                        'max_position_seconds' => $sRow['max_position_seconds'],
                        'watched_intervals' => json_encode($sRow['watched_intervals']),
                        'is_paused' => $sRow['is_paused'],
                        'paused_started_at' => $sRow['paused_started_at'],
                        'is_buffering' => $sRow['is_buffering'],
                        'buffering_started_at' => $sRow['buffering_started_at'],
                        'completed' => $sRow['completed'],
                        'end_reached' => $sRow['end_reached'],
                        'abandoned' => $sRow['abandoned'],
                        'last_heartbeat_at' => $sRow['last_heartbeat_at'],
                        'last_lifecycle_at' => $sRow['last_lifecycle_at'],
                        'first_started_at' => $sRow['first_started_at'],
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

            $dailyTable = $stagingRunId !== null ? 'analytics_content_daily_staging' : 'analytics_content_daily';
            foreach ($dailyCounters as $key => $counter) {
                $insertKey = [
                    'metric_date' => $counter['metric_date'],
                    'content_type' => $counter['content_type'],
                    'content_id' => $counter['content_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($stagingRunId !== null) {
                    $insertKey['run_id'] = $stagingRunId;
                } else {
                    $insertKey['id'] = (string) Str::uuid7();
                }
                DB::table($dailyTable)->insertOrIgnore($insertKey);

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

                $q = DB::table($dailyTable)
                    ->where('metric_date', $counter['metric_date'])
                    ->where('content_type', $counter['content_type'])
                    ->where('content_id', $counter['content_id']);
                if ($stagingRunId !== null) {
                    $q->where('run_id', $stagingRunId);
                }
                $q->update($updates);
            }

            $custTable = $stagingRunId !== null ? 'analytics_customer_daily_staging' : 'analytics_customer_daily';
            if (DB::getSchemaBuilder()->hasTable($custTable)) {
                foreach ($customerDailyCounters as $cCounter) {
                    $cInsert = [
                        'metric_date' => $cCounter['metric_date'],
                        'user_id' => $cCounter['user_id'],
                        'viewer_key' => $cCounter['viewer_key'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    if ($stagingRunId !== null) {
                        $cInsert['run_id'] = $stagingRunId;
                    } else {
                        $cInsert['id'] = (string) Str::uuid7();
                    }
                    DB::table($custTable)->insertOrIgnore($cInsert);

                    $cq = DB::table($custTable)
                        ->where('metric_date', $cCounter['metric_date'])
                        ->where('viewer_key', $cCounter['viewer_key']);
                    if ($stagingRunId !== null) {
                        $cq->where('run_id', $stagingRunId);
                    }
                    $cq->update([
                        'active_watch_seconds' => DB::raw('active_watch_seconds + '.(int) $cCounter['active_watch_seconds']),
                        'unique_coverage_seconds' => DB::raw('unique_coverage_seconds + '.(int) $cCounter['unique_coverage_seconds']),
                        'rewatch_seconds' => DB::raw('rewatch_seconds + '.(int) $cCounter['rewatch_seconds']),
                        'sessions_count' => DB::raw('sessions_count + '.(int) $cCounter['sessions_count']),
                        'updated_at' => $now,
                    ]);
                }
            }

            if ($retentionReachRows !== []) {
                foreach (array_chunk(array_values($retentionReachRows), 500) as $chunk) {
                    DB::table('analytics_retention_viewer_reach')->insertOrIgnore($chunk);
                }
            }

            $retDailyTable = $stagingRunId !== null ? 'analytics_content_retention_daily_staging' : 'analytics_content_retention_daily';
            foreach ($retentionDailyIncrements as $dRet) {
                $retInsert = [
                    'metric_date' => $dRet['metric_date'],
                    'content_type' => $dRet['content_type'],
                    'content_id' => $dRet['content_id'],
                    'media_version' => $dRet['media_version'],
                    'bucket_index' => $dRet['bucket_index'],
                    'bucket_start_sec' => $dRet['bucket_start_sec'],
                    'bucket_end_sec' => $dRet['bucket_end_sec'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($stagingRunId !== null) {
                    $retInsert['run_id'] = $stagingRunId;
                } else {
                    $retInsert['id'] = (string) Str::uuid7();
                }
                DB::table($retDailyTable)->insertOrIgnore($retInsert);

                $dailyReach = DB::table('analytics_retention_viewer_reach')
                    ->where('metric_date', $dRet['metric_date'])
                    ->where('content_type', $dRet['content_type'])
                    ->where('content_id', $dRet['content_id'])
                    ->where('media_version', $dRet['media_version'])
                    ->where('bucket_index', $dRet['bucket_index'])
                    ->distinct()
                    ->count('viewer_key');

                $rq = DB::table($retDailyTable)
                    ->where('metric_date', $dRet['metric_date'])
                    ->where('content_type', $dRet['content_type'])
                    ->where('content_id', $dRet['content_id'])
                    ->where('media_version', $dRet['media_version'])
                    ->where('bucket_index', $dRet['bucket_index']);
                if ($stagingRunId !== null) {
                    $rq->where('run_id', $stagingRunId);
                }
                $rq->update([
                    'viewers_reached' => $dailyReach,
                    'watch_seconds' => DB::raw('watch_seconds + '.(int) $dRet['watch_seconds']),
                    'replay_count' => DB::raw('replay_count + '.(int) $dRet['replay_count']),
                    'seek_forward_count' => DB::raw('seek_forward_count + '.(int) $dRet['seek_forward_count']),
                    'seek_backward_count' => DB::raw('seek_backward_count + '.(int) $dRet['seek_backward_count']),
                    'abandonment_count' => DB::raw('abandonment_count + '.(int) $dRet['abandonment_count']),
                    'updated_at' => $now,
                ]);
            }

            if ($updateCumulativeRetention) {
                foreach ($retentionIncrements as $key => $ret) {
                    DB::table('analytics_content_retention')->insertOrIgnore([
                        'id' => (string) Str::uuid7(),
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
                            ->distinct()
                            ->count('viewer_key')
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
            }

            if ($claimToken !== null) {
                DB::table('analytics_events')
                    ->whereIn('id', $events->pluck('id')->all())
                    ->where('claim_token', $claimToken)
                    ->update(['processed_at' => $now, 'claim_token' => null, 'claimed_at' => null]);
            }

            return $events->count();
        });
    }

    /**
     * @return array<string, ?int>
     */
    private function resolveDurationsForEvents(\Illuminate\Support\Collection $events): array
    {
        $byType = [];
        foreach ($events as $e) {
            if ($e->content_type && $e->content_id) {
                $byType[(string) $e->content_type][] = (string) $e->content_id;
            }
        }
        $durations = [];
        $entIds = array_values(array_unique(array_merge($byType['movie'] ?? [], $byType['tvshow'] ?? [], $byType['trailer'] ?? [], $byType['clip'] ?? [])));
        if ($entIds !== []) {
            foreach (DB::table('entertainments')->whereIn('id', $entIds)->get(['id', 'duration']) as $r) {
                $sec = $this->parseDurationToSeconds($r->duration);
                foreach (['movie', 'tvshow', 'trailer', 'clip'] as $t) {
                    $durations[$t.':'.$r->id] = $sec;
                }
            }
        }
        if (! empty($byType['episode'])) {
            foreach (DB::table('episodes')->whereIn('id', array_unique($byType['episode']))->get(['id', 'duration']) as $r) {
                $durations['episode:'.$r->id] = $this->parseDurationToSeconds($r->duration);
            }
        }
        if (! empty($byType['video'])) {
            foreach (DB::table('videos')->whereIn('id', array_unique($byType['video']))->get(['id', 'duration']) as $r) {
                $durations['video:'.$r->id] = $this->parseDurationToSeconds($r->duration);
            }
        }

        return $durations;
    }

    private function parseDurationToSeconds(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            $val = (int) $raw;

            return $val > 0 ? ($val > 600 ? $val : $val * 60) : null;
        }
        $parts = array_map('intval', explode(':', trim((string) $raw)));
        if (count($parts) === 3) {
            return ($parts[0] * 3600) + ($parts[1] * 60) + $parts[2];
        }
        if (count($parts) === 2) {
            return ($parts[0] * 60) + $parts[1];
        }

        return null;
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

    /** @return list<array{0: int, 1: int}> */
    private function uncoveredIntervals(array $intervals, int $start, int $end): array
    {
        if ($end <= $start) {
            return [];
        }

        usort($intervals, static fn (array $a, array $b): int => (int) $a[0] <=> (int) $b[0]);
        $uncovered = [];
        $cursor = $start;

        foreach ($intervals as $interval) {
            $coveredStart = max($start, (int) ($interval[0] ?? 0));
            $coveredEnd = min($end, (int) ($interval[1] ?? 0));
            if ($coveredEnd <= $cursor || $coveredStart >= $end) {
                continue;
            }
            if ($coveredStart > $cursor) {
                $uncovered[] = [$cursor, $coveredStart];
            }
            $cursor = max($cursor, $coveredEnd);
            if ($cursor >= $end) {
                break;
            }
        }

        if ($cursor < $end) {
            $uncovered[] = [$cursor, $end];
        }

        return $uncovered;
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
