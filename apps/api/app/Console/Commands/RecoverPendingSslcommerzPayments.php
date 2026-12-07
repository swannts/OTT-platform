<?php

namespace App\Console\Commands;

use App\Models\VerifiedPayment;
use App\Services\Payments\SslcommerzService;
use App\Services\Payments\SslcommerzValidationService;
use App\Support\Operations\OperationsEventLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class RecoverPendingSslcommerzPayments extends Command
{
    private const MAX_ATTEMPTS = 12;

    protected $signature = 'payments:recover-sslcommerz {--limit=50 : Maximum pending SSLCOMMERZ payments to inspect per run}';

    protected $description = 'Query stale or pending SSLCOMMERZ transactions via authoritative API and fulfill confirmed payments idempotently.';

    public function handle(
        SslcommerzService $sslcommerz,
        SslcommerzValidationService $validator,
        OperationsEventLogger $operations,
    ): int {
        if (! Schema::hasTable('verified_payments') || ! $sslcommerz->isEnabled() || ! $sslcommerz->isConfigured()) {
            return self::SUCCESS;
        }

        $limit = min(200, max(1, (int) $this->option('limit')));
        $cutoff = now()->subMinutes(2);

        $candidates = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->whereNull('fulfilled_at')
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $fulfilled = 0;
        $failed = 0;
        $deferred = 0;

        foreach ($candidates as $payment) {
            $meta = $payment->gateway_metadata ?? [];
            $localStatus = (string) ($meta['status'] ?? 'pending');
            if (in_array($localStatus, ['failed', 'cancelled', 'risk_held', 'risk_rejected', 'fulfilled'], true)) {
                continue;
            }

            $attempts = (int) ($meta['recovery_attempts'] ?? 0);
            if ($attempts >= self::MAX_ATTEMPTS) {
                continue;
            }

            if (! empty($meta['next_recovery_at']) && now()->lt(\Carbon\Carbon::parse((string) $meta['next_recovery_at']))) {
                continue;
            }

            try {
                $sandbox = $validator->resolvePaymentSandbox($payment);
                $raw = $sslcommerz->queryByTranId((string) $payment->provider_reference, $sandbox);
                $payload = $validator->extractFirstElement($raw);
                $result = $validator->processProviderPayload($payment, $payload);

                if ($result['status'] === 'fulfilled') {
                    $fulfilled++;
                } elseif (in_array($result['status'], ['failed', 'cancelled'], true)) {
                    $failed++;
                } else {
                    $deferred++;
                }
            } catch (\Throwable $exception) {
                $nextAttempts = $attempts + 1;
                $backoffMinutes = min(240, (int) pow(2, min(6, $nextAttempts)) * 2);
                $payment->forceFill([
                    'gateway_metadata' => array_merge($meta, [
                        'recovery_attempts' => $nextAttempts,
                        'next_recovery_at' => now()->addMinutes($backoffMinutes)->toIso8601String(),
                        'last_recovery_error' => substr($exception->getMessage(), 0, 255),
                    ]),
                ])->save();
                $deferred++;

                Log::warning('SSLCOMMERZ pending payment recovery deferred.', [
                    'verified_payment_id' => $payment->id,
                    'tran_id' => $payment->provider_reference,
                    'attempt' => $nextAttempts,
                    'exception' => $exception::class,
                ]);
            }
        }

        if ($fulfilled > 0 || $failed > 0) {
            $operations->record('finance.reconciliation.stale_pending', null, [
                'gateway' => 'sslcommerz',
                'fulfilled' => $fulfilled,
                'failed_or_cancelled' => $failed,
                'deferred' => $deferred,
            ]);
        }

        $this->info("SSLCOMMERZ recovery complete: fulfilled={$fulfilled}, failed_or_cancelled={$failed}, deferred={$deferred}.");

        return self::SUCCESS;
    }
}
