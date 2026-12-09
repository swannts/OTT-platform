<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Analytics\AnalyticsAlertService;
use Illuminate\Console\Command;

final class RunAnalyticsAlerts extends Command
{
    protected $signature = 'analytics:evaluate-alerts';

    protected $description = 'Evaluate independent enterprise analytics & operational alert rules';

    public function handle(AnalyticsAlertService $alerts): int
    {
        $result = $alerts->evaluateAll();
        $this->info(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
