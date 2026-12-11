<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneAnalyticsEvents extends Command
{
    protected $signature = 'analytics:prune-events
        {--days= : Retain raw records newer than this many days (defaults to platform setting / config)}
        {--scope=all : Retention scope: all|raw_analytics|diagnostics|visitor|reports|staging}
        {--anonymize-only : Redact viewer PII across analytics tables without deleting any records}
        {--preview : Report eligible counts without modifying data}
        {--chunk=1000 : Maximum rows to prune per batch}';

    protected $description = 'Coordinate privacy-safe viewer anonymization and scope-separated analytics retention with active-lease protection.';

    public function handle(): int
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

        if (! $preview && $this->hasActiveRollupLease($nowUtc)) {
            $this->warn('An active analytics rollup or backfill holds the processing lease; skipping retention to protect reconstruction integrity.');

            return self::FAILURE;
        }

        $includes = static fn (string $target): bool => $scope === 'all' || $scope === $target;

        $stats = [
            'mode' => $preview ? 'preview' : ($anonymizeOnly ? 'anonymize_only' : 'prune'),
            'retention_days' => $days,
            'cutoff_utc' => $cutoff->toIso8601String(),
            'diagnostics' => 0,
            'visitor' => 0,
            'raw_analytics_events' => 0,
            'session_rollups_anonymized' => 0,
            'daily_uniques_anonymized' => 0,
            'retention_reach_anonymized' => 0,
            'customer_daily_anonymized' => 0,
            'report_runs' => 0,
            'staging_rows' => 0,
        ];

        $salt = 'archive|'.(string) (config('app.analytics_hmac_secret') ?: config('app.key'));
        $pseudonymSql = "CONCAT('anon:archived:', LEFT(SHA2(CONCAT(?, '|', viewer_key), 256), 32))";

        // 1. Playback Diagnostics & Visitor Analytics: NEVER deleted in --anonymize-only mode
        if (! $anonymizeOnly) {
            if ($includes('diagnostics') && Schema::hasTable('playback_diagnostic_events')) {
                $q = DB::table('playback_diagnostic_events')->where('created_at', '<', $cutoff);
                $stats['diagnostics'] = $preview ? (int) $q->count() : $this->boundedDeleteById('playback_diagnostic_events', $q, $chunkSize);
            }
            if ($includes('visitor') && Schema::hasTable('visitor_analytics_events')) {
                $q = DB::table('visitor_analytics_events')->where('created_at', '<', $cutoff);
                $stats['visitor'] = $preview ? (int) $q->count() : $this->boundedDeleteById('visitor_analytics_events', $q, $chunkSize);
            }
            if ($includes('reports') && Schema::hasTable('analytics_report_runs')) {
                $q = DB::table('analytics_report_runs')
                    ->whereIn('status', ['ready', 'failed', 'cancelled'])
                    ->where('created_at', '<', $cutoff);
                $stats['report_runs'] = $preview ? (int) $q->count() : (int) $q->delete();
            }
            if ($includes('staging')) {
                $stats['staging_rows'] = $this->cleanOrphanedStaging($cutoff, $preview);
            }
        }

        // 2. Raw Analytics Events (only processed_at IS NOT NULL) & Coordinated Pseudonymous Anonymization
        if ($includes('raw_analytics') && Schema::hasTable('analytics_events')) {
            if ($anonymizeOnly) {
                $eventsQ = DB::table('analytics_events')
                    ->whereNotNull('processed_at')
                    ->where('occurred_at', '<', $cutoff)
                    ->where(function ($q): void {
                        $q->whereNotNull('user_id')
                            ->orWhereNotNull('profile_id')
                            ->orWhereNotNull('search_query')
                            ->orWhere('viewer_key', 'not like', 'anon:archived:%');
                    });
                $stats['raw_analytics_events'] = $preview
                    ? (int) $eventsQ->count()
                    : (int) $eventsQ->update([
                        'user_id' => null,
                        'profile_id' => null,
                        'search_query' => null,
                        'viewer_key' => DB::raw("CONCAT('anon:archived:', LEFT(SHA2(CONCAT(".$this->quoteBinding($salt).", '|', viewer_key), 256), 32))"),
                    ]);

                // Coordinate identical stable pseudonymous key across session rollups, unique/reach tables, and customer daily
                $stats['session_rollups_anonymized'] = $this->anonymizeTable(
                    'analytics_session_rollups',
                    fn ($q) => $q->where('updated_at', '<', $cutoff),
                    $salt,
                    $preview,
                    ['user_id' => null, 'updated_at' => $nowUtc]
                );
                $stats['daily_uniques_anonymized'] = $this->anonymizeTable(
                    'analytics_daily_viewer_uniques',
                    fn ($q) => $q->where('metric_date', '<', $cutoffDhakaDate),
                    $salt,
                    $preview,
                    ['is_authenticated' => false]
                );
                $stats['retention_reach_anonymized'] = $this->anonymizeTable(
                    'analytics_retention_viewer_reach',
                    fn ($q) => $q->where('metric_date', '<', $cutoffDhakaDate),
                    $salt,
                    $preview
                );
                $stats['customer_daily_anonymized'] = $this->anonymizeTable(
                    'analytics_customer_daily',
                    fn ($q) => $q->where('metric_date', '<', $cutoffDhakaDate),
                    $salt,
                    $preview,
                    ['user_id' => null, 'updated_at' => $nowUtc]
                );
                $this->anonymizeTable(
                    'analytics_customer_daily_staging',
                    fn ($q) => $q->where('metric_date', '<', $cutoffDhakaDate),
                    $salt,
                    $preview,
                    ['user_id' => null, 'updated_at' => $nowUtc]
                );
            } else {
                // Only prune events already processed into rollups; never delete unprocessed events
                $pruneQ = DB::table('analytics_events')
                    ->whereNotNull('processed_at')
                    ->where('occurred_at', '<', $cutoff);
                $stats['raw_analytics_events'] = $preview
                    ? (int) $pruneQ->count()
                    : $this->boundedDeleteById('analytics_events', $pruneQ, $chunkSize);
            }
        }

        $this->line(json_encode($stats, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function hasActiveRollupLease(Carbon $nowUtc): bool
    {
        if (! Schema::hasTable('analytics_rollup_leases')) {
            return false;
        }

        return DB::table('analytics_rollup_leases')
            ->where('lock_key', 'analytics-rollup')
            ->whereNotNull('owner_token')
            ->where('expires_at', '>', $nowUtc)
            ->exists();
    }

    private function boundedDeleteById(string $table, \Illuminate\Database\Query\Builder $query, int $chunkSize): int
    {
        $deleted = 0;
        while (true) {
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
    private function anonymizeTable(string $table, callable $scopeFn, string $salt, bool $preview, array $extraUpdates = []): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $query = $scopeFn(DB::table($table))->where('viewer_key', 'not like', 'anon:archived:%');
        if ($preview) {
            return (int) $query->count();
        }

        return (int) $query->update(array_merge($extraUpdates, [
            'viewer_key' => DB::raw("CONCAT('anon:archived:', LEFT(SHA2(CONCAT(".$this->quoteBinding($salt).", '|', viewer_key), 256), 32))"),
        ]));
    }

    private function cleanOrphanedStaging(Carbon $cutoff, bool $preview): int
    {
        if (! Schema::hasTable('analytics_aggregation_runs')) {
            return 0;
        }

        $staleRunIds = DB::table('analytics_aggregation_runs')
            ->whereIn('status', ['completed', 'failed'])
            ->where('updated_at', '<', $cutoff)
            ->pluck('id')
            ->all();
        if ($staleRunIds === []) {
            return 0;
        }

        $total = 0;
        foreach (['analytics_content_daily_staging', 'analytics_content_retention_daily_staging', 'analytics_customer_daily_staging'] as $tbl) {
            if (! Schema::hasTable($tbl)) {
                continue;
            }
            $q = DB::table($tbl)->whereIn('run_id', $staleRunIds);
            $total += $preview ? (int) $q->count() : (int) $q->delete();
        }

        return $total;
    }

    private function quoteBinding(string $value): string
    {
        return DB::getPdo()->quote($value);
    }
}
