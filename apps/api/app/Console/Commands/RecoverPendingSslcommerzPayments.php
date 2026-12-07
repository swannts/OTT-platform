<?php

namespace App\Console\Commands;

use App\Models\VerifiedPayment;
use App\Services\Payments\SslcommerzService;
use App\Services\Payments\SslcommerzValidationService;
use App\Support\Operations\OperationsEventLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        $nowIso = now()->toIso8601String();
        $excludedStatuses = [
            SslcommerzValidationService::STATE_FAILED,
            SslcommerzValidationService::STATE_CANCELLED,
            SslcommerzValidationService::STATE_RISK_HELD,
            SslcommerzValidationService::STATE_RISK_REJECTED,
            SslcommerzValidationService::STATE_FULFILLED,
            SslcommerzValidationService::STATE_REFUNDED,
            SslcommerzValidationService::STATE_RECOVERY_EXHAUSTED,
            'init_failed',
        ];

        $candidates = VerifiedPayment::query()
            ->where('gateway', 'sslcommerz')
            ->whereNull('fulfilled_at')
            ->where('created_at', '<=', $cutoff)
            ->where(function ($query) use ($excludedStatuses): void {
                $query->whereNull('gateway_metadata->status')
                    ->orWhereNotIn('gateway_metadata->status', $excludedStatuses);
            })
            ->where(function ($query): void {
                $query->whereNull('gateway_metadata->recovery_attempts')
                    ->orWhere('gateway_metadata->recovery_attempts', '<', self::MAX_ATTEMPTS);
            })
            ->where(function ($query) use ($nowIso): void {
                $query->whereNull('gateway_metadata->next_recovery_at')
                    ->orWhere('gateway_metadata->next_recovery_at', '<=', $nowIso);
            })
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $fulfilled = 0;
        $failed = 0;
        $deferred = 0;
        $exhausted = 0;

        foreach ($candidates as $candidate) {
            $lock = Cache::lock('sslcommerz:recovery:'.$candidate->id, 60);
            if (! $lock->get()) {
                continue;
            }

            try {
                $payment = DB::transaction(function () use ($candidate, $excludedStatuses): ?VerifiedPayment {
                    $locked = VerifiedPayment::query()->lockForUpdate()->find($candidate->id);
                    if (! $locked || $locked->fulfilled_at !== null) {
                        return null;
                    }
                    $meta = is_array($locked->gateway_metadata) ? $locked->gateway_metadata : [];
                    $localStatus = (string) ($meta['status'] ?? SslcommerzValidationService::STATE_PENDING);
                    if (in_array($localStatus, $excludedStatuses, true)) {
                        return null;
                    }
                    if ((int) ($meta['recovery_attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
                        return null;
                    }
                    if (! empty($meta['next_recovery_at']) && now()->lt(\Carbon\Carbon::parse((string) $meta['next_recovery_at']))) {
                        return null;
                    }

                    return $locked;
                }, 3);

                if (! $payment) {
                    continue;
                }

                $sandbox = $validator->resolvePaymentSandbox($payment);
                $storeId = $validator->resolvePaymentStoreId($payment);
                $raw = $sslcommerz->queryByTranId((string) $payment->provider_reference, $sandbox, $storeId);
                $payload = $validator->extractFirstElement($raw);
                $result = $validator->processProviderPayload($payment, $payload);

                if ($result['status'] === SslcommerzValidationService::STATE_FULFILLED) {
                    $fulfilled++;
                } elseif (in_array($result['status'], [SslcommerzValidationService::STATE_FAILED, SslcommerzValidationService::STATE_CANCELLED], true)) {
                    $failed++;
                } else {
                    $deferred++;
                }
            } catch (\Throwable $exception) {
                $escalation = DB::transaction(function () use ($candidate, $exception, $excludedStatuses): ?array {
                    $locked = VerifiedPayment::query()->lockForUpdate()->find($candidate->id);
                    if (! $locked || $locked->fulfilled_at !== null) {
                        return null;
                    }
                    $meta = is_array($locked->gateway_metadata) ? $locked->gateway_metadata : [];
                    $localStatus = (string) ($meta['status'] ?? SslcommerzValidationService::STATE_PENDING);
                    if (in_array($localStatus, $excludedStatuses, true)) {
                        return null;
                    }

                    $nextAttempts = (int) ($meta['recovery_attempts'] ?? 0) + 1;
                    $isExhausted = $nextAttempts >= self::MAX_ATTEMPTS;
                    $backoffMinutes = min(240, (int) pow(2, min(6, $nextAttempts)) * 2);

                    $updates = [
                        'recovery_attempts' => $nextAttempts,
                        'last_recovery_error' => substr($exception->getMessage(), 0, 255),
                    ];
                    if ($isExhausted) {
                        $updates['status'] = SslcommerzValidationService::STATE_RECOVERY_EXHAUSTED;
                        $updates['recovery_exhausted_at'] = now()->toIso8601String();
                    } else {
                        $updates['next_recovery_at'] = now()->addMinutes($backoffMinutes)->toIso8601String();
                    }

                    $locked->forceFill([
                        'gateway_metadata' => array_merge($meta, $updates),
                    ])->save();

                    return ['attempts' => $nextAttempts, 'exhausted' => $isExhausted];
                }, 3);

                if ($escalation !== null) {
                    if ($escalation['exhausted']) {
                        $exhausted++;
                        $operations->record('finance.reconciliation.recovery_exhausted', null, [
                            'gateway' => 'sslcommerz',
                            'verified_payment_id' => $candidate->id,
                            'tran_id' => $candidate->provider_reference,
                            'attempts' => $escalation['attempts'],
                        ]);
                        Log::error('SSLCOMMERZ payment recovery exhausted max retries.', [
                            'verified_payment_id' => $candidate->id,
                            'tran_id' => $candidate->provider_reference,
                            'attempts' => $escalation['attempts'],
                        ]);
                    } else {
                        $deferred++;
                        Log::warning('SSLCOMMERZ pending payment recovery deferred.', [
                            'verified_payment_id' => $candidate->id,
                            'tran_id' => $candidate->provider_reference,
                            'attempt' => $escalation['attempts'],
                            'exception' => $exception::class,
                        ]);
                    }
                }
            } finally {
                $lock->release();
            }
        }

        if ($fulfilled > 0 || $failed > 0 || $exhausted > 0) {
            $operations->record('finance.reconciliation.stale_pending', null, [
                'gateway' => 'sslcommerz',
                'fulfilled' => $fulfilled,
                'failed_or_cancelled' => $failed,
                'deferred' => $deferred,
                'exhausted' => $exhausted,
            ]);
        }

        $this->info("SSLCOMMERZ recovery complete: fulfilled={$fulfilled}, failed_or_cancelled={$failed}, deferred={$deferred}, exhausted={$exhausted}.");

        return self::SUCCESS;
    }
}
