<?php

namespace App\Console\Commands;

use App\Services\Admin\AdminAutomationService;
use Illuminate\Console\Command;

final class RunAdminAutomation extends Command
{
    protected $signature = 'admin:automation-run {--limit=500 : Maximum tickets considered per rule and run}';

    protected $description = 'Run enabled, allowlisted administrative automation rules';

    public function handle(AdminAutomationService $automation): int
    {
        $processed = $automation->processSupportSlaBreaches(max(1, min(2000, (int) $this->option('limit'))));
        $this->info("Considered {$processed} support SLA breach events.");

        return self::SUCCESS;
    }
}
