<?php

namespace App\Console\Commands;

use App\Services\Admin\AdminApprovalInboxService;
use Illuminate\Console\Command;

class EscalateOverdueApprovals extends Command
{
    protected $signature = 'admin:approvals-escalate-overdue {--limit=100}';

    protected $description = 'Notify configured approval escalation roles about overdue pending reviews';

    public function handle(AdminApprovalInboxService $approvals): int
    {
        $count = $approvals->processOverdueEscalations((int) $this->option('limit'));
        $this->info("Queued {$count} overdue approval escalation(s).");

        return self::SUCCESS;
    }
}
