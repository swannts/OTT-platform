<?php

namespace App\Console\Commands;

use App\Models\VerifiedPayment;
use App\Services\Finance\PaymentReconciliationService;
use App\Support\Operations\OperationsEventLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ReconcilePayments extends Command
{
    protected $signature = 'finance:reconcile-payments {--limit=25 : Maximum number of stale/pending verified payments to reconcile}';

    protected $description = 'Run provider-backed reconciliation on stale/pending verified payments and record reconciliation outcomes.';

    public function handle(OperationsEventLogger $operationsEvents, PaymentReconciliationService $reconciler): int
    {
        if (! Schema::hasTable('verified_payments')) {
            return self::SUCCESS;
        }

        $cutoff = now('UTC')->subHour();
        $limit = min(max((int) $this->option('limit'), 1), 100);

        $stalePending = VerifiedPayment::query()
            ->whereNull('fulfilled_at')
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $summary = ['checked' => $stalePending->count(), 'matched' => 0, 'mismatch' => 0, 'unknown' => 0, 'unavailable' => 0];

        foreach ($stalePending as $payment) {
            $outcome = $reconciler->reconcile($payment, null);
            $result = (string) ($outcome['result'] ?? 'unavailable');
            if (isset($summary[$result])) {
                $summary[$result]++;
            }
        }

        if ($summary['checked'] > 0) {
            $operationsEvents->record('finance.reconciliation.stale_pending');
            Log::warning('Stale pending verified payments processed by reconciliation.', [
                'cutoff' => $cutoff->toIso8601String(),
                'summary' => $summary,
            ]);
        } else {
            Log::info('Payment reconciliation check completed with no stale pending payments.');
        }

        $this->info(sprintf(
            'Checked %d stale pending payments (matched: %d, mismatch: %d, unknown: %d, unavailable: %d).',
            $summary['checked'],
            $summary['matched'],
            $summary['mismatch'],
            $summary['unknown'],
            $summary['unavailable']
        ));

        return self::SUCCESS;
    }
}
