<?php

namespace App\Console\Commands;

use App\Services\Analytics\AnalyticsMetricRegistryService;
use App\Services\Analytics\AnalyticsRollupService;
use Illuminate\Console\Command;

final class RunAnalyticsRollup extends Command
{
    protected $signature = 'analytics:rollup {--batch=1000}';

    protected $description = 'Incrementally aggregate analytics_events into daily content and retention tables.';

    public function handle(AnalyticsRollupService $rollup, AnalyticsMetricRegistryService $registry): int
    {
        $registry->syncCanonicalDefinitions();
        $result = $rollup->runIncremental(max(100, min(5000, (int) $this->option('batch'))));
        $runId = (string) ($result['run_id'] ?? $result['status'] ?? 'n/a');
        $processed = (int) ($result['events_processed'] ?? 0);
        $this->info(sprintf('Analytics rollup [%s] status=%s processed=%d events.', $runId, (string) ($result['status'] ?? 'ok'), $processed));

        return self::SUCCESS;
    }
}
