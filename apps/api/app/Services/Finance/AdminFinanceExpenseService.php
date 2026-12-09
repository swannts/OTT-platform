<?php

namespace App\Services\Finance;

use App\Contracts\Repositories\FinanceExpenseRepositoryInterface;
use App\Contracts\Services\AdminFinanceExpenseServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminFinanceExpenseService implements AdminFinanceExpenseServiceInterface
{
    public function __construct(
        private readonly FinanceExpenseRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function summary(): array
    {
        return [
            'pending_approval' => $this->repository->countByStatus('pending_approval'),
            'rejected' => $this->repository->countByStatus('rejected'),
            'approved_claims' => $this->repository->getApprovedClaimsSummary(),
            'basis' => 'approved_claims_not_payment_or_accounting_postings',
        ];
    }

    public function listClaims(array $filters): LengthAwarePaginator
    {
        return $this->repository->paginateClaims($filters);
    }

    public function createClaim(User $actor, array $data): array
    {
        $data['supplier_name'] = trim($data['supplier_name']);
        $data['supplier_invoice_number'] = trim($data['supplier_invoice_number']);
        $data['amount_minor'] = (int) $data['amount_minor'];
        $data['currency'] = strtoupper($data['currency']);
        $data['description'] = trim($data['description']);
        $data['evidence_reference'] = trim($data['evidence_reference']);
        $data['submission_reason'] = trim($data['submission_reason']);
        $requestHash = hash('sha256', json_encode(array_intersect_key($data, array_flip([
            'supplier_name', 'supplier_invoice_number', 'category', 'description', 'amount_minor',
            'currency', 'incurred_on', 'evidence_reference', 'submission_reason',
        ])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $idempotency = strtolower($data['idempotency_key']);

        $existing = $this->repository->findByIdempotencyKey($idempotency);
        if ($existing) {
            abort_unless((int) $existing->submitted_by === (int) $actor->id && hash_equals($existing->request_hash, $requestHash), 409, 'This idempotency key is already bound to a different expense claim.');

            return ['claim' => $existing, 'idempotent_replay' => true, 'status_code' => 200];
        }

        $invoiceKey = hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', $data['supplier_name'])).'|'.mb_strtolower($data['supplier_invoice_number']));
        abort_if($this->repository->existsBySupplierInvoiceKey($invoiceKey), 409, 'A claim for this supplier invoice already exists.');

        try {
            $claim = DB::transaction(function () use ($data, $actor, $requestHash, $idempotency, $invoiceKey): object {
                $id = (string) Str::uuid7();
                $now = now();
                $this->repository->insertClaim([
                    'id' => $id,
                    'supplier_name' => $data['supplier_name'],
                    'supplier_invoice_number' => $data['supplier_invoice_number'],
                    'supplier_invoice_key' => $invoiceKey,
                    'category' => $data['category'],
                    'description' => $data['description'],
                    'amount_minor' => (int) $data['amount_minor'],
                    'currency' => $data['currency'],
                    'incurred_on' => $data['incurred_on'],
                    'evidence_reference' => $data['evidence_reference'],
                    'submission_reason' => $data['submission_reason'],
                    'status' => 'pending_approval',
                    'idempotency_key' => $idempotency,
                    'request_hash' => $requestHash,
                    'submitted_by' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->audit->record($actor, 'finance.expense_claim.submitted', 'finance_expense_claim', $id, null, [
                    'category' => $data['category'],
                    'amount_minor' => (int) $data['amount_minor'],
                    'currency' => $data['currency'],
                    'invoice_reference_hash' => $invoiceKey,
                    'status' => 'pending_approval',
                    'reason' => $data['submission_reason'],
                ]);

                return $this->repository->findClaimById($id);
            });
        } catch (QueryException $exception) {
            $replay = $this->repository->findByIdempotencyKey($idempotency);
            if ($replay && (int) $replay->submitted_by === (int) $actor->id && hash_equals($replay->request_hash, $requestHash)) {
                return ['claim' => $replay, 'idempotent_replay' => true, 'status_code' => 200];
            }
            if ($this->repository->existsBySupplierInvoiceKey($invoiceKey)) {
                abort(409, 'A claim for this supplier invoice already exists.');
            }
            throw $exception;
        }

        return ['claim' => $claim, 'idempotent_replay' => false, 'status_code' => 201];
    }

    public function reviewClaim(User $actor, string $claimId, array $data): object
    {
        abort_unless(Str::isUuid($claimId), 404);

        return DB::transaction(function () use ($claimId, $data, $actor): object {
            $row = $this->repository->findClaimById($claimId, true);
            abort_if(! $row, 404);
            abort_unless((int) $row->submitted_by !== (int) $actor->id, 403, 'Expense claims require an independent reviewer.');
            abort_if($row->status !== 'pending_approval', 409, 'This expense claim has already been reviewed.');

            $status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $reviewedAt = now();
            $this->repository->updateClaim($claimId, [
                'status' => $status,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt,
                'decision_reason' => trim($data['reason']),
                'updated_at' => $reviewedAt,
            ]);
            $this->audit->record($actor, 'finance.expense_claim.'.$status, 'finance_expense_claim', $claimId,
                ['status' => $row->status, 'reviewed_by' => null], ['status' => $status, 'reviewed_by' => $actor->id, 'reason' => trim($data['reason'])]);

            return $this->repository->findClaimById($claimId);
        });
    }
}
