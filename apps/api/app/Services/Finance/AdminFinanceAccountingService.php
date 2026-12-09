<?php

namespace App\Services\Finance;

use App\Contracts\Repositories\FinanceAccountingRepositoryInterface;
use App\Contracts\Services\AdminFinanceAccountingServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminFinanceAccountingService implements AdminFinanceAccountingServiceInterface
{
    public function __construct(
        private readonly FinanceAccountingRepositoryInterface $repository,
        private readonly FinanceAccountingService $accounting,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function overview(?string $period): array
    {
        $this->accounting->ensureDefaultChart();

        return $this->repository->getOverviewData($period ?: now('UTC')->format('Y-m'));
    }

    public function transitionPeriod(User $actor, array $data): object
    {
        return DB::transaction(function () use ($data, $actor): object {
            $existing = $this->repository->findPeriodByCode($data['period'], true);
            $now = now('UTC');
            if ($existing && $existing->status === 'locked') {
                abort(409, 'Locked financial periods cannot be reopened or modified.');
            }
            $nextStatus = match ($data['action']) {
                'open' => 'open',
                'close' => 'closed',
                'lock' => 'locked',
            };

            if (! $existing) {
                $this->repository->insertPeriod([
                    'id' => (string) Str::uuid7(),
                    'period' => $data['period'],
                    'status' => $nextStatus,
                    'closed_by' => in_array($nextStatus, ['closed', 'locked'], true) ? $actor->getKey() : null,
                    'closed_at' => in_array($nextStatus, ['closed', 'locked'], true) ? $now : null,
                    'locked_by' => $nextStatus === 'locked' ? $actor->getKey() : null,
                    'locked_at' => $nextStatus === 'locked' ? $now : null,
                    'notes' => $data['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $this->repository->updatePeriod($existing->id, [
                    'status' => $nextStatus,
                    'closed_by' => $nextStatus === 'closed' ? $actor->getKey() : $existing->closed_by,
                    'closed_at' => $nextStatus === 'closed' ? ($existing->closed_at ?? $now) : $existing->closed_at,
                    'locked_by' => $nextStatus === 'locked' ? $actor->getKey() : $existing->locked_by,
                    'locked_at' => $nextStatus === 'locked' ? $now : $existing->locked_at,
                    'notes' => $data['notes'] ?? $existing->notes,
                    'updated_at' => $now,
                ]);
            }
            $this->audit->record($actor, 'finance.period.transition', 'finance_period', $data['period'], ['status' => $existing->status ?? 'open'], ['status' => $nextStatus]);

            return $this->repository->findPeriodByCode($data['period']);
        }, 3);
    }

    public function taxRules(): Collection
    {
        return $this->repository->listTaxRules();
    }

    public function saveTaxRule(User $actor, array $data): object
    {
        $now = now('UTC');
        $existing = $this->repository->findTaxRuleByCode($data['code']);
        if ($existing) {
            $this->repository->updateTaxRule($existing->id, [
                ...$data,
                'updated_by' => $actor->getKey(),
                'updated_at' => $now,
            ]);
            $id = $existing->id;
        } else {
            $id = (string) Str::uuid7();
            $this->repository->insertTaxRule([
                ...$data,
                'id' => $id,
                'updated_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $this->audit->record($actor, 'finance.tax_rule.saved', 'finance_tax_rule', $id, $existing ? (array) $existing : null, $data);

        return $this->repository->findTaxRuleById($id);
    }

    public function settlements(int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginateSettlements($perPage);
    }

    public function importSettlement(User $actor, array $data): object
    {
        return $this->accounting->importSettlementBatch(
            $actor,
            $data['period'],
            trim($data['reference_no']),
            $data['currency'] ?? 'BDT',
            $data['lines'],
            $data['store_id'] ?? null,
            (bool) ($data['sandbox'] ?? false)
        );
    }

    public function postSettlement(User $actor, string $batchId): object
    {
        return $this->accounting->postSettlementBatchToGl($actor, $batchId);
    }

    public function glEntries(?string $period, ?string $accountCode): LengthAwarePaginator
    {
        return $this->repository->paginateGlEntries($period, $accountCode);
    }

    public function postGlJournal(User $actor, array $data): void
    {
        $this->accounting->postManualJournal($actor, $data['period'], $data['entry_date'], $data['currency'] ?? 'BDT', $data['description'], $data['lines']);
    }

    public function documents(?string $docType, ?string $status): LengthAwarePaginator
    {
        return $this->repository->paginateDocuments($docType, $status);
    }

    public function storeDocument(User $actor, array $data): object
    {
        $id = DB::transaction(function () use ($data, $actor): string {
            $this->accounting->assertPeriodWritable($data['period']);

            $existing = $this->repository->findDocumentByIdempotencyKey($data['idempotency_key']);
            if ($existing) {
                return (string) $existing->id;
            }

            $id = (string) Str::uuid7();
            $now = now('UTC');
            $tax = (int) ($data['tax_minor'] ?? 0);
            $total = (int) $data['subtotal_minor'] + $tax;
            $this->repository->insertDocument([
                'id' => $id,
                'doc_type' => $data['doc_type'],
                'doc_number' => trim($data['doc_number']),
                'counterparty_name' => trim($data['counterparty_name']),
                'counterparty_ref' => $data['counterparty_ref'] ?? null,
                'currency' => strtoupper($data['currency'] ?? 'BDT'),
                'subtotal_minor' => (int) $data['subtotal_minor'],
                'tax_minor' => $tax,
                'total_minor' => $total,
                'settled_minor' => 0,
                'status' => 'pending_approval',
                'due_date' => $data['due_date'] ?? null,
                'period' => $data['period'],
                'submitted_by' => $actor->getKey(),
                'idempotency_key' => $data['idempotency_key'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'finance.document.created', 'finance_ap_ar_document', $id, null, $data);

            return $id;
        }, 3);

        return $this->repository->findDocumentById($id);
    }

    public function reviewDocument(User $actor, string $docId, array $data): object
    {
        return DB::transaction(function () use ($docId, $data, $actor): object {
            $row = $this->repository->findDocumentById($docId, true);
            abort_unless((bool) $row, 404);
            abort_if((int) $row->submitted_by === (int) $actor->getKey(), 403, 'Independent reviewer required.');
            abort_unless($row->status === 'pending_approval', 409, 'Document is not awaiting approval.');

            $next = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $this->repository->updateDocument($docId, [
                'status' => $next,
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now('UTC'),
                'review_note' => trim($data['note']),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'finance.document.reviewed', 'finance_ap_ar_document', $docId, ['status' => $row->status], ['status' => $next]);

            return $this->repository->findDocumentById($docId);
        }, 3);
    }

    public function settleDocument(User $actor, string $docId, int $amountMinor): object
    {
        return DB::transaction(function () use ($docId, $amountMinor, $actor): object {
            $row = $this->repository->findDocumentById($docId, true);
            abort_unless((bool) $row, 404);
            abort_unless($row->status === 'approved', 409, 'Only approved documents can be settled.');
            $this->accounting->assertPeriodWritable((string) $row->period);

            $nextSettled = (int) $row->settled_minor + $amountMinor;
            abort_if($nextSettled > (int) $row->total_minor, 422, 'Settlement exceeds document total.');

            $isFull = $nextSettled === (int) $row->total_minor;
            $this->repository->updateDocument($docId, [
                'settled_minor' => $nextSettled,
                'status' => $isFull ? 'settled' : 'approved',
                'settled_at' => $isFull ? now('UTC') : null,
                'updated_at' => now('UTC'),
            ]);

            if ($amountMinor > 0) {
                $docType = strtolower((string) $row->doc_type);
                $lines = match ($docType) {
                    'payable', 'ap' => [
                        ['account_code' => '2000', 'debit_minor' => $amountMinor, 'credit_minor' => 0],
                        ['account_code' => '1000', 'debit_minor' => 0, 'credit_minor' => $amountMinor],
                    ],
                    'credit_note' => [
                        ['account_code' => '4000', 'debit_minor' => $amountMinor, 'credit_minor' => 0],
                        ['account_code' => '1100', 'debit_minor' => 0, 'credit_minor' => $amountMinor],
                    ],
                    default => [
                        ['account_code' => '1000', 'debit_minor' => $amountMinor, 'credit_minor' => 0],
                        ['account_code' => '1100', 'debit_minor' => 0, 'credit_minor' => $amountMinor],
                    ],
                };
                $this->accounting->postBalancedEntriesInTransaction(
                    $actor,
                    (string) $row->period,
                    now('UTC')->toDateString(),
                    (string) ($row->currency ?? 'BDT'),
                    'ap_ar_settlement',
                    $docId,
                    sprintf('AP/AR %s settlement (%s)', $docType, $row->document_number ?? $docId),
                    $lines
                );
            }

            $this->audit->record($actor, 'finance.document.settled', 'finance_ap_ar_document', $docId, ['settled_minor' => $row->settled_minor], ['settled_minor' => $nextSettled]);

            return $this->repository->findDocumentById($docId);
        }, 3);
    }

    public function markExpensePaid(User $actor, string $claimId, string $paymentReference): object
    {
        return DB::transaction(function () use ($claimId, $paymentReference, $actor): object {
            $row = $this->repository->findExpenseClaimById($claimId, true);
            abort_unless((bool) $row, 404);
            abort_unless($row->status === 'approved', 409, 'Only approved expense claims can be marked paid.');
            abort_if($row->paid_at !== null, 409, 'Expense claim is already marked paid.');

            $period = substr((string) $row->incurred_on, 0, 7);
            $this->accounting->assertPeriodWritable($period);

            $now = now('UTC');
            $this->repository->updateExpenseClaim($claimId, [
                'paid_at' => $now,
                'payment_reference' => trim($paymentReference),
                'paid_by' => $actor->getKey(),
                'updated_at' => $now,
            ]);

            if ((int) $row->amount_minor > 0) {
                $this->accounting->postBalancedEntriesInTransaction(
                    $actor,
                    $period,
                    $now->toDateString(),
                    (string) ($row->currency ?? 'BDT'),
                    'paid_expense',
                    $claimId,
                    sprintf('Paid expense claim %s (%s)', $claimId, trim($paymentReference)),
                    [
                        ['account_code' => '5200', 'debit_minor' => (int) $row->amount_minor, 'credit_minor' => 0],
                        ['account_code' => '1000', 'debit_minor' => 0, 'credit_minor' => (int) $row->amount_minor],
                    ]
                );
            }

            $this->audit->record($actor, 'finance.expense.marked_paid', 'finance_expense_claim', $claimId, null, ['payment_reference' => trim($paymentReference)]);

            return $this->repository->findExpenseClaimById($claimId);
        }, 3);
    }

    public function listAdjustments(?string $status): LengthAwarePaginator
    {
        return $this->repository->paginateAdjustments($status);
    }

    public function storeAdjustment(User $actor, array $data): object
    {
        $lines = $data['lines'];
        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($lines as $line) {
            $debit = (int) ($line['debit_minor'] ?? 0);
            $credit = (int) ($line['credit_minor'] ?? 0);
            abort_if(($debit > 0) === ($credit > 0), 422, 'Each adjustment line must have either a positive debit or a positive credit.');
            $totalDebit += $debit;
            $totalCredit += $credit;
        }
        abort_if($totalDebit <= 0 || $totalDebit !== $totalCredit, 422, 'Adjustment lines must be balanced with debits equal to credits.');

        $type = (string) ($data['adjustment_type'] ?? 'manual_adjustment');
        $batchId = $data['reference_batch_id'] ?? null;
        if ($type === 'settlement_correction') {
            abort_unless(! empty($batchId) && $this->repository->settlementBatchExists((string) $batchId), 422, 'Settlement corrections require a valid reference_batch_id.');
        }

        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertAdjustment([
            'id' => $id,
            'period' => $data['period'],
            'entry_date' => $data['entry_date'],
            'adjustment_type' => $type,
            'reference_batch_id' => $batchId,
            'currency' => strtoupper((string) ($data['currency'] ?? 'BDT')),
            'reason' => trim((string) $data['reason']),
            'lines' => json_encode($lines),
            'total_minor' => $totalDebit,
            'status' => 'pending_approval',
            'submitted_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record($actor, 'finance.adjustment.submitted', 'finance_accounting_adjustment', $id, null, [
            'period' => $data['period'],
            'adjustment_type' => $type,
            'total_minor' => $totalDebit,
        ]);

        return $this->repository->findAdjustmentById($id);
    }

    public function reviewAdjustment(User $actor, string $adjustmentId, array $data): object
    {
        return DB::transaction(function () use ($actor, $adjustmentId, $data): object {
            $row = $this->repository->findAdjustmentById($adjustmentId, true);
            abort_unless((bool) $row, 404, 'Accounting adjustment not found.');
            abort_unless($row->status === 'pending_approval', 409, 'Only pending adjustments can be reviewed.');
            abort_if((int) $row->submitted_by === (int) $actor->getKey(), 403, 'Independent approver required.');

            $now = now('UTC');
            $nextStatus = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $journalId = null;

            if ($nextStatus === 'approved') {
                $lines = json_decode((string) $row->lines, true) ?: [];
                $journalId = $this->accounting->postBalancedEntriesInTransaction(
                    $actor,
                    (string) $row->period,
                    (string) $row->entry_date,
                    (string) $row->currency,
                    (string) $row->adjustment_type,
                    $adjustmentId,
                    (string) $row->reason,
                    $lines
                );
            }

            $this->repository->updateAdjustment($adjustmentId, [
                'status' => $nextStatus,
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => $now,
                'review_note' => trim((string) $data['note']),
                'gl_journal_id' => $journalId,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'finance.adjustment.'.$nextStatus, 'finance_accounting_adjustment', $adjustmentId, [
                'status' => $row->status,
            ], [
                'status' => $nextStatus,
                'gl_journal_id' => $journalId,
                'note' => trim((string) $data['note']),
            ]);

            return $this->repository->findAdjustmentById($adjustmentId);
        }, 3);
    }

    public function policies(): Collection
    {
        return $this->repository->listPolicies();
    }

    public function savePolicy(User $actor, array $data): object
    {
        $policy = $this->repository->upsertPolicy(
            trim((string) $data['policy_key']),
            $data['policy_value'],
            $data['description'] ?? null,
            (int) $actor->getKey()
        );
        $this->audit->record($actor, 'finance.accounting_policy.saved', 'finance_accounting_policy', (string) $policy->id, null, $data);

        return $policy;
    }

    public function reconciliationReport(?string $period): array
    {
        $resolvedPeriod = $period ?: now('UTC')->format('Y-m');

        return $this->repository->reconciliationReportData($resolvedPeriod);
    }

    public function exportGlCsv(?string $period, ?string $accountCode): StreamedResponse
    {
        $rows = $this->repository->glEntriesForExport($period, $accountCode);
        $filename = 'gl-export-'.($period ?: 'all').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['id', 'period', 'entry_date', 'account_code', 'account_name', 'debit_minor', 'credit_minor', 'currency', 'source_type', 'source_id', 'description', 'created_at']);
            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row->id,
                    $row->period,
                    $row->entry_date,
                    $row->account_code,
                    $row->account_name,
                    $row->debit_minor,
                    $row->credit_minor,
                    $row->currency,
                    $row->source_type,
                    $row->source_id,
                    $row->description,
                    $row->created_at,
                ]);
            }
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
