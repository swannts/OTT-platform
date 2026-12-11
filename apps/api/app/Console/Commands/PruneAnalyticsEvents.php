<?php

namespace App\Console\Commands;

use App\Services\Analytics\AnalyticsProcessingLease;
use App\Services\Analytics\ViewerIdentityPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PruneAnalyticsEvents extends Command
{
    protected $signature = 'analytics:prune-events
        {--days= : Retain raw records newer than this many days (defaults to platform setting / config)}
        {--scope=all : Retention scope: all|raw_analytics|diagnostics|visitor|reports|staging}
        {--anonymize-only : Apply reversible-within-salt archival pseudonymization without deleting any records}
        {--preview : Report eligible counts without modifying data}
        {--chunk=1000 : Maximum rows to process per bounded batch}';

    protected $description = 'Coordinate privacy-safe viewer pseudonymization and scope-separated analytics retention with exclusive lease protection.';

    public function handle(AnalyticsProcessingLease $leaseService, ViewerIdentityPolicy $identityPolicy): int
    {
        $configuredDays = null;
        if (Schema::hasTable('settings')) {
            $rawSetting = DB::table('settings')->where('name', 'analytics_raw_event_retention_days')->value('val');
            if ($rawSetting !== null && is_numeric($rawSetting) && (int) $rawSetting >= 7) {
                $configuredDays = (int) $rawSetting;
            }
        }
        $daysOpt = $this->option('days');
        $days = ($daysOpt !== null && $daysOpt !== '')
            ? max(1, (int) $daysOpt)
            : max(7, (int) ($configuredDays ?? config('analytics.raw_event_retention_days', 90)));

        $scope = strtolower(trim((string) $this->option('scope')));
        $allowedScopes = ['all', 'raw_analytics', 'diagnostics', 'visitor', 'reports', 'staging'];
        if (! in_array($scope, $allowedScopes, true)) {
            $this->error("Invalid scope '{$scope}'. Allowed: ".implode(', ', $allowedScopes));

            return self::FAILURE;
        }

        $anonymizeOnly = (bool) $this->option('anonymize-only');
        $preview = (bool) $this->option('preview');
        $chunkSize = max(100, min(10000, (int) $this->option('chunk')));
        $nowUtc = now('UTC');
        $cutoff = $nowUtc->copy()->subDays($days);
        $cutoffDhakaDate = $cutoff->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $cutoffDhakaStartUtc = Carbon::parse($cutoffDhakaDate, 'Asia/Dhaka')->startOfDay()->utc();

        $includes = static fn (string $target): bool => $scope === 'all' || $scope === $target;

        $stats = [
            'mode' => $preview ? 'preview' : ($anonymizeOnly ? 'pseudonymize_only' : 'prune'),
            'identity_policy' => $anonymizeOnly ? 'pseudonymized_stable_archive' : 'retention_prune',
            'retention_days' => $days,
            'cutoff_utc' => $cutoff->toIso8601String(),
            'cutoff_dhaka_date' => $cutoffDhakaDate,
            'lease_active' => $leaseService->isLocked($nowUtc),
            'diagnostics' => 0,
            'visitor' => 0,
            'raw_analytics_events' => 0,
            'session_rollups_pseudonymized' => 0,
            'daily_uniques_pseudonymized' => 0,
            'retention_reach_pseudonymized' => 0,
            'customer_daily_pseudonymized' => 0,
            'report_runs' => 0,
            'expired_export_artifacts' => 0,
            'staging_rows' => 0,
        ];

        $lease = null;
        if (! $preview) {
            $lease = $leaseService->acquire($anonymizeOnly ? 'analytics_pseudonymize' : 'analytics_prune_events', 20);
            if ($lease === null) {
                $this->warn('An active analytics rollup, backfill, or privacy operation holds the processing lease; aborting retention.');

                return self::FAILURE;
            }
        }

        try {
            $salt = 'archive|'.(string) (config('app.analytics_hmac_secret') ?: config('app.key'));

            // 1. Playback Diagnostics, Visitor Analytics, Reports & Completed Staging: NEVER deleted in --anonymize-only mode
            if (! $anonymizeOnly) {
                if ($includes('diagnostics') && Schema::hasTable('playback_diagnostic_events')) {
                    $q = DB::table('playback_diagnostic_events')->where('created_at', '<', $cutoff);
                    $stats['diagnostics'] = $preview
                        ? (int) $q->count()
                        : $this->boundedDeleteById('playback_diagnostic_events', $q, $chunkSize, $leaseService, $lease);
                }
                if ($includes('visitor') && Schema::hasTable('visitor_analytics_events')) {
                    $q = DB::table('visitor_analytics_events')->where('created_at', '<', $cutoff);
                    $stats['visitor'] = $preview
                        ? (int) $q->count()
                        : $this->boundedDeleteById('visitor_analytics_events', $q, $chunkSize, $leaseService, $lease);
                }
                if ($includes('reports')) {
                    [$deletedReports, $removedArtifacts] = $this->pruneExpiredReportsAndArtifacts($cutoff, $nowUtc, $chunkSize, $preview, $leaseService, $lease);
                    $stats['report_runs'] = $deletedReports;
                    $stats['expired_export_artifacts'] = $removedArtifacts;
                }
                if ($includes('staging')) {
                    $stats['staging_rows'] = $this->cleanCompletedStaging($cutoff, $preview, $leaseService, $lease);
                }
            }

            // 2. Raw Analytics Events (only processed_at IS NOT NULL) & Coordinated Viewer Pseudonymization
            if ($includes('raw_analytics') && Schema::hasTable('analytics_events')) {
                if ($anonymizeOnly) {
                    $eventsQ = DB::table('analytics_events')
                        ->whereNotNull('processed_at')
                        ->where('occurred_at', '<', $cutoffDhakaStartUtc)
                        ->where(function ($q): void {
                            $q->whereNotNull('user_id')
                                ->orWhereNotNull('profile_id')
                                ->orWhereNotNull('search_query')
                                ->orWhere(function ($vk): void {
                                    $vk->where('viewer_key', 'not like', 'anon:archived:%')
                                        ->where('viewer_key', 'not like', 'anon:erased:%');
                                });
                        });
                    $stats['raw_analytics_events'] = $preview
                        ? (int) $eventsQ->count()
                        : $this->boundedPseudonymizeById(
                            'analytics_events',
                            $eventsQ,
                            $salt,
                            $chunkSize,
                            $leaseService,
                            $lease,
                            ['user_id' => null, 'profile_id' => null, 'search_query' => null]
                        );

                    // Coordinate identical stable pseudonymous key aligned strictly to cutoffDhakaDate boundaries
                    $stats['session_rollups_pseudonymized'] = $this->pseudonymizeTable(
                        'analytics_session_rollups',
                        fn ($q) => $q->whereRaw('COALESCE(last_heartbeat_at, updated_at) < ?', [$cutoffDhakaStartUtc]),
                        $salt,
                        $chunkSize,
                        $preview,
                        $leaseService,
                        $lease,
                        ['user_id' => null, 'updated_at' => $nowUtc]
                    );
                    $stats['daily_uniques_pseudonymized'] = $this->pseudonymizeTable(
                        'analytics_daily_viewer_uniques',
                        fn ($q) => $q->where('metric_date', '<', $cutoffDhakaDate),
                        $salt,
                        $chunkSize,
                        $preview,
                        $leaseService,
                        $lease,
                        ['is_authenticated' => false]
                    );
                    $stats['retention_reach_pseudonymized'] = $this->pseudonymizeTable(
                        'analytics_retention_viewer_reach',
                        fn ($q) => $q->where('metric_date', '<', $cutoffDhakaDate),
                        $salt,
                        $chunkSize,
                        $preview,
                        $leaseService,
                        $lease
                    );
                    $stats['customer_daily_pseudonymized'] = $this->pseudonymizeTable(
                        'analytics_customer_daily',
                        fn ($q) => $q->where('metric_date', '<', $cutoffDhakaDate),
                        $salt,
                        $chunkSize,
                        $preview,
                        $leaseService,
                        $lease,
                        ['user_id' => null, 'updated_at' => $nowUtc]
                    );

                    // Also update active staging tables without requiring an 'id' column
                    foreach (['analytics_customer_daily_staging', 'analytics_session_rollups_staging', 'analytics_daily_viewer_uniques_staging', 'analytics_retention_viewer_reach_staging'] as $stagingTbl) {
                        if (! Schema::hasTable($stagingTbl)) {
                            continue;
                        }
                        $dateCol = $stagingTbl === 'analytics_session_rollups_staging' ? 'updated_at' : 'metric_date';
                        $dateVal = $stagingTbl === 'analytics_session_rollups_staging' ? $cutoffDhakaStartUtc : $cutoffDhakaDate;
                        if (! $preview) {
                            $leaseService->assertAndRenew($lease);
                            $sq = DB::table($stagingTbl)
                                ->where($dateCol, '<', $dateVal)
                                ->where('viewer_key', 'not like', 'anon:archived:%')
                                ->where('viewer_key', 'not like', 'anon:erased:%');
                            $extra = match ($stagingTbl) {
                                'analytics_daily_viewer_uniques_staging' => ['is_authenticated' => false],
                                'analytics_retention_viewer_reach_staging' => [],
                                default => ['user_id' => null, 'updated_at' => $nowUtc],
                            };
                            $sq->update(array_merge($extra, [
                                'viewer_key' => DB::raw("CONCAT('anon:archived:', LEFT(SHA2(CONCAT(".$this->quoteBinding($salt).", '|', viewer_key), 256), 32))"),
                            ]));
                        }
                    }

                    if (! $preview && (
                        $stats['raw_analytics_events'] > 0
                        || $stats['daily_uniques_pseudonymized'] > 0
                        || $stats['retention_reach_pseudonymized'] > 0
                    )) {
                        $identityPolicy->recordPseudonymizationCutoff($cutoffDhakaDate);
                    }
                } else {
                    // Only prune events already processed into rollups; never delete unprocessed events
                    $pruneQ = DB::table('analytics_events')
                        ->whereNotNull('processed_at')
                        ->where('occurred_at', '<', $cutoff);
                    $stats['raw_analytics_events'] = $preview
                        ? (int) $pruneQ->count()
                        : $this->boundedDeleteById('analytics_events', $pruneQ, $chunkSize, $leaseService, $lease);
                }
            }

            $this->line(json_encode($stats, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } finally {
            if ($lease !== null) {
                $leaseService->release($lease);
            }
        }
    }

    private function boundedDeleteById(
        string $table,
        \Illuminate\Database\Query\Builder $query,
        int $chunkSize,
        AnalyticsProcessingLease $leaseService,
        ?array $lease,
    ): int {
        $deleted = 0;
        while (true) {
            if ($lease !== null) {
                DB::transaction(fn () => $leaseService->assertAndRenew($lease));
            }
            $ids = (clone $query)->orderBy('id')->limit($chunkSize)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $deleted += DB::table($table)->whereIn('id', $ids)->delete();
            if (count($ids) < $chunkSize) {
                break;
            }
        }

        return $deleted;
    }

    /**
     * @param callable(\Illuminate\Database\Query\Builder): \Illuminate\Database\Query\Builder $scopeFn
     * @param array<string, mixed> $extraUpdates
     */
    private function pseudonymizeTable(
        string $table,
        callable $scopeFn,
        string $salt,
        int $chunkSize,
        bool $preview,
        AnalyticsProcessingLease $leaseService,
        ?array $lease,
        array $extraUpdates = [],
    ): int {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $query = $scopeFn(DB::table($table))
            ->where('viewer_key', 'not like', 'anon:archived:%')
            ->where('viewer_key', 'not like', 'anon:erased:%');

        if ($preview) {
            return (int) $query->count();
        }

        return $this->boundedPseudonymizeById($table, $query, $salt, $chunkSize, $leaseService, $lease, $extraUpdates);
    }

    /**
     * @param array<string, mixed> $extraUpdates
     */
    private function boundedPseudonymizeById(
        string $table,
        \Illuminate\Database\Query\Builder $query,
        string $salt,
        int $chunkSize,
        AnalyticsProcessingLease $leaseService,
        ?array $lease,
        array $extraUpdates = [],
    ): int {
        $updated = 0;
        $quotedSalt = $this->quoteBinding($salt);

        while (true) {
            if ($lease !== null) {
                DB::transaction(fn () => $leaseService->assertAndRenew($lease));
            }
            $ids = (clone $query)->orderBy('id')->limit($chunkSize)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $updated += DB::table($table)->whereIn('id', $ids)->update(array_merge($extraUpdates, [
                'viewer_key' => DB::raw("CONCAT('anon:archived:', LEFT(SHA2(CONCAT(".$quotedSalt.", '|', viewer_key), 256), 32))"),
            ]));
            if (count($ids) < $chunkSize) {
                break;
            }
        }

        return $updated;
    }

    /** @return array{0: int, 1: int} */
    private function pruneExpiredReportsAndArtifacts(
        Carbon $cutoff,
        Carbon $nowUtc,
        int $chunkSize,
        bool $preview,
        AnalyticsProcessingLease $leaseService,
        ?array $lease,
    ): array {
        $deletedReports = 0;
        $removedArtifacts = 0;

        if (Schema::hasTable('analytics_report_runs')) {
            $q = DB::table('analytics_report_runs')
                ->whereIn('status', ['ready', 'failed', 'cancelled'])
                ->where('created_at', '<', $cutoff);

            if ($preview) {
                $deletedReports = (int) $q->count();
            } else {
                $idsToPrune = (clone $q)->pluck('id')->all();
                if ($idsToPrune !== []) {
                    $disk = Storage::disk('local');
                    foreach ($disk->files('analytics-reports') as $filePath) {
                        foreach ($idsToPrune as $rid) {
                            if (preg_match('/(?:^|[\/_-])'.preg_quote((string) $rid, '/').'(?:\.|$)/', $filePath) === 1) {
                                if ($disk->delete($filePath)) {
                                    $removedArtifacts++;
                                }
                                break;
                            }
                        }
                    }
                    $deletedReports = $this->boundedDeleteById('analytics_report_runs', $q, $chunkSize, $leaseService, $lease);
                }
            }
        }

        if (Schema::hasTable('admin_privacy_requests')
            && Schema::hasColumn('admin_privacy_requests', 'export_path')
            && Schema::hasColumn('admin_privacy_requests', 'export_expires_at')) {
            $expiredExportsQ = DB::table('admin_privacy_requests')
                ->whereNotNull('export_path')
                ->whereNotNull('export_expires_at')
                ->where('export_expires_at', '<', $nowUtc);

            if ($preview) {
                $removedArtifacts += (int) $expiredExportsQ->count();
            } else {
                $disk = Storage::disk('local');
                foreach ($expiredExportsQ->get(['id', 'export_path']) as $exp) {
                    if (! empty($exp->export_path) && $disk->exists((string) $exp->export_path)) {
                        $disk->delete((string) $exp->export_path);
                    }
                    DB::table('admin_privacy_requests')
                        ->where('id', $exp->id)
                        ->update(['export_path' => null, 'updated_at' => $nowUtc]);
                    $removedArtifacts++;
                }
            }
        }

        return [$deletedReports, $removedArtifacts];
    }

    private function cleanCompletedStaging(
        Carbon $cutoff,
        bool $preview,
        AnalyticsProcessingLease $leaseService,
        ?array $lease,
    ): int {
        if (! Schema::hasTable('analytics_aggregation_runs')) {
            return 0;
        }

        // Protect resumable or publishing staging runs (stage_status IN ('staging', 'publishing'))
        $staleRunIds = DB::table('analytics_aggregation_runs')
            ->where(function ($q): void {
                $q->whereIn('stage_status', ['published', 'abandoned'])
                    ->orWhere(function ($legacy): void {
                        $legacy->whereNull('stage_status')->whereIn('status', ['completed', 'failed']);
                    });
            })
            ->where('updated_at', '<', $cutoff)
            ->pluck('id')
            ->all();

        if ($staleRunIds === []) {
            return 0;
        }

        $stagingTables = [
            'analytics_content_daily_staging',
            'analytics_content_retention_daily_staging',
            'analytics_customer_daily_staging',
            'analytics_session_rollups_staging',
            'analytics_backfill_session_snapshots',
            'analytics_daily_viewer_uniques_staging',
            'analytics_retention_viewer_reach_staging',
            'analytics_backfill_processed_events_staging',
        ];

        $total = 0;
        foreach ($stagingTables as $tbl) {
            if (! Schema::hasTable($tbl)) {
                continue;
            }
            $q = DB::table($tbl)->whereIn('run_id', $staleRunIds);
            if ($preview) {
                $total += (int) $q->count();
            } else {
                if ($lease !== null) {
                    DB::transaction(fn () => $leaseService->assertAndRenew($lease));
                }
                $total += (int) $q->delete();
            }
        }

        return $total;
    }

    private function quoteBinding(string $value): string
    {
        return DB::getPdo()->quote($value);
    }
}
