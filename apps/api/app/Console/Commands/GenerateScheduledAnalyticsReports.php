<?php

namespace App\Console\Commands;

use App\Services\Admin\ScheduledAnalyticsReportRunner;
use App\Services\AdminAnalyticsService;
use Illuminate\Console\Command;

class GenerateScheduledAnalyticsReports extends Command
{
    protected $signature = 'analytics:generate-scheduled-reports';
    protected $description = 'Generate due permission-checked aggregate analytics reports.';

    public function handle(ScheduledAnalyticsReportRunner $runner, AdminAnalyticsService $analytics): int
    {
        $runner->run($analytics);
        return self::SUCCESS;
    }
}
