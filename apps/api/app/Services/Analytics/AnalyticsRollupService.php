<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Analytics ingestion rollup and durable staged backfill engine.
 *
 * Daily customer session metrics (`analytics_customer_daily.sessions_count`)
 * count session starts (`playback_started`) on the start Asia/Dhaka business day
 * and are never duplicated across midnight boundaries, while watch time,
 * coverage, rewatch time, and retention bucket durations split proportionally
 * across exact Asia/Dhaka calendar day boundaries.
 */
final class AnalyticsRollupService
{
    private const BUCKET_SECONDS = 30;
    private const QUALIFIED_VIEW_SECONDS = 30;
    private const MAX_CONTINUOUS_STEP_SECONDS = 90;
    private const MAX_PLAYBACK_SPEED = 2.5;
    public const BACKFILL_POLICY_VERSION = 'v3-staged-exact-interval';

    public function __construct(
        private readonly ?AnalyticsProcessingLease $leaseService = null,
    ) {}

    private function leaseManager(): AnalyticsProcessingLease
    {
        return $this->leaseService ?? app(AnalyticsProcessingLease::class);
    }

    public function runIncremental(int $batchSize = 1000): array
    {
        $lease = $this->leaseManager()->acquire('analytics_rollup_incremental', 20);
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

            $activeBackfills = DB::table('analytics_aggregation_runs')
                ->where('job_name', 'analytics_rollup_backfill')
                ->whereIn('stage_status', ['staging', 'publishing'])
                ->get(['id', 'window_start', 'window_end']);

            $backfillWindows = [];
            $backfillSessionIds = [];
            if ($activeBackfills->isNotEmpty()) {
                foreach ($activeBackfills as $bf) {
                    if ($bf->window_start !== null && $bf->window_end !== null) {
                        $backfillWindows[] = [$bf->window_start, $bf->window_end];
                    }
                }
                if (Schema::hasTable('analytics_backfill_session_snapshots')) {
                    $backfillSessionIds = DB::table('analytics_backfill_session_snapshots')
                        ->whereIn('run_id', $activeBackfills->pluck('id')->all())
                        ->pluck('playback_session_id')
                        ->unique()
                        ->values()
                        ->all();
                }
            }

            $eligibleQuery = DB::table('analytics_events')
                ->whereNull('processed_at')
                ->whereNull('claim_token');

            if ($backfillWindows !== [] || $backfillSessionIds !== []) {
                $eligibleQuery->whereNot(function ($conflict) use ($backfillWindows, $backfillSessionIds): void {
                    foreach ($backfillWindows as [$wStart, $wEnd]) {
                        $conflict->orWhereBetween('occurred_at', [$wStart, $wEnd]);
                    }
                    if ($backfillSessionIds !== []) {
                        $conflict->orWhereIn('playback_session_id', $backfillSessionIds);
                    }
                });
            }

            $deferredCount = 0;
            if ($backfillWindows !== [] || $backfillSessionIds !== []) {
                $deferredCount = DB::table('analytics_events')
                    ->whereNull('processed_at')
                    ->whereNull('claim_token')
                    ->where(function ($conflict) use ($backfillWindows, $backfillSessionIds): void {
                        foreach ($backfillWindows as [$wStart, $wEnd]) {
                            $conflict->orWhereBetween('occurred_at', [$wStart, $wEnd]);
                        }
                        if ($backfillSessionIds !== []) {
                            $conflict->orWhereIn('playback_session_id', $backfillSessionIds);
                        }
                    })
                    ->count();
            }

            $ids = (clone $eligibleQuery)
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

                return [
                    'run_id' => $runId,
                    'status' => 'completed',
                    'events_processed' => 0,
                    'deferred_for_backfill' => $deferredCount,
                ];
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
                return [
                    'status' => 'completed',
                    'events_processed' => 0,
                    'deferred_for_backfill' => $deferredCount,
                ];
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
                $this->leaseManager()->assertAndRenew($lease);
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
                'deferred_for_backfill' => $deferredCount,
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
            $this->leaseManager()->release($lease);
        }
    }

    /**
     * Durable staged historical backfill with isolated staging tables, pre-reconstruction
     * session snapshots, event-cursor resumption, and atomic lease-fenced publication.
     */
    public function runBackfill(
        string $fromDate,
        string $toDate,
        int $chunkSize = 1000,
        ?string $resumeRunId = null,
        ?callable $afterStageBatch = null,
        ?callable $beforePublish = null,
    ): array {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The analytics backfill chunk size must be greater than zero.');
        }

        $requiredStagingTables = [
            'analytics_content_daily_staging',
            'analytics_content_retention_daily_staging',
            'analytics_customer_daily_staging',
            'analytics_session_rollups_staging',
            'analytics_backfill_session_snapshots',
            'analytics_daily_viewer_uniques_staging',
            'analytics_retention_viewer_reach_staging',
            'analytics_backfill_processed_events_staging',
        ];
        foreach ($requiredStagingTables as $tbl) {
            if (! Schema::hasTable($tbl)) {
                throw new \RuntimeException("Required analytics staging table [{$tbl}] is missing; run migrations instead of non-staged historical reconstruction.");
            }
        }

        $lease = $this->leaseManager()->acquire('analytics_rollup_backfill', 20);
        if ($lease === null) {
            return ['status' => 'skipped_locked', 'events_processed' => 0];
        }

        $lockOwner = $lease['owner'];

        try {
            $fromDhaka = Carbon::parse($fromDate, 'Asia/Dhaka')->toDateString();
            $toDhaka = Carbon::parse($toDate, 'Asia/Dhaka')->toDateString();
            $fromUtc = Carbon::parse($fromDate, 'Asia/Dhaka')->startOfDay()->utc();
            $toUtc = Carbon::parse($toDate, 'Asia/Dhaka')->endOfDay()->utc();
            if ($fromDhaka > $toDhaka) {
                throw new \InvalidArgumentException('The analytics backfill start date must not be after its end date.');
            }

            $runId = $resumeRunId ?: (string) Str::uuid7();
            $completedSessionId = null;
            $currentGroupSessionId = null;
            $sessionEventCursorAt = null;
            $sessionEventCursorId = '';
            $nonSessionCursorAt = null;
            $nonSessionCursorId = '';
            $phase = 'sessions';
            $total = 0;
            $prunedHistoryDetected = false;

            if ($resumeRunId !== null) {
                $existingRun = DB::table('analytics_aggregation_runs')->where('id', $resumeRunId)->first();
                if (! $existingRun || $existingRun->job_name !== 'analytics_rollup_backfill' || $existingRun->stage_status !== 'staging') {
                    throw new \InvalidArgumentException("Analytics backfill run [{$resumeRunId}] is not resumable.");
                }
                if ((string) ($existingRun->from_date ?? '') !== $fromDhaka || (string) ($existingRun->to_date ?? '') !== $toDhaka) {
                    throw new \InvalidArgumentException(sprintf(
                        'Cannot resume analytics backfill [%s]: requested window %s..%s does not match original window %s..%s.',
                        $resumeRunId,
                        $fromDhaka,
                        $toDhaka,
                        (string) ($existingRun->from_date ?? ''),
                        (string) ($existingRun->to_date ?? ''),
                    ));
                }
                if ((string) ($existingRun->policy_version ?? '') !== self::BACKFILL_POLICY_VERSION || $existingRun->input_cutoff_at === null) {
                    throw new \InvalidArgumentException("Analytics backfill run [{$resumeRunId}] has an incompatible policy version or missing input cutoff.");
                }

                $inputCutoffAt = Carbon::parse((string) $existingRun->input_cutoff_at, 'UTC');
                $phase = (string) ($existingRun->processing_phase ?: 'sessions');
                $completedSessionId = $existingRun->last_processed_session_id ?: null;
                $currentGroupSessionId = $existingRun->current_group_session_id ?: null;
                $sessionEventCursorAt = $existingRun->last_processed_event_at
                    ? Carbon::parse((string) $existingRun->last_processed_event_at, 'UTC')
                    : null;
                $sessionEventCursorId = (string) ($existingRun->last_processed_event_id ?? '');
                $nonSessionCursorAt = $existingRun->non_session_last_event_at
                    ? Carbon::parse((string) $existingRun->non_session_last_event_at, 'UTC')
                    : null;
                $nonSessionCursorId = (string) ($existingRun->non_session_last_event_id ?? '');
                $total = (int) $existingRun->events_processed;
                $prunedHistoryDetected = (bool) ($existingRun->pruned_history_detected ?? false);

                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->update([
                        'status' => 'running',
                        'lock_owner' => $lockOwner,
                        'error_message' => null,
                        'updated_at' => now('UTC'),
                    ]);
            } else {
                $inputCutoffAt = now('UTC');
                DB::table('analytics_aggregation_runs')->insert([
                    'id' => $runId,
                    'job_name' => 'analytics_rollup_backfill',
                    'from_date' => $fromDhaka,
                    'to_date' => $toDhaka,
                    'input_cutoff_at' => $inputCutoffAt,
                    'window_start' => $fromUtc,
                    'window_end' => $toUtc,
                    'status' => 'running',
                    'stage_status' => 'staging',
                    'processing_phase' => 'sessions',
                    'events_processed' => 0,
                    'checkpoint_cursor' => 0,
                    'pruned_history_detected' => false,
                    'is_authoritative' => false,
                    'policy_version' => self::BACKFILL_POLICY_VERSION,
                    'lock_owner' => $lockOwner,
                    'started_at' => $inputCutoffAt,
                    'created_at' => $inputCutoffAt,
                    'updated_at' => $inputCutoffAt,
                ]);
            }

            if ($phase === 'sessions') {
                $sessionQuery = DB::table('analytics_events')
                    ->whereBetween('occurred_at', [$fromUtc, $toUtc])
                    ->where('received_at', '<=', $inputCutoffAt)
                    ->whereNotNull('playback_session_id');
                if ($completedSessionId !== null && $completedSessionId !== '') {
                    $sessionQuery->where('playback_session_id', '>', $completedSessionId);
                }

                $sessionQuery->select('playback_session_id')
                    ->distinct()
                    ->orderBy('playback_session_id')
                    ->chunk(250, function ($sessionRows) use (
                        $inputCutoffAt,
                        $fromDhaka,
                        $toDhaka,
                        $chunkSize,
                        $runId,
                        $lockOwner,
                        $lease,
                        &$total,
                        &$prunedHistoryDetected,
                        &$currentGroupSessionId,
                        &$sessionEventCursorAt,
                        &$sessionEventCursorId,
                        $afterStageBatch,
                    ): void {
                        $sessionIds = $sessionRows->pluck('playback_session_id')->all();
                        $groupEndSid = (string) end($sessionIds);
                        $nowUtc = now('UTC');

                        // Capture immutable pre-reconstruction snapshots of live session rollups (without deleting live rows!)
                        DB::transaction(function () use ($sessionIds, $runId, $lockOwner, $groupEndSid, $nowUtc, $lease): void {
                            $this->leaseManager()->assertAndRenew($lease);

                            $liveSnapshots = DB::table('analytics_session_rollups')
                                ->whereIn('playback_session_id', $sessionIds)
                                ->get();
                            if ($liveSnapshots->isNotEmpty()) {
                                $snapRows = $liveSnapshots->map(fn (object $s): array => [
                                    'run_id' => $runId,
                                    'playback_session_id' => $s->playback_session_id,
                                    'snapshot_payload' => json_encode($s, JSON_THROW_ON_ERROR),
                                    'history_pruned' => false,
                                    'snapshot_captured_at' => $nowUtc,
                                    'created_at' => $nowUtc,
                                ])->all();
                                foreach (array_chunk($snapRows, 250) as $chunk) {
                                    DB::table('analytics_backfill_session_snapshots')->insertOrIgnore($chunk);
                                }
                            }

                            DB::table('analytics_aggregation_runs')
                                ->where('id', $runId)
                                ->where('lock_owner', $lockOwner)
                                ->update([
                                    'current_group_session_id' => $groupEndSid,
                                    'updated_at' => $nowUtc,
                                ]);
                        }, attempts: 1);

                        $historyBase = DB::table('analytics_events')
                            ->whereIn('playback_session_id', $sessionIds)
                            ->where('received_at', '<=', $inputCutoffAt);

                        $resumingThisGroup = ($currentGroupSessionId === $groupEndSid && $sessionEventCursorAt !== null);
                        if ($resumingThisGroup) {
                            $lastOccurred = $sessionEventCursorAt->copy();
                            $lastId = $sessionEventCursorId;
                            $sessionEventCursorAt = null;
                            $sessionEventCursorId = '';
                        } else {
                            $firstOccurred = (clone $historyBase)->min('occurred_at');
                            $lastOccurred = $firstOccurred
                                ? Carbon::parse((string) $firstOccurred, 'UTC')->subMicrosecond()
                                : $inputCutoffAt->copy()->subYears(50);
                            $lastId = '';
                        }

                        while (true) {
                            $batch = (clone $historyBase)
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

                            DB::transaction(function () use (
                                $batch,
                                $lease,
                                $fromDhaka,
                                $toDhaka,
                                $runId,
                                $lockOwner,
                                &$total,
                                &$prunedHistoryDetected,
                            ): void {
                                $this->leaseManager()->assertAndRenew($lease);

                                $batchEventIds = $batch->pluck('id')->all();
                                $alreadyStagedIds = DB::table('analytics_backfill_processed_events_staging')
                                    ->where('run_id', $runId)
                                    ->whereIn('event_id', $batchEventIds)
                                    ->pluck('event_id')
                                    ->all();
                                $alreadyMap = array_flip($alreadyStagedIds);
                                $unseenBatch = $batch->filter(fn ($e): bool => ! isset($alreadyMap[(string) $e->id]))->values();

                                if ($unseenBatch->isNotEmpty()) {
                                    $this->processEventCollection($unseenBatch, null, false, $lease, [$fromDhaka, $toDhaka], $runId);
                                    $now = now('UTC');
                                    $stagedMarkers = $unseenBatch->map(fn ($e): array => [
                                        'run_id' => $runId,
                                        'event_id' => (string) $e->id,
                                        'created_at' => $now,
                                    ])->all();
                                    foreach (array_chunk($stagedMarkers, 500) as $chunk) {
                                        DB::table('analytics_backfill_processed_events_staging')->insertOrIgnore($chunk);
                                    }
                                    $total += $unseenBatch->count();
                                }

                                $last = $batch->last();
                                $lastAt = Carbon::parse((string) $last->occurred_at, 'UTC');

                                DB::table('analytics_aggregation_runs')
                                    ->where('id', $runId)
                                    ->where('lock_owner', $lockOwner)
                                    ->update([
                                        'events_processed' => $total,
                                        'checkpoint_cursor' => $total,
                                        'last_processed_event_at' => $lastAt->toDateTimeString(),
                                        'last_processed_event_id' => (string) $last->id,
                                        'pruned_history_detected' => $prunedHistoryDetected,
                                        'updated_at' => now('UTC'),
                                    ]);
                            }, attempts: 1);

                            $last = $batch->last();
                            $lastOccurred = Carbon::parse((string) $last->occurred_at, 'UTC');
                            $lastId = (string) $last->id;

                            if ($afterStageBatch !== null) {
                                $afterStageBatch('sessions', $groupEndSid, $batch);
                            }

                            if ($batch->count() < $chunkSize) {
                                break;
                            }
                        }

                        // Advance completed-session checkpoint ONLY after the entire group finishes
                        DB::transaction(function () use (
                            $sessionIds,
                            $inputCutoffAt,
                            $groupEndSid,
                            $runId,
                            $lockOwner,
                            $lease,
                            &$prunedHistoryDetected,
                        ): void {
                            $this->leaseManager()->assertAndRenew($lease);

                            if ($this->reconcileStagedSessionSnapshots($runId, $sessionIds, $inputCutoffAt)) {
                                $prunedHistoryDetected = true;
                            }

                            DB::table('analytics_aggregation_runs')
                                ->where('id', $runId)
                                ->where('lock_owner', $lockOwner)
                                ->update([
                                    'last_processed_session_id' => $groupEndSid,
                                    'current_group_session_id' => null,
                                    'last_processed_event_at' => null,
                                    'last_processed_event_id' => null,
                                    'pruned_history_detected' => $prunedHistoryDetected,
                                    'updated_at' => now('UTC'),
                                ]);
                        }, attempts: 1);
                    });

                // Detect sessions whose raw events inside this window were completely pruned while live session rollups exist
                DB::transaction(function () use ($runId, $fromUtc, $toUtc, $inputCutoffAt, $lockOwner, $lease, &$prunedHistoryDetected): void {
                    $this->leaseManager()->assertAndRenew($lease);

                    $alreadySnapshotted = DB::table('analytics_backfill_session_snapshots')
                        ->where('run_id', $runId)
                        ->pluck('playback_session_id')
                        ->all();

                    $orphanedLive = DB::table('analytics_session_rollups')
                        ->where(function ($q) use ($fromUtc, $toUtc): void {
                            $q->whereBetween('first_started_at', [$fromUtc, $toUtc])
                                ->orWhereBetween('last_heartbeat_at', [$fromUtc, $toUtc]);
                        })
                        ->when($alreadySnapshotted !== [], fn ($q) => $q->whereNotIn('playback_session_id', $alreadySnapshotted))
                        ->get();

                    $now = now('UTC');
                    foreach ($orphanedLive as $snap) {
                        $hasEvents = DB::table('analytics_events')
                            ->where('playback_session_id', $snap->playback_session_id)
                            ->where('received_at', '<=', $inputCutoffAt)
                            ->exists();
                        if ($hasEvents) {
                            continue;
                        }
                        $prunedHistoryDetected = true;
                        DB::table('analytics_backfill_session_snapshots')->insertOrIgnore([
                            'run_id' => $runId,
                            'playback_session_id' => $snap->playback_session_id,
                            'snapshot_payload' => json_encode($snap, JSON_THROW_ON_ERROR),
                            'history_pruned' => true,
                            'snapshot_captured_at' => $now,
                            'created_at' => $now,
                        ]);
                        $this->upsertStagedSessionFromSnapshot($runId, $snap, $now);
                    }

                    DB::table('analytics_aggregation_runs')
                        ->where('id', $runId)
                        ->where('lock_owner', $lockOwner)
                        ->update([
                            'processing_phase' => 'non_session',
                            'pruned_history_detected' => $prunedHistoryDetected,
                            'updated_at' => $now,
                        ]);
                }, attempts: 1);

                $phase = 'non_session';
            }

            if ($phase === 'non_session') {
                $nonSessionBase = DB::table('analytics_events')
                    ->whereBetween('occurred_at', [$fromUtc, $toUtc])
                    ->where('received_at', '<=', $inputCutoffAt)
                    ->whereNull('playback_session_id');

                if ($nonSessionCursorAt !== null) {
                    $lastOccurred = $nonSessionCursorAt->copy();
                    $lastId = $nonSessionCursorId;
                } else {
                    $firstNonSessionAt = (clone $nonSessionBase)->min('occurred_at');
                    $lastOccurred = $firstNonSessionAt
                        ? Carbon::parse((string) $firstNonSessionAt, 'UTC')->subMicrosecond()
                        : $fromUtc->copy()->subSecond();
                    $lastId = '';
                }

                while (true) {
                    $batch = (clone $nonSessionBase)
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

                    DB::transaction(function () use (
                        $batch,
                        $lease,
                        $fromDhaka,
                        $toDhaka,
                        $runId,
                        $lockOwner,
                        &$total,
                    ): void {
                        $this->leaseManager()->assertAndRenew($lease);

                        $batchEventIds = $batch->pluck('id')->all();
                        $alreadyStagedIds = DB::table('analytics_backfill_processed_events_staging')
                            ->where('run_id', $runId)
                            ->whereIn('event_id', $batchEventIds)
                            ->pluck('event_id')
                            ->all();
                        $alreadyMap = array_flip($alreadyStagedIds);
                        $unseenBatch = $batch->filter(fn ($e): bool => ! isset($alreadyMap[(string) $e->id]))->values();

                        if ($unseenBatch->isNotEmpty()) {
                            $this->processEventCollection($unseenBatch, null, false, $lease, [$fromDhaka, $toDhaka], $runId);
                            $now = now('UTC');
                            $stagedMarkers = $unseenBatch->map(fn ($e): array => [
                                'run_id' => $runId,
                                'event_id' => (string) $e->id,
                                'created_at' => $now,
                            ])->all();
                            foreach (array_chunk($stagedMarkers, 500) as $chunk) {
                                DB::table('analytics_backfill_processed_events_staging')->insertOrIgnore($chunk);
                            }
                            $total += $unseenBatch->count();
                        }

                        $last = $batch->last();
                        $lastAt = Carbon::parse((string) $last->occurred_at, 'UTC');

                        DB::table('analytics_aggregation_runs')
                            ->where('id', $runId)
                            ->where('lock_owner', $lockOwner)
                            ->update([
                                'events_processed' => $total,
                                'checkpoint_cursor' => $total,
                                'non_session_last_event_at' => $lastAt->toDateTimeString(),
                                'non_session_last_event_id' => (string) $last->id,
                                'updated_at' => now('UTC'),
                            ]);
                    }, attempts: 1);

                    $last = $batch->last();
                    $lastOccurred = Carbon::parse((string) $last->occurred_at, 'UTC');
                    $lastId = (string) $last->id;

                    if ($afterStageBatch !== null) {
                        $afterStageBatch('non_session', null, $batch);
                    }

                    if ($batch->count() < $chunkSize) {
                        break;
                    }
                }

                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->where('lock_owner', $lockOwner)
                    ->update(['processing_phase' => 'publishing', 'updated_at' => now('UTC')]);
            }

            if ($beforePublish !== null) {
                $beforePublish($runId);
            }

            // Atomic Publication Phase: publish ALL staged datasets together under exclusive lease fence
            DB::transaction(function () use (
                $fromDhaka,
                $toDhaka,
                $fromUtc,
                $toUtc,
                $inputCutoffAt,
                $runId,
                $lockOwner,
                $lease,
                $total,
                $prunedHistoryDetected,
            ): void {
                $this->leaseManager()->assertAndRenew($lease);

                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->where('lock_owner', $lockOwner)
                    ->update([
                        'stage_status' => 'publishing',
                        'processing_phase' => 'publishing',
                        'updated_at' => now('UTC'),
                    ]);

                $now = now('UTC');

                // 1. Publish session rollups from staging -> live analytics_session_rollups
                DB::table('analytics_session_rollups_staging')
                    ->where('run_id', $runId)
                    ->orderBy('playback_session_id')
                    ->chunk(250, function ($stagedSessions) use ($now): void {
                        foreach ($stagedSessions as $s) {
                            DB::table('analytics_session_rollups')->updateOrInsert(
                                ['playback_session_id' => $s->playback_session_id],
                                [
                                    'user_id' => $s->user_id,
                                    'viewer_key' => $s->viewer_key,
                                    'content_type' => $s->content_type,
                                    'content_id' => $s->content_id,
                                    'media_version' => $s->media_version,
                                    'content_duration_seconds' => $s->content_duration_seconds,
                                    'accumulated_watched_seconds' => (int) $s->accumulated_watched_seconds,
                                    'unique_coverage_seconds' => (int) $s->unique_coverage_seconds,
                                    'rewatch_coverage_seconds' => (int) $s->rewatch_coverage_seconds,
                                    'rewatch_seconds' => (int) $s->rewatch_seconds,
                                    'paused_seconds' => (int) $s->paused_seconds,
                                    'buffering_seconds' => (int) $s->buffering_seconds,
                                    'last_playback_speed' => (float) $s->last_playback_speed,
                                    'qualified_counted' => (bool) $s->qualified_counted,
                                    'last_position_seconds' => (int) $s->last_position_seconds,
                                    'last_sequence' => (int) $s->last_sequence,
                                    'max_position_seconds' => (int) $s->max_position_seconds,
                                    'watched_intervals' => $s->watched_intervals,
                                    'is_paused' => (bool) $s->is_paused,
                                    'paused_started_at' => $s->paused_started_at,
                                    'is_buffering' => (bool) $s->is_buffering,
                                    'buffering_started_at' => $s->buffering_started_at,
                                    'completed' => (bool) $s->completed,
                                    'end_reached' => (bool) $s->end_reached,
                                    'abandoned' => (bool) $s->abandoned,
                                    'last_heartbeat_at' => $s->last_heartbeat_at,
                                    'last_lifecycle_at' => $s->last_lifecycle_at,
                                    'first_started_at' => $s->first_started_at,
                                    'updated_at' => $now,
                                    'created_at' => $s->created_at ?? $now,
                                ]
                            );
                        }
                    });

                // 2. Publish daily viewer uniques & retention viewer reach
                if (! $prunedHistoryDetected) {
                    DB::table('analytics_daily_viewer_uniques')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                }
                DB::table('analytics_daily_viewer_uniques_staging')
                    ->where('run_id', $runId)
                    ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                    ->orderBy('metric_date')
                    ->chunk(500, function ($rows) use ($now): void {
                        $inserts = $rows->map(fn ($r): array => [
                            'metric_date' => $r->metric_date,
                            'content_type' => $r->content_type,
                            'content_id' => $r->content_id,
                            'viewer_key' => $r->viewer_key,
                            'is_authenticated' => (bool) $r->is_authenticated,
                            'created_at' => $r->created_at ?? $now,
                        ])->all();
                        if ($inserts !== []) {
                            DB::table('analytics_daily_viewer_uniques')->insertOrIgnore($inserts);
                        }
                    });

                if (! $prunedHistoryDetected) {
                    DB::table('analytics_retention_viewer_reach')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                }
                DB::table('analytics_retention_viewer_reach_staging')
                    ->where('run_id', $runId)
                    ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                    ->orderBy('metric_date')
                    ->chunk(500, function ($rows) use ($now): void {
                        $inserts = $rows->map(fn ($r): array => [
                            'metric_date' => $r->metric_date,
                            'content_type' => $r->content_type,
                            'content_id' => $r->content_id,
                            'media_version' => $r->media_version,
                            'bucket_index' => (int) $r->bucket_index,
                            'viewer_key' => $r->viewer_key,
                            'created_at' => $r->created_at ?? $now,
                        ])->all();
                        if ($inserts !== []) {
                            DB::table('analytics_retention_viewer_reach')->insertOrIgnore($inserts);
                        }
                    });

                // 3. Publish content daily aggregates (preserving existing metrics when pruned history was detected)
                if (! $prunedHistoryDetected) {
                    DB::table('analytics_content_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                }
                DB::table('analytics_content_daily_staging')
                    ->where('run_id', $runId)
                    ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                    ->orderBy('metric_date')
                    ->orderBy('content_type')
                    ->orderBy('content_id')
                    ->chunk(500, function ($stagedRows) use ($now, $prunedHistoryDetected): void {
                        foreach ($stagedRows as $row) {
                            $liveUniqueCount = (int) DB::table('analytics_daily_viewer_uniques')
                                ->where('metric_date', $row->metric_date)
                                ->where('content_type', $row->content_type)
                                ->where('content_id', $row->content_id)
                                ->count();

                            if (! $prunedHistoryDetected) {
                                DB::table('analytics_content_daily')->insert([
                                    'id' => (string) Str::uuid7(),
                                    'metric_date' => $row->metric_date,
                                    'content_type' => $row->content_type,
                                    'content_id' => $row->content_id,
                                    'impressions' => (int) $row->impressions,
                                    'detail_visits' => (int) $row->detail_visits,
                                    'playback_requests' => (int) $row->playback_requests,
                                    'playback_starts' => (int) $row->playback_starts,
                                    'qualified_views' => (int) $row->qualified_views,
                                    'unique_viewers' => $liveUniqueCount > 0 ? $liveUniqueCount : (int) $row->unique_viewers,
                                    'total_watch_seconds' => (int) $row->total_watch_seconds,
                                    'completions' => (int) $row->completions,
                                    'early_abandonments' => (int) $row->early_abandonments,
                                    'watchlist_adds' => (int) $row->watchlist_adds,
                                    'favorites' => (int) $row->favorites,
                                    'playback_errors' => (int) $row->playback_errors,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);
                                continue;
                            }

                            $existing = DB::table('analytics_content_daily')
                                ->where('metric_date', $row->metric_date)
                                ->where('content_type', $row->content_type)
                                ->where('content_id', $row->content_id)
                                ->first();

                            if (! $existing) {
                                DB::table('analytics_content_daily')->insert([
                                    'id' => (string) Str::uuid7(),
                                    'metric_date' => $row->metric_date,
                                    'content_type' => $row->content_type,
                                    'content_id' => $row->content_id,
                                    'impressions' => (int) $row->impressions,
                                    'detail_visits' => (int) $row->detail_visits,
                                    'playback_requests' => (int) $row->playback_requests,
                                    'playback_starts' => (int) $row->playback_starts,
                                    'qualified_views' => (int) $row->qualified_views,
                                    'unique_viewers' => max((int) $row->unique_viewers, $liveUniqueCount),
                                    'total_watch_seconds' => (int) $row->total_watch_seconds,
                                    'completions' => (int) $row->completions,
                                    'early_abandonments' => (int) $row->early_abandonments,
                                    'watchlist_adds' => (int) $row->watchlist_adds,
                                    'favorites' => (int) $row->favorites,
                                    'playback_errors' => (int) $row->playback_errors,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);
                            } else {
                                DB::table('analytics_content_daily')
                                    ->where('id', $existing->id)
                                    ->update([
                                        'impressions' => max((int) $existing->impressions, (int) $row->impressions),
                                        'detail_visits' => max((int) $existing->detail_visits, (int) $row->detail_visits),
                                        'playback_requests' => max((int) $existing->playback_requests, (int) $row->playback_requests),
                                        'playback_starts' => max((int) $existing->playback_starts, (int) $row->playback_starts),
                                        'qualified_views' => max((int) $existing->qualified_views, (int) $row->qualified_views),
                                        'unique_viewers' => max((int) $existing->unique_viewers, (int) $row->unique_viewers, $liveUniqueCount),
                                        'total_watch_seconds' => max((int) $existing->total_watch_seconds, (int) $row->total_watch_seconds),
                                        'completions' => max((int) $existing->completions, (int) $row->completions),
                                        'early_abandonments' => max((int) $existing->early_abandonments, (int) $row->early_abandonments),
                                        'watchlist_adds' => max((int) $existing->watchlist_adds, (int) $row->watchlist_adds),
                                        'favorites' => max((int) $existing->favorites, (int) $row->favorites),
                                        'playback_errors' => max((int) $existing->playback_errors, (int) $row->playback_errors),
                                        'updated_at' => $now,
                                    ]);
                            }
                        }
                    });

                // 4. Publish content retention daily aggregates
                if (! $prunedHistoryDetected) {
                    DB::table('analytics_content_retention_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                }
                DB::table('analytics_content_retention_daily_staging')
                    ->where('run_id', $runId)
                    ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                    ->orderBy('metric_date')
                    ->orderBy('content_type')
                    ->orderBy('content_id')
                    ->chunk(500, function ($stagedRows) use ($now, $prunedHistoryDetected): void {
                        foreach ($stagedRows as $row) {
                            $liveReach = (int) DB::table('analytics_retention_viewer_reach')
                                ->where('metric_date', $row->metric_date)
                                ->where('content_type', $row->content_type)
                                ->where('content_id', $row->content_id)
                                ->where('media_version', $row->media_version)
                                ->where('bucket_index', $row->bucket_index)
                                ->distinct()
                                ->count('viewer_key');

                            if (! $prunedHistoryDetected) {
                                DB::table('analytics_content_retention_daily')->insert([
                                    'id' => (string) Str::uuid7(),
                                    'metric_date' => $row->metric_date,
                                    'content_type' => $row->content_type,
                                    'content_id' => $row->content_id,
                                    'media_version' => $row->media_version,
                                    'bucket_index' => (int) $row->bucket_index,
                                    'bucket_start_sec' => (int) $row->bucket_start_sec,
                                    'bucket_end_sec' => (int) $row->bucket_end_sec,
                                    'viewers_reached' => max((int) $row->viewers_reached, $liveReach),
                                    'watch_seconds' => (int) $row->watch_seconds,
                                    'replay_count' => (int) $row->replay_count,
                                    'seek_forward_count' => (int) $row->seek_forward_count,
                                    'seek_backward_count' => (int) $row->seek_backward_count,
                                    'abandonment_count' => (int) $row->abandonment_count,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);
                                continue;
                            }

                            $existing = DB::table('analytics_content_retention_daily')
                                ->where('metric_date', $row->metric_date)
                                ->where('content_type', $row->content_type)
                                ->where('content_id', $row->content_id)
                                ->where('media_version', $row->media_version)
                                ->where('bucket_index', $row->bucket_index)
                                ->first();

                            if (! $existing) {
                                DB::table('analytics_content_retention_daily')->insert([
                                    'id' => (string) Str::uuid7(),
                                    'metric_date' => $row->metric_date,
                                    'content_type' => $row->content_type,
                                    'content_id' => $row->content_id,
                                    'media_version' => $row->media_version,
                                    'bucket_index' => (int) $row->bucket_index,
                                    'bucket_start_sec' => (int) $row->bucket_start_sec,
                                    'bucket_end_sec' => (int) $row->bucket_end_sec,
                                    'viewers_reached' => max((int) $row->viewers_reached, $liveReach),
                                    'watch_seconds' => (int) $row->watch_seconds,
                                    'replay_count' => (int) $row->replay_count,
                                    'seek_forward_count' => (int) $row->seek_forward_count,
                                    'seek_backward_count' => (int) $row->seek_backward_count,
                                    'abandonment_count' => (int) $row->abandonment_count,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);
                            } else {
                                DB::table('analytics_content_retention_daily')
                                    ->where('id', $existing->id)
                                    ->update([
                                        'viewers_reached' => max((int) $existing->viewers_reached, (int) $row->viewers_reached, $liveReach),
                                        'watch_seconds' => max((int) $existing->watch_seconds, (int) $row->watch_seconds),
                                        'replay_count' => max((int) $existing->replay_count, (int) $row->replay_count),
                                        'seek_forward_count' => max((int) $existing->seek_forward_count, (int) $row->seek_forward_count),
                                        'seek_backward_count' => max((int) $existing->seek_backward_count, (int) $row->seek_backward_count),
                                        'abandonment_count' => max((int) $existing->abandonment_count, (int) $row->abandonment_count),
                                        'updated_at' => $now,
                                    ]);
                            }
                        }
                    });

                // 5. Publish customer daily aggregates
                if (Schema::hasTable('analytics_customer_daily')) {
                    if (! $prunedHistoryDetected) {
                        DB::table('analytics_customer_daily')->whereBetween('metric_date', [$fromDhaka, $toDhaka])->delete();
                    }
                    DB::table('analytics_customer_daily_staging')
                        ->where('run_id', $runId)
                        ->whereBetween('metric_date', [$fromDhaka, $toDhaka])
                        ->orderBy('metric_date')
                        ->orderBy('viewer_key')
                        ->chunk(500, function ($stagedRows) use ($now, $prunedHistoryDetected): void {
                            foreach ($stagedRows as $row) {
                                if (! $prunedHistoryDetected) {
                                    DB::table('analytics_customer_daily')->insert([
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
                                    ]);
                                    continue;
                                }

                                $existing = DB::table('analytics_customer_daily')
                                    ->where('metric_date', $row->metric_date)
                                    ->where('viewer_key', $row->viewer_key)
                                    ->first();
                                if (! $existing) {
                                    DB::table('analytics_customer_daily')->insert([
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
                                    ]);
                                } else {
                                    DB::table('analytics_customer_daily')
                                        ->where('id', $existing->id)
                                        ->update([
                                            'active_watch_seconds' => max((int) $existing->active_watch_seconds, (int) $row->active_watch_seconds),
                                            'unique_coverage_seconds' => max((int) $existing->unique_coverage_seconds, (int) $row->unique_coverage_seconds),
                                            'rewatch_seconds' => max((int) $existing->rewatch_seconds, (int) $row->rewatch_seconds),
                                            'sessions_count' => max((int) $existing->sessions_count, (int) $row->sessions_count),
                                            'updated_at' => $now,
                                        ]);
                                }
                            }
                        });
                }

                // 6. Rebuild cumulative retention & mark ONLY non-pruned in-window cutoff events as processed
                $this->rebuildCumulativeRetentionFromDaily();

                $prunedSessionIds = DB::table('analytics_backfill_session_snapshots')
                    ->where('run_id', $runId)
                    ->where('history_pruned', true)
                    ->pluck('playback_session_id')
                    ->all();

                DB::table('analytics_events')
                    ->whereBetween('occurred_at', [$fromUtc, $toUtc])
                    ->where('received_at', '<=', $inputCutoffAt)
                    ->whereNull('processed_at')
                    ->when($prunedSessionIds !== [], fn ($q) => $q->where(function ($sub) use ($prunedSessionIds): void {
                        $sub->whereNull('playback_session_id')
                            ->orWhereNotIn('playback_session_id', $prunedSessionIds);
                    }))
                    ->update([
                        'processed_at' => $now,
                        'claim_token' => null,
                        'claimed_at' => null,
                    ]);

                // 7. Purge run-scoped staging tables and record completion metadata
                $this->purgeRunStagingRows($runId);

                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->where('lock_owner', $lockOwner)
                    ->update([
                        'status' => 'completed',
                        'stage_status' => 'published',
                        'processing_phase' => 'published',
                        'events_processed' => $total,
                        'pruned_history_detected' => $prunedHistoryDetected,
                        'is_authoritative' => ! $prunedHistoryDetected,
                        'error_message' => $prunedHistoryDetected ? 'Completed with pruned source event history preserved from snapshots.' : null,
                        'finished_at' => $now,
                        'updated_at' => $now,
                    ]);
            }, attempts: 1);

            return [
                'run_id' => $runId,
                'status' => 'completed',
                'events_processed' => $total,
                'pruned_history_detected' => $prunedHistoryDetected,
                'is_authoritative' => ! $prunedHistoryDetected,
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
            $this->leaseManager()->release($lease);
        }
    }

    public function abandonBackfillRun(string $runId): void
    {
        $lease = $this->leaseManager()->acquire('analytics_backfill_abandon', 10);
        if ($lease === null) {
            throw new \RuntimeException('Analytics processing lease is active; cannot abandon backfill run concurrently.');
        }

        try {
            DB::transaction(function () use ($runId, $lease): void {
                $this->leaseManager()->assertAndRenew($lease);
                $this->purgeRunStagingRows($runId);
                DB::table('analytics_aggregation_runs')
                    ->where('id', $runId)
                    ->whereIn('stage_status', ['staging', 'publishing'])
                    ->update([
                        'status' => 'failed',
                        'stage_status' => 'abandoned',
                        'processing_phase' => 'abandoned',
                        'updated_at' => now('UTC'),
                    ]);
            });
        } finally {
            $this->leaseManager()->release($lease);
        }
    }

    private function purgeRunStagingRows(string $runId): void
    {
        foreach ([
            'analytics_content_daily_staging',
            'analytics_content_retention_daily_staging',
            'analytics_customer_daily_staging',
            'analytics_session_rollups_staging',
            'analytics_backfill_session_snapshots',
            'analytics_daily_viewer_uniques_staging',
            'analytics_retention_viewer_reach_staging',
            'analytics_backfill_processed_events_staging',
        ] as $tbl) {
            if (Schema::hasTable($tbl)) {
                DB::table($tbl)->where('run_id', $runId)->delete();
            }
        }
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

    /**
     * Reconcile durable pre-reconstruction snapshots against staged session reconstruction.
     * Detects pruned source history, preserves authoritative pre-reconstruction totals
     * and states in analytics_session_rollups_staging, and never mutates live rollups.
     *
     * @param list<string> $sessionIds
     */
    private function reconcileStagedSessionSnapshots(string $runId, array $sessionIds, Carbon $receivedBefore): bool
    {
        if ($sessionIds === []) {
            return false;
        }

        $snapRows = DB::table('analytics_backfill_session_snapshots')
            ->where('run_id', $runId)
            ->whereIn('playback_session_id', $sessionIds)
            ->get();

        $anyPruned = false;
        $now = now('UTC');

        foreach ($snapRows as $snapRecord) {
            $snapshot = json_decode((string) $snapRecord->snapshot_payload);
            if (! is_object($snapshot)) {
                continue;
            }

            $historyBounds = DB::table('analytics_events')
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->where('received_at', '<=', $receivedBefore)
                ->selectRaw('MIN(occurred_at) as first_event_at, MAX(CASE WHEN event_type = ? THEN occurred_at END) as last_heartbeat_at', ['playback_heartbeat'])
                ->first();
            $earliestPersistedEvent = $historyBounds->first_event_at ?? null;
            $latestPersistedHeartbeat = $historyBounds->last_heartbeat_at ?? null;
            $snapshotHeartbeat = ! empty($snapshot->last_heartbeat_at)
                ? Carbon::parse((string) $snapshot->last_heartbeat_at, 'UTC')
                : null;

            $rebuilt = DB::table('analytics_session_rollups_staging')
                ->where('run_id', $runId)
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->first();

            $historyWasPruned = (! empty($snapshot->first_started_at)
                && ($earliestPersistedEvent === null || Carbon::parse((string) $earliestPersistedEvent, 'UTC')->greaterThan(Carbon::parse((string) $snapshot->first_started_at, 'UTC'))))
                || ($snapshotHeartbeat !== null && ($latestPersistedHeartbeat === null || $snapshotHeartbeat->greaterThan(Carbon::parse((string) $latestPersistedHeartbeat, 'UTC'))))
                || ((int) ($snapshot->accumulated_watched_seconds ?? 0) > (int) ($rebuilt->accumulated_watched_seconds ?? 0))
                || ((int) ($snapshot->unique_coverage_seconds ?? 0) > (int) ($rebuilt->unique_coverage_seconds ?? 0));

            if (! $historyWasPruned) {
                continue;
            }

            $anyPruned = true;
            DB::table('analytics_backfill_session_snapshots')
                ->where('run_id', $runId)
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->update(['history_pruned' => true]);

            $hasUnprocessed = DB::table('analytics_events')
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->where('received_at', '<=', $receivedBefore)
                ->whereNull('processed_at')
                ->exists();

            if (! $rebuilt || $hasUnprocessed) {
                // Preserve exact pre-reconstruction live snapshot when history is pruned
                // and unprocessed events exist so runIncremental() can cleanly apply them on top.
                $this->upsertStagedSessionFromSnapshot($runId, $snapshot, $now);
                continue;
            }

            $rebuiltAt = ! empty($rebuilt->last_heartbeat_at)
                ? Carbon::parse((string) $rebuilt->last_heartbeat_at, 'UTC')
                : null;

            $intervals = json_decode((string) ($snapshot->watched_intervals ?? '[]'), true) ?: [];
            foreach (json_decode((string) ($rebuilt->watched_intervals ?? '[]'), true) ?: [] as $interval) {
                $intervals = $this->mergeInterval($intervals, $interval);
            }
            $uniqueCoverage = max(
                $this->sumIntervals($intervals),
                (int) ($snapshot->unique_coverage_seconds ?? 0),
                (int) ($rebuilt->unique_coverage_seconds ?? 0),
            );
            $rewatchCoverageSeconds = max((int) ($snapshot->rewatch_coverage_seconds ?? 0), (int) ($rebuilt->rewatch_coverage_seconds ?? 0));
            $rewatchSeconds = max((int) ($snapshot->rewatch_seconds ?? 0), (int) ($rebuilt->rewatch_seconds ?? 0));
            $snapshotIsNewer = $snapshotHeartbeat !== null && (! $rebuiltAt || $snapshotHeartbeat->greaterThanOrEqualTo($rebuiltAt));
            $latest = $snapshotIsNewer ? $snapshot : $rebuilt;

            DB::table('analytics_session_rollups_staging')
                ->where('run_id', $runId)
                ->where('playback_session_id', $snapshot->playback_session_id)
                ->update([
                    'unique_coverage_seconds' => $uniqueCoverage,
                    'rewatch_coverage_seconds' => $rewatchCoverageSeconds,
                    'rewatch_seconds' => $rewatchSeconds,
                    'accumulated_watched_seconds' => max((int) ($snapshot->accumulated_watched_seconds ?? 0), (int) ($rebuilt->accumulated_watched_seconds ?? 0)),
                    'paused_seconds' => max((int) ($snapshot->paused_seconds ?? 0), (int) ($rebuilt->paused_seconds ?? 0)),
                    'buffering_seconds' => max((int) ($snapshot->buffering_seconds ?? 0), (int) ($rebuilt->buffering_seconds ?? 0)),
                    'last_playback_speed' => (float) ($latest->last_playback_speed ?? 1.0),
                    'watched_intervals' => json_encode($intervals),
                    'max_position_seconds' => max((int) ($snapshot->max_position_seconds ?? 0), (int) ($rebuilt->max_position_seconds ?? 0)),
                    'last_position_seconds' => (int) ($latest->last_position_seconds ?? 0),
                    'last_sequence' => max((int) ($snapshot->last_sequence ?? 0), (int) ($rebuilt->last_sequence ?? 0)),
                    'qualified_counted' => (bool) ($snapshot->qualified_counted ?? false) || (bool) ($rebuilt->qualified_counted ?? false),
                    'completed' => (bool) ($snapshot->completed ?? false) || (bool) ($rebuilt->completed ?? false),
                    'end_reached' => (bool) ($snapshot->end_reached ?? false) || (bool) ($rebuilt->end_reached ?? false),
                    'abandoned' => (bool) ($snapshot->abandoned ?? false) || (bool) ($rebuilt->abandoned ?? false),
                    'is_paused' => (bool) ($latest->is_paused ?? false),
                    'paused_started_at' => $latest->paused_started_at ?? null,
                    'is_buffering' => (bool) ($latest->is_buffering ?? false),
                    'buffering_started_at' => $latest->buffering_started_at ?? null,
                    'last_heartbeat_at' => $latest->last_heartbeat_at ?? null,
                    'last_lifecycle_at' => $latest->last_lifecycle_at ?? null,
                    'first_started_at' => $snapshot->first_started_at ?? $rebuilt->first_started_at,
                    'updated_at' => $now,
                ]);
        }

        return $anyPruned;
    }

    private function upsertStagedSessionFromSnapshot(string $runId, object $snapshot, Carbon $now): void
    {
        DB::table('analytics_session_rollups_staging')->updateOrInsert(
            [
                'run_id' => $runId,
                'playback_session_id' => $snapshot->playback_session_id,
            ],
            [
                'user_id' => $snapshot->user_id ?? null,
                'viewer_key' => (string) ($snapshot->viewer_key ?? 'anon:unknown'),
                'content_type' => (string) $snapshot->content_type,
                'content_id' => (string) $snapshot->content_id,
                'media_version' => (string) ($snapshot->media_version ?? 'v1'),
                'content_duration_seconds' => $snapshot->content_duration_seconds ?? null,
                'accumulated_watched_seconds' => (int) ($snapshot->accumulated_watched_seconds ?? 0),
                'unique_coverage_seconds' => (int) ($snapshot->unique_coverage_seconds ?? 0),
                'rewatch_coverage_seconds' => (int) ($snapshot->rewatch_coverage_seconds ?? 0),
                'rewatch_seconds' => (int) ($snapshot->rewatch_seconds ?? 0),
                'paused_seconds' => (int) ($snapshot->paused_seconds ?? 0),
                'buffering_seconds' => (int) ($snapshot->buffering_seconds ?? 0),
                'last_playback_speed' => (float) ($snapshot->last_playback_speed ?? 1.0),
                'qualified_counted' => (bool) ($snapshot->qualified_counted ?? false),
                'last_position_seconds' => (int) ($snapshot->last_position_seconds ?? 0),
                'last_sequence' => (int) ($snapshot->last_sequence ?? 0),
                'max_position_seconds' => (int) ($snapshot->max_position_seconds ?? 0),
                'watched_intervals' => $snapshot->watched_intervals ?? '[]',
                'is_paused' => (bool) ($snapshot->is_paused ?? false),
                'paused_started_at' => $snapshot->paused_started_at ?? null,
                'is_buffering' => (bool) ($snapshot->is_buffering ?? false),
                'buffering_started_at' => $snapshot->buffering_started_at ?? null,
                'completed' => (bool) ($snapshot->completed ?? false),
                'end_reached' => (bool) ($snapshot->end_reached ?? false),
                'abandoned' => (bool) ($snapshot->abandoned ?? false),
                'last_heartbeat_at' => $snapshot->last_heartbeat_at ?? null,
                'last_lifecycle_at' => $snapshot->last_lifecycle_at ?? null,
                'first_started_at' => $snapshot->first_started_at ?? null,
                'created_at' => $snapshot->created_at ?? $now,
                'updated_at' => $now,
            ]
        );
    }

    private function processEventCollection(\Illuminate\Support\Collection $events, ?string $claimToken, bool $updateCumulativeRetention = true, ?array $lease = null, ?array $aggregateWindow = null, ?string $stagingRunId = null): int
    {
        return DB::transaction(function () use ($events, $claimToken, $updateCumulativeRetention, $lease, $aggregateWindow, $stagingRunId): int {
            if ($lease !== null) {
                $this->leaseManager()->assertAndRenew($lease);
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
            if ($sessionIds !== []) {
                $existingSessions = $stagingRunId !== null
                    ? DB::table('analytics_session_rollups_staging')
                        ->where('run_id', $stagingRunId)
                        ->whereIn('playback_session_id', $sessionIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('playback_session_id')
                    : DB::table('analytics_session_rollups')
                        ->whereIn('playback_session_id', $sessionIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('playback_session_id');
            } else {
                $existingSessions = collect();
            }

            $sessionUpdates = [];
            $now = now('UTC');

            $isDateInWindow = static fn (string $date): bool => $aggregateWindow === null
                || ($date >= $aggregateWindow[0] && $date <= $aggregateWindow[1]);

            $ensureDailyCounter = static function (string $date, string $cType, string $cId) use (&$dailyCounters): string {
                $key = $date.'|'.$cType.'|'.$cId;
                if (! isset($dailyCounters[$key])) {
                    $dailyCounters[$key] = [
                        'metric_date' => $date,
                        'content_type' => $cType,
                        'content_id' => $cId,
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

                return $key;
            };

            $ensureCustomerCounter = static function (string $date, ?int $uid, string $vKey) use (&$customerDailyCounters): string {
                $key = $date.'|'.$vKey;
                if (! isset($customerDailyCounters[$key])) {
                    $customerDailyCounters[$key] = [
                        'metric_date' => $date,
                        'user_id' => $uid,
                        'viewer_key' => $vKey,
                        'active_watch_seconds' => 0,
                        'unique_coverage_seconds' => 0,
                        'rewatch_seconds' => 0,
                        'sessions_count' => 0,
                    ];
                }

                return $key;
            };

            foreach ($events as $event) {
                if (! $event->content_type || $event->content_id === null || $event->content_id === '') {
                    continue;
                }

                $contentType = (string) $event->content_type;
                $contentId = (string) $event->content_id;
                $dhakaDate = Carbon::parse((string) $event->occurred_at, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
                $inAggregateWindow = $isDateInWindow($dhakaDate);
                $dailyKey = $dhakaDate.'|'.$contentType.'|'.$contentId;
                $uidInt = $event->user_id ? (int) $event->user_id : null;
                $viewerKey = (string) ($event->viewer_key ?: ($uidInt ? 'user:'.$uidInt : 'anon:unknown'));
                $custDailyKey = $dhakaDate.'|'.$viewerKey;

                if ($inAggregateWindow) {
                    $ensureDailyCounter($dhakaDate, $contentType, $contentId);
                    if ($event->event_category === 'playback') {
                        $ensureCustomerCounter($dhakaDate, $uidInt, $viewerKey);
                    }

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
                        'user_id' => $uidInt ?? ($existing->user_id ?? null),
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

                $ensureBucket = static function (int $bIdx, ?string $targetDate = null) use (&$retentionIncrements, &$retentionDailyIncrements, $dhakaDate, $contentType, $contentId, $mediaVersion): array {
                    $dateToUse = $targetDate ?? $dhakaDate;
                    $bKey = $contentType.'|'.$contentId.'|'.$mediaVersion.'|'.$bIdx;
                    $dKey = $dateToUse.'|'.$bKey;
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
                            'metric_date' => $dateToUse,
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
                    $ensureBucket($primaryBucket, $dhakaDate);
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
                            $speed = max(0.25, min(self::MAX_PLAYBACK_SPEED, (float) ($session['last_playback_speed'] ?? 1.0)));
                            $step = min(60, max(0, (int) ($event->watched_seconds ?? 0)));
                            if ($step > 0 && $pos >= $step && $pos <= $session['max_position_seconds']) {
                                $newSegments = $this->uncoveredIntervals($session['watched_intervals'], $pos - $step, $pos);
                                $session['watched_intervals'] = $this->mergeInterval($session['watched_intervals'], [$pos - $step, $pos]);
                                $uniqueDelta = $this->sumIntervals($newSegments);
                                $elapsedDelayed = $uniqueDelta > 0
                                    ? (int) min($step, max(1, (int) round($uniqueDelta / $speed)))
                                    : 0;
                                if ($uniqueDelta > 0 && $elapsedDelayed > 0) {
                                    $session['unique_coverage_seconds'] = $this->sumIntervals($session['watched_intervals']);
                                    $session['accumulated_watched_seconds'] += $elapsedDelayed;

                                    $intervalEndWall = $eventAt->copy();
                                    $intervalStartWall = $eventAt->copy()->subSeconds($elapsedDelayed);
                                    $daySlices = $this->splitIntervalByDhakaDate($intervalStartWall, $intervalEndWall, $elapsedDelayed, $uniqueDelta, 0);

                                    foreach ($daySlices as $slice) {
                                        $sDate = $slice['date'];
                                        if (! $isDateInWindow($sDate)) {
                                            continue;
                                        }
                                        $sDailyKey = $ensureDailyCounter($sDate, $contentType, $contentId);
                                        $sCustKey = $ensureCustomerCounter($sDate, $uidInt, $viewerKey);
                                        $dailyCounters[$sDailyKey]['total_watch_seconds'] += $slice['active_seconds'];
                                        $customerDailyCounters[$sCustKey]['active_watch_seconds'] += $slice['active_seconds'];
                                        $customerDailyCounters[$sCustKey]['unique_coverage_seconds'] += $slice['unique_seconds'];
                                    }

                                    $sliceWeights = array_column($daySlices, 'active_seconds', 'date');
                                    foreach ($newSegments as [$segmentStart, $segmentEnd]) {
                                        $firstB = (int) floor($segmentStart / self::BUCKET_SECONDS);
                                        $lastB = (int) floor(max($segmentStart, $segmentEnd - 1) / self::BUCKET_SECONDS);
                                        for ($b = $firstB; $b <= $lastB; $b++) {
                                            $bStart = $b * self::BUCKET_SECONDS;
                                            $bEnd = $bStart + self::BUCKET_SECONDS;
                                            $overlap = max(0, min($segmentEnd, $bEnd) - max($segmentStart, $bStart));
                                            $overlapElapsed = (int) max(0, round($overlap / $speed));
                                            $allocatedPerDate = $this->allocateIntegersByWeights($overlapElapsed, $sliceWeights);
                                            foreach ($allocatedPerDate as $sDate => $sliceWatchSec) {
                                                if (! $isDateInWindow($sDate)) {
                                                    continue;
                                                }
                                                [$bKey, $dKey] = $ensureBucket($b, $sDate);
                                                $retentionIncrements[$bKey]['watch_seconds'] += $sliceWatchSec;
                                                $retentionDailyIncrements[$dKey]['watch_seconds'] += $sliceWatchSec;
                                                $reachKey = $sDate.'|'.$bKey.'|'.$viewerKey;
                                                $retentionReachRows[$reachKey] = [
                                                    'metric_date' => $sDate,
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

                                $intervalEndWall = $eventAt->copy();
                                $intervalStartWall = $session['last_heartbeat_at'] !== null
                                    ? $eventAt->copy()->subSeconds($validatedWallElapsed)
                                    : $eventAt->copy()->subSeconds($elapsedActiveDelta);
                                if (! $intervalStartWall->lt($intervalEndWall)) {
                                    $intervalStartWall = $intervalEndWall->copy()->subSeconds($elapsedActiveDelta);
                                }

                                $daySlices = $this->splitIntervalByDhakaDate($intervalStartWall, $intervalEndWall, $elapsedActiveDelta, $uniqueDelta, $rewatchElapsedDelta);
                                $sliceWeights = array_column($daySlices, 'active_seconds', 'date');

                                foreach ($daySlices as $slice) {
                                    $sDate = $slice['date'];
                                    if (! $isDateInWindow($sDate)) {
                                        continue;
                                    }
                                    $sDailyKey = $ensureDailyCounter($sDate, $contentType, $contentId);
                                    $sCustKey = $ensureCustomerCounter($sDate, $uidInt, $viewerKey);
                                    $dailyCounters[$sDailyKey]['total_watch_seconds'] += $slice['active_seconds'];
                                    $customerDailyCounters[$sCustKey]['active_watch_seconds'] += $slice['active_seconds'];
                                    $customerDailyCounters[$sCustKey]['unique_coverage_seconds'] += $slice['unique_seconds'];
                                    $customerDailyCounters[$sCustKey]['rewatch_seconds'] += $slice['rewatch_seconds'];

                                    $dailyViewerRows[$sDailyKey.'|'.$viewerKey] = [
                                        'metric_date' => $sDate,
                                        'content_type' => $contentType,
                                        'content_id' => $contentId,
                                        'viewer_key' => $viewerKey,
                                        'is_authenticated' => $event->user_id !== null,
                                        'created_at' => $now,
                                    ];
                                    $affectedDailyKeys[$sDailyKey] = [$sDate, $contentType, $contentId];
                                }

                                $firstB = (int) floor($intervalStart / self::BUCKET_SECONDS);
                                $lastB = (int) floor(max($intervalStart, $intervalEnd - 1) / self::BUCKET_SECONDS);
                                for ($b = $firstB; $b <= $lastB; $b++) {
                                    $bStart = $b * self::BUCKET_SECONDS;
                                    $bEnd = $bStart + self::BUCKET_SECONDS;
                                    $overlap = max(0, min($intervalEnd, $bEnd) - max($intervalStart, $bStart));
                                    $overlapElapsed = $rawCoverage > 0
                                        ? (int) max(0, round($elapsedActiveDelta * ($overlap / $rawCoverage)))
                                        : 0;
                                    $allocatedPerDate = $this->allocateIntegersByWeights($overlapElapsed, $sliceWeights);
                                    $replayedHere = false;
                                    if ($rewatchCoverageDelta > 0 && $overlap > 0) {
                                        $uncoveredInBucket = $this->sumIntervals($this->uncoveredIntervals($prevIntervals, max($intervalStart, $bStart), min($intervalEnd, $bEnd)));
                                        $replayedHere = $uncoveredInBucket < $overlap;
                                    }

                                    $replayAttributed = false;
                                    foreach ($allocatedPerDate as $sDate => $sliceWatchSec) {
                                        if (! $isDateInWindow($sDate)) {
                                            continue;
                                        }
                                        [$bKey, $dKey] = $ensureBucket($b, $sDate);
                                        $retentionIncrements[$bKey]['watch_seconds'] += $sliceWatchSec;
                                        $retentionDailyIncrements[$dKey]['watch_seconds'] += $sliceWatchSec;

                                        if ($replayedHere && ! $replayAttributed && $sliceWatchSec > 0) {
                                            $retentionIncrements[$bKey]['replay_count']++;
                                            $retentionDailyIncrements[$dKey]['replay_count']++;
                                            $replayAttributed = true;
                                        }

                                        $reachKey = $sDate.'|'.$bKey.'|'.$viewerKey;
                                        $retentionReachRows[$reachKey] = [
                                            'metric_date' => $sDate,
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

            $sessionTable = $stagingRunId !== null ? 'analytics_session_rollups_staging' : 'analytics_session_rollups';
            foreach ($sessionUpdates as $sid => $sRow) {
                $where = $stagingRunId !== null
                    ? ['run_id' => $stagingRunId, 'playback_session_id' => $sid]
                    : ['playback_session_id' => $sid];
                DB::table($sessionTable)->updateOrInsert(
                    $where,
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

            $viewerUniquesTable = $stagingRunId !== null ? 'analytics_daily_viewer_uniques_staging' : 'analytics_daily_viewer_uniques';
            if ($dailyViewerRows !== []) {
                $rowsToInsert = array_map(
                    static fn (array $row): array => $stagingRunId !== null ? (['run_id' => $stagingRunId] + $row) : $row,
                    array_values($dailyViewerRows)
                );
                foreach (array_chunk($rowsToInsert, 500) as $chunk) {
                    DB::table($viewerUniquesTable)->insertOrIgnore($chunk);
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
                    ? DB::table($viewerUniquesTable)
                        ->when($stagingRunId !== null, fn ($q) => $q->where('run_id', $stagingRunId))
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
            if (Schema::hasTable($custTable)) {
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

            $reachTable = $stagingRunId !== null ? 'analytics_retention_viewer_reach_staging' : 'analytics_retention_viewer_reach';
            if ($retentionReachRows !== []) {
                $reachToInsert = array_map(
                    static fn (array $row): array => $stagingRunId !== null ? (['run_id' => $stagingRunId] + $row) : $row,
                    array_values($retentionReachRows)
                );
                foreach (array_chunk($reachToInsert, 500) as $chunk) {
                    DB::table($reachTable)->insertOrIgnore($chunk);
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

                $dailyReach = DB::table($reachTable)
                    ->when($stagingRunId !== null, fn ($q) => $q->where('run_id', $stagingRunId))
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

            if ($updateCumulativeRetention && $stagingRunId === null) {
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

            if ($claimToken !== null && $stagingRunId === null) {
                DB::table('analytics_events')
                    ->whereIn('id', $events->pluck('id')->all())
                    ->where('claim_token', $claimToken)
                    ->update(['processed_at' => $now, 'claim_token' => null, 'claimed_at' => null]);
            }

            return $events->count();
        });
    }

    /**
     * Split a viewing wall-clock interval across exact Asia/Dhaka business-day boundaries
     * using largest-remainder integer allocation so daily sums equal total active watch seconds.
     *
     * @return list<array{date: string, active_seconds: int, unique_seconds: int, rewatch_seconds: int}>
     */
    private function splitIntervalByDhakaDate(
        Carbon $startUtc,
        Carbon $endUtc,
        int $activeSeconds,
        int $uniqueDelta,
        int $rewatchSeconds,
    ): array {
        $startDhaka = $startUtc->copy()->setTimezone('Asia/Dhaka');
        $endDhaka = $endUtc->copy()->setTimezone('Asia/Dhaka');

        if ($startDhaka->toDateString() === $endDhaka->toDateString() || ! $endDhaka->gt($startDhaka)) {
            return [[
                'date' => $endDhaka->toDateString(),
                'active_seconds' => $activeSeconds,
                'unique_seconds' => $uniqueDelta,
                'rewatch_seconds' => $rewatchSeconds,
            ]];
        }

        $weights = [];
        $cursor = $startDhaka->copy();
        while ($cursor->lt($endDhaka)) {
            $nextMidnight = $cursor->copy()->addDay()->startOfDay();
            $sliceEnd = $endDhaka->lt($nextMidnight) ? $endDhaka->copy() : $nextMidnight;
            $overlap = max(1, (int) $cursor->diffInSeconds($sliceEnd, false));
            $date = $cursor->toDateString();
            $weights[$date] = ($weights[$date] ?? 0) + $overlap;
            $cursor = $sliceEnd;
        }

        $activeAlloc = $this->allocateIntegersByWeights($activeSeconds, $weights);
        $uniqueAlloc = $this->allocateIntegersByWeights($uniqueDelta, $weights);
        $rewatchAlloc = $this->allocateIntegersByWeights($rewatchSeconds, $weights);

        $slices = [];
        foreach (array_keys($weights) as $date) {
            $slices[] = [
                'date' => $date,
                'active_seconds' => $activeAlloc[$date] ?? 0,
                'unique_seconds' => $uniqueAlloc[$date] ?? 0,
                'rewatch_seconds' => $rewatchAlloc[$date] ?? 0,
            ];
        }

        return $slices;
    }

    /**
     * Largest-remainder apportionment guaranteeing exact integer sum === $total.
     *
     * @param array<string, int> $weights
     * @return array<string, int>
     */
    private function allocateIntegersByWeights(int $total, array $weights): array
    {
        $result = [];
        $sumWeights = array_sum($weights);
        if ($total <= 0 || $sumWeights <= 0 || $weights === []) {
            foreach (array_keys($weights) as $k) {
                $result[$k] = 0;
            }

            return $result;
        }

        $remainders = [];
        $allocated = 0;
        foreach ($weights as $key => $weight) {
            $exact = ($total * max(0, (int) $weight)) / $sumWeights;
            $floor = (int) floor($exact);
            $result[$key] = $floor;
            $remainders[$key] = $exact - $floor;
            $allocated += $floor;
        }

        $leftover = $total - $allocated;
        if ($leftover > 0) {
            arsort($remainders, SORT_NUMERIC);
            foreach (array_keys($remainders) as $key) {
                if ($leftover <= 0) {
                    break;
                }
                $result[$key]++;
                $leftover--;
            }
        }

        return $result;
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
