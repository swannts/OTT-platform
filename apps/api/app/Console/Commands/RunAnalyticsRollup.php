<?php

namespace App\Console\Commands;

use App\Services\Analytics\AnalyticsMetricRegistryService;
use App\Services\Analytics\AnalyticsRollupService;
use Illuminate\Console\Command;

final class RunAnalyticsRollup extends Command
{
    protected $signature = 'analytics:rollup {--batch=1000} {--backfill-from= : Start Asia/Dhaka date (Y-m-d) for durable staged backfill} {--backfill-to= : End Asia/Dhaka date (Y-m-d) for durable staged backfill} {--resume-run= : Existing resumable backfill run_id}';

    protected $description = 'Incrementally aggregate analytics_events or run/resume durable staged historical backfills.';

    public function handle(AnalyticsRollupService $rollup, AnalyticsMetricRegistryService $registry): int
    {
        $registry->syncCanonicalDefinitions();
        $batch = max(100, min(5000, (int) $this->option('batch')));
        $from = $this->option('backfill-from');
        $to = $this->option('backfill-to');
        $resume = $this->option('resume-run');

        $result = ($from && $to)
            ? $rollup->runBackfill((string) $from, (string) $to, $batch, $resume ? (string) $resume : null)
            : $rollup->runIncremental($batch);

        $runId = (string) ($result['run_id'] ?? $result['status'] ?? 'n/a');
        $processed = (int) ($result['events_processed'] ?? 0);
        $this->info(sprintf('Analytics rollup [%s] status=%s processed=%d events.', $runId, (string) ($result['status'] ?? 'ok'), $processed));

        return self::SUCCESS;
    }
}
