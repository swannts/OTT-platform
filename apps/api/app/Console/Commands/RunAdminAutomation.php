<?php

namespace App\Console\Commands;

use App\Services\Admin\AdminAutomationService;
use Illuminate\Console\Command;

final class RunAdminAutomation extends Command
{
    protected $signature = 'admin:automation-run {--limit=500 : Maximum source executions considered per trigger and run}';

    protected $description = 'Run enabled, allowlisted administrative automation rules';

    public function handle(AdminAutomationService $automation): int
    {
        $limit = max(1, min(2000, (int) $this->option('limit')));
        $support = $automation->processSupportSlaBreaches($limit);
        $incidents = $automation->processIncidentCreated($limit);
        $this->info("Processed {$support} support SLA executions and {$incidents} incident-created executions.");

        return self::SUCCESS;
    }
}
