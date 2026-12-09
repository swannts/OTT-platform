<?php

namespace App\Services\Finance;

use App\Models\User;
use App\Models\VerifiedPayment;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class FinanceAccountingService
{
    private const DEFAULT_ACCOUNTS = [
        ['code' => '1000', 'name' => 'Cash and Bank (BDT)', 'account_type' => 'asset'],
        ['code' => '1100', 'name' => 'Accounts Receivable', 'account_type' => 'asset'],
        ['code' => '1200', 'name' => 'SSLCOMMERZ Clearing', 'account_type' => 'asset'],
        ['code' => '2000', 'name' => 'Accounts Payable', 'account_type' => 'liability'],
        ['code' => '2100', 'name' => 'VAT and Tax Payable', 'account_type' => 'liability'],
        ['code' => '2200', 'name' => 'Royalties Payable', 'account_type' => 'liability'],
        ['code' => '4000', 'name' => 'Subscription Revenue', 'account_type' => 'revenue'],
        ['code' => '4100', 'name' => 'PPV Revenue', 'account_type' => 'revenue'],
        ['code' => '4200', 'name' => 'Advertising Revenue', 'account_type' => 'revenue'],
        ['code' => '5000', 'name' => 'Payment Gateway Fees', 'account_type' => 'expense'],
        ['code' => '5100', 'name' => 'Content Acquisition & Royalties', 'account_type' => 'expense'],
        ['code' => '5200', 'name' => 'Operating Expenses', 'account_type' => 'expense'],
    ];

    public function __construct(private readonly AdminAuditLogger $audit) {}

    public function ensureDefaultChart(): void
    {
        if (DB::table('finance_gl_accounts')->exists()) {
            return;
        }

        $now = now('UTC');
        $rows = array_map(fn (array $acc): array => [
            'id' => (string) Str::uuid7(),
            'code' => $acc['code'],
            'name' => $acc['name'],
            'account_type' => $acc['account_type'],
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::DEFAULT_ACCOUNTS);

        DB::table('finance_gl_accounts')->insertOrIgnore($rows);
    }

    public function assertPeriodWritable(string $period): void
    {
        $now = now('UTC');
        DB::table('finance_periods')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'period' => $period,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = DB::table('finance_periods')->where('period', $period)->lockForUpdate()->first();
        if ($row && in_array($row->status, ['closed', 'locked'], true)) {
            throw new RuntimeException("Financial period [{$period}] is {$row->status} and cannot accept new postings.");
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function importSettlementBatch(User $actor, string $period, string $referenceNo, string $currency, array $lines, ?string $storeId = null, bool $sandbox = false): object
    {
        return DB::transaction(function () use ($actor, $period, $referenceNo, $currency, $lines, $storeId, $sandbox): object {
            $this->assertPeriodWritable($period);

            $existing = DB::table('finance_settlement_batches')->where('reference_no', $referenceNo)->first();
            if ($existing) {
                throw new RuntimeException("Settlement batch [{$referenceNo}] already exists.");
            }

            $batchId = (string) Str::uuid7();
            $now = now('UTC');
            $totalGross = 0;
            $totalFee = 0;
            $totalNet = 0;
            $matched = 0;
            $mismatched = 0;

            $tranIds = array_values(array_unique(array_map(fn (array $l): string => trim((string) $l['tran_id']), $lines)));
            $payments = VerifiedPayment::query()
                ->where('gateway', 'sslcommerz')
                ->whereIn('provider_reference', $tranIds)
                ->get()
                ->keyBy('provider_reference');

            $paymentIds = $payments->pluck('id')->all();
            $alreadySettledPaymentIds = $paymentIds !== []
                ? DB::table('finance_settlement_lines')
                    ->whereIn('verified_payment_id', $paymentIds)
                    ->where('match_status', 'matched')
                    ->pluck('verified_payment_id')
                    ->all()
                : [];
            $seenTranIds = [];

            $insertLines = [];
            foreach ($lines as $line) {
                $tranId = trim((string) $line['tran_id']);
                $lineBankTranId = isset($line['bank_tran_id']) ? trim((string) $line['bank_tran_id']) : '';
                $gross = (int) $line['gross_minor'];
                $fee = (int) ($line['gateway_fee_minor'] ?? 0);
                $net = (int) $line['net_minor'];
                $lineCurrency = strtoupper(trim((string) ($line['currency'] ?? $currency)));

                $payment = $payments->get($tranId);
                $paymentMeta = $payment && is_array($payment->gateway_metadata) ? $payment->gateway_metadata : [];
                $paymentSandbox = (bool) ($paymentMeta['sandbox'] ?? false);
                $paymentStoreId = trim((string) ($paymentMeta['store_id'] ?? ''));

                $matchStatus = 'unmatched';
                $note = null;
                if (isset($seenTranIds[$tranId])) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'Duplicate tran_id within settlement batch.';
                } elseif (! $payment) {
                    $mismatched++;
                    $note = 'No matching VerifiedPayment record found.';
                } elseif (in_array($payment->id, $alreadySettledPaymentIds, true)) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'VerifiedPayment is already allocated to a prior settlement.';
                } elseif ($payment->fulfilled_at === null) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'Payment has not been fulfilled.';
                } elseif ($paymentSandbox !== $sandbox) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'Payment sandbox/production environment does not match settlement batch.';
                } elseif ($storeId === null || $storeId === '' || $paymentStoreId === '' || $paymentStoreId !== $storeId) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'Payment merchant store_id is missing or does not match settlement batch.';
                } elseif ($lineBankTranId === '' || trim((string) ($payment->bank_tran_id ?? '')) === '' || $lineBankTranId !== trim((string) $payment->bank_tran_id)) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'Bank transaction ID is missing or does not match VerifiedPayment.';
                } elseif ((int) $payment->amount_minor !== $gross || strtoupper((string) $payment->currency) !== $lineCurrency) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'Gross amount or currency differs from VerifiedPayment.';
                } elseif ($gross - $fee !== $net) {
                    $matchStatus = 'mismatch';
                    $mismatched++;
                    $note = 'Gross minus gateway fee does not equal net amount.';
                } else {
                    $matchStatus = 'matched';
                    $matched++;
                    $alreadySettledPaymentIds[] = $payment->id;
                }
                $seenTranIds[$tranId] = true;

                $totalGross += $gross;
                $totalFee += $fee;
                $totalNet += $net;

                $insertLines[] = [
                    'id' => (string) Str::uuid7(),
                    'batch_id' => $batchId,
                    'tran_id' => $tranId,
                    'bank_tran_id' => $lineBankTranId !== '' ? $lineBankTranId : null,
                    'verified_payment_id' => $payment?->id,
                    'allocated_payment_id' => $matchStatus === 'matched' ? $payment?->id : null,
                    'gross_minor' => $gross,
                    'gateway_fee_minor' => $fee,
                    'net_minor' => $net,
                    'currency' => $lineCurrency,
                    'settled_at' => ! empty($line['settled_at']) ? date('Y-m-d H:i:s', strtotime((string) $line['settled_at'])) : null,
                    'match_status' => $matchStatus,
                    'discrepancy_note' => $note,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('finance_settlement_batches')->insert([
                'id' => $batchId,
                'gateway' => 'sslcommerz',
                'period' => $period,
                'reference_no' => $referenceNo,
                'currency' => strtoupper($currency),
                'total_gross_minor' => $totalGross,
                'total_fee_minor' => $totalFee,
                'total_net_minor' => $totalNet,
                'line_count' => count($insertLines),
                'matched_count' => $matched,
                'mismatch_count' => $mismatched,
                'status' => $mismatched === 0 ? 'reconciled' : 'imported',
                'imported_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($insertLines !== []) {
                DB::table('finance_settlement_lines')->insert($insertLines);
            }

            $this->audit->record($actor, 'finance.settlement.imported', 'finance_settlement_batch', $batchId, null, [
                'reference_no' => $referenceNo,
                'period' => $period,
                'line_count' => count($insertLines),
                'matched_count' => $matched,
                'mismatch_count' => $mismatched,
            ]);

            return DB::table('finance_settlement_batches')->where('id', $batchId)->first();
        }, 3);
    }

    public function postSettlementBatchToGl(User $actor, string $batchId): object
    {
        $this->ensureDefaultChart();

        return DB::transaction(function () use ($actor, $batchId): object {
            $batch = DB::table('finance_settlement_batches')->where('id', $batchId)->lockForUpdate()->first();
            if (! $batch) {
                throw new RuntimeException('Settlement batch not found.');
            }
            if ($batch->status === 'posted') {
                return $batch;
            }
            if ((int) $batch->mismatch_count > 0 || $batch->status !== 'reconciled') {
                throw new RuntimeException('Only fully reconciled settlement batches with zero mismatches can be posted to the general ledger.');
            }
            $this->assertPeriodWritable((string) $batch->period);

            $now = now('UTC');
            $entryDate = $now->toDateString();
            $entries = [
                [
                    'id' => (string) Str::uuid7(),
                    'period' => $batch->period,
                    'entry_date' => $entryDate,
                    'account_code' => '1000',
                    'debit_minor' => (int) $batch->total_net_minor,
                    'credit_minor' => 0,
                    'currency' => $batch->currency,
                    'source_type' => 'settlement_batch',
                    'source_id' => $batch->id,
                    'description' => "SSLCOMMERZ settlement net bank deposit ({$batch->reference_no})",
                    'created_by' => $actor->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => (string) Str::uuid7(),
                    'period' => $batch->period,
                    'entry_date' => $entryDate,
                    'account_code' => '5000',
                    'debit_minor' => (int) $batch->total_fee_minor,
                    'credit_minor' => 0,
                    'currency' => $batch->currency,
                    'source_type' => 'settlement_batch',
                    'source_id' => $batch->id,
                    'description' => "SSLCOMMERZ gateway fees ({$batch->reference_no})",
                    'created_by' => $actor->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => (string) Str::uuid7(),
                    'period' => $batch->period,
                    'entry_date' => $entryDate,
                    'account_code' => '1200',
                    'debit_minor' => 0,
                    'credit_minor' => (int) $batch->total_gross_minor,
                    'currency' => $batch->currency,
                    'source_type' => 'settlement_batch',
                    'source_id' => $batch->id,
                    'description' => "SSLCOMMERZ clearing settlement ({$batch->reference_no})",
                    'created_by' => $actor->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ];

            DB::table('finance_gl_entries')->insert($entries);
            DB::table('finance_settlement_batches')->where('id', $batchId)->update([
                'status' => 'posted',
                'posted_by' => $actor->getKey(),
                'posted_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'finance.settlement.posted_gl', 'finance_settlement_batch', $batchId, ['status' => $batch->status], ['status' => 'posted']);

            return DB::table('finance_settlement_batches')->where('id', $batchId)->first();
        }, 3);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function postBalancedEntriesInTransaction(
        User $actor,
        string $period,
        string $entryDate,
        string $currency,
        string $sourceType,
        string $sourceId,
        string $description,
        array $lines
    ): string {
        $this->ensureDefaultChart();

        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($lines as $line) {
            $debit = (int) ($line['debit_minor'] ?? 0);
            $credit = (int) ($line['credit_minor'] ?? 0);
            if (($debit > 0) === ($credit > 0)) {
                throw new RuntimeException('Each journal line must have either a positive debit or a positive credit, not both or zero.');
            }
            $totalDebit += $debit;
            $totalCredit += $credit;
        }
        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw new RuntimeException('Journal entry must be balanced with positive total debits equal to credits.');
        }

        $this->assertPeriodWritable($period);
        $now = now('UTC');
        $rows = [];
        foreach ($lines as $line) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'period' => $period,
                'entry_date' => $entryDate,
                'account_code' => (string) $line['account_code'],
                'debit_minor' => (int) ($line['debit_minor'] ?? 0),
                'credit_minor' => (int) ($line['credit_minor'] ?? 0),
                'currency' => strtoupper($currency),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'description' => $description,
                'created_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('finance_gl_entries')->insert($rows);
        $this->audit->record($actor, 'finance.gl.journal_posted', 'finance_gl_journal', $sourceId, null, [
            'period' => $period,
            'source_type' => $sourceType,
            'currency' => strtoupper($currency),
            'lines' => count($rows),
        ]);

        return $sourceId;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function postManualJournal(User $actor, string $period, string $entryDate, string $currency, string $description, array $lines): void
    {
        DB::transaction(function () use ($actor, $period, $entryDate, $currency, $description, $lines): void {
            $this->postBalancedEntriesInTransaction(
                $actor,
                $period,
                $entryDate,
                $currency,
                'manual_journal',
                (string) Str::uuid7(),
                $description,
                $lines
            );
        }, 3);
    }
}
