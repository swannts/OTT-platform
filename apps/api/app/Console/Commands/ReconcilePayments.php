<?php

namespace App\Console\Commands;

use App\Support\Operations\OperationsEventLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ReconcilePayments extends Command
{
    protected $signature = 'finance:reconcile-payments';

    protected $description = 'Check for pending verified payments older than 1 hour and record reconciliation summary.';

    public function handle(OperationsEventLogger $operationsEvents): int
    {
        if (! Schema::hasTable('verified_payments')) {
            return self::SUCCESS;
        }

        $cutoff = now('UTC')->subHour();
        $stalePendingCount = DB::table('verified_payments')
            ->where('status', 'pending')
            ->where('created_at', '<', $cutoff)
            ->count();

        if ($stalePendingCount > 0) {
            $operationsEvents->record('finance.reconciliation.stale_pending');
            Log::warning('Pending verified payments older than 1 hour detected.', [
                'stale_pending_count' => $stalePendingCount,
                'cutoff' => $cutoff->toIso8601String(),
            ]);
        } else {
            Log::info('Payment reconciliation check completed with no stale pending payments.');
        }

        $this->info("Checked pending verified payments older than 1 hour: {$stalePendingCount} found.");

        return self::SUCCESS;
    }
}
