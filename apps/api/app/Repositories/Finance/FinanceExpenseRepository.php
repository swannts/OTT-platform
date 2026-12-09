<?php

namespace App\Repositories\Finance;

use App\Contracts\Repositories\FinanceExpenseRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FinanceExpenseRepository implements FinanceExpenseRepositoryInterface
{
    public function getApprovedClaimsSummary(): Collection
    {
        return DB::table('finance_expense_claims')
            ->where('status', 'approved')
            ->select('currency')
            ->selectRaw('COUNT(*) as approved_claim_count, SUM(amount_minor) as approved_claims_minor')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();
    }

    public function countByStatus(string $status): int
    {
        return DB::table('finance_expense_claims')->where('status', $status)->count();
    }

    public function paginateClaims(array $filters): LengthAwarePaginator
    {
        $query = DB::table('finance_expense_claims as claims')
            ->leftJoin('users as submitter', 'submitter.id', '=', 'claims.submitted_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'claims.reviewed_by')
            ->select([
                'claims.id', 'claims.supplier_name', 'claims.supplier_invoice_number', 'claims.category',
                'claims.description', 'claims.amount_minor', 'claims.currency', 'claims.incurred_on',
                'claims.evidence_reference', 'claims.submission_reason', 'claims.status', 'claims.submitted_by',
                'claims.reviewed_by', 'claims.reviewed_at', 'claims.decision_reason', 'claims.created_at',
                'submitter.first_name as submitter_first_name', 'submitter.last_name as submitter_last_name',
                'submitter.email as submitter_email', 'reviewer.first_name as reviewer_first_name',
                'reviewer.last_name as reviewer_last_name', 'reviewer.email as reviewer_email',
            ]);

        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim((string) $filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('claims.supplier_name', 'like', $term)
                ->orWhere('claims.supplier_invoice_number', 'like', $term)
                ->orWhere('claims.evidence_reference', 'like', $term));
        }

        foreach (['category', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where('claims.'.$field, $filters[$field]);
            }
        }

        if (isset($filters['currency'])) {
            $query->where('claims.currency', strtoupper((string) $filters['currency']));
        }
        if (isset($filters['from'])) {
            $query->whereDate('claims.incurred_on', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->whereDate('claims.incurred_on', '<=', $filters['to']);
        }

        return $query->orderByDesc('claims.incurred_on')
            ->orderByDesc('claims.created_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?object
    {
        return DB::table('finance_expense_claims')->where('idempotency_key', $idempotencyKey)->first();
    }

    public function existsBySupplierInvoiceKey(string $invoiceKey): bool
    {
        return DB::table('finance_expense_claims')->where('supplier_invoice_key', $invoiceKey)->exists();
    }

    public function insertClaim(array $attributes): void
    {
        DB::table('finance_expense_claims')->insert($attributes);
    }

    public function findClaimById(string $claimId, bool $lock = false): ?object
    {
        $query = DB::table('finance_expense_claims')->where('id', $claimId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateClaim(string $claimId, array $attributes): void
    {
        DB::table('finance_expense_claims')->where('id', $claimId)->update($attributes);
    }
}
