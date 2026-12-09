<?php

namespace App\Repositories\Finance;

use App\Contracts\Repositories\FinanceAccountingRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FinanceAccountingRepository implements FinanceAccountingRepositoryInterface
{
    public function getOverviewData(string $period): array
    {
        $trialBalance = DB::table('finance_gl_entries as e')
            ->join('finance_gl_accounts as a', 'a.code', '=', 'e.account_code')
            ->where('e.period', $period)
            ->groupBy('a.code', 'a.name', 'a.account_type', 'e.currency')
            ->selectRaw('a.code, a.name, a.account_type, e.currency, SUM(e.debit_minor) as total_debit_minor, SUM(e.credit_minor) as total_credit_minor')
            ->orderBy('a.code')
            ->get();

        $budgetVsActual = DB::table('finance_budget_scopes as s')
            ->join('finance_budget_versions as v', function ($join): void {
                $join->on('v.scope_id', '=', 's.id')->where('v.status', '=', 'approved');
            })
            ->where('s.period', $period)
            ->get(['s.category', 's.currency', 'v.amount_minor as budget_minor'])
            ->map(function (object $row) use ($period): object {
                $paid = (int) DB::table('finance_expense_claims')
                    ->where('category', $row->category)
                    ->where('currency', $row->currency)
                    ->where('status', 'approved')
                    ->whereNotNull('paid_at')
                    ->whereRaw("DATE_FORMAT(incurred_on, '%Y-%m') = ?", [$period])
                    ->sum('amount_minor');
                $approvedUnpaid = (int) DB::table('finance_expense_claims')
                    ->where('category', $row->category)
                    ->where('currency', $row->currency)
                    ->where('status', 'approved')
                    ->whereNull('paid_at')
                    ->whereRaw("DATE_FORMAT(incurred_on, '%Y-%m') = ?", [$period])
                    ->sum('amount_minor');

                return (object) [
                    'category' => $row->category,
                    'currency' => $row->currency,
                    'budget_minor' => (int) $row->budget_minor,
                    'paid_actual_minor' => $paid,
                    'approved_unpaid_minor' => $approvedUnpaid,
                    'remaining_minor' => (int) $row->budget_minor - $paid,
                ];
            });

        return [
            'period' => $period,
            'periods' => DB::table('finance_periods')->orderByDesc('period')->limit(24)->get(),
            'trial_balance' => $trialBalance,
            'budget_vs_actual' => $budgetVsActual,
            'accounts' => DB::table('finance_gl_accounts')->orderBy('code')->get(),
        ];
    }

    public function findPeriodByCode(string $period, bool $lock = false): ?object
    {
        $query = DB::table('finance_periods')->where('period', $period);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function insertPeriod(array $attributes): void
    {
        DB::table('finance_periods')->insert($attributes);
    }

    public function updatePeriod(string $id, array $attributes): void
    {
        DB::table('finance_periods')->where('id', $id)->update($attributes);
    }

    public function listTaxRules(): Collection
    {
        return DB::table('finance_tax_rules')->orderBy('code')->get();
    }

    public function findTaxRuleByCode(string $code): ?object
    {
        return DB::table('finance_tax_rules')->where('code', $code)->first();
    }

    public function findTaxRuleById(string $id): ?object
    {
        return DB::table('finance_tax_rules')->where('id', $id)->first();
    }

    public function insertTaxRule(array $attributes): void
    {
        DB::table('finance_tax_rules')->insert($attributes);
    }

    public function updateTaxRule(string $id, array $attributes): void
    {
        DB::table('finance_tax_rules')->where('id', $id)->update($attributes);
    }

    public function paginateSettlements(int $perPage): LengthAwarePaginator
    {
        return DB::table('finance_settlement_batches')->orderByDesc('created_at')->paginate($perPage);
    }

    public function paginateGlEntries(?string $period, ?string $accountCode, int $perPage = 50): LengthAwarePaginator
    {
        $query = DB::table('finance_gl_entries as e')
            ->leftJoin('finance_gl_accounts as a', 'a.code', '=', 'e.account_code')
            ->select('e.*', 'a.name as account_name');

        if ($period !== null && $period !== '') {
            $query->where('e.period', $period);
        }
        if ($accountCode !== null && $accountCode !== '') {
            $query->where('e.account_code', $accountCode);
        }

        return $query->orderByDesc('e.entry_date')->orderByDesc('e.created_at')->paginate($perPage);
    }

    public function paginateDocuments(?string $docType, ?string $status, int $perPage = 25): LengthAwarePaginator
    {
        $query = DB::table('finance_ap_ar_documents');
        if ($docType !== null && $docType !== '') {
            $query->where('doc_type', $docType);
        }
        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    public function findDocumentByIdempotencyKey(string $idempotencyKey): ?object
    {
        return DB::table('finance_ap_ar_documents')->where('idempotency_key', $idempotencyKey)->first();
    }

    public function findDocumentById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('finance_ap_ar_documents')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function insertDocument(array $attributes): void
    {
        DB::table('finance_ap_ar_documents')->insert($attributes);
    }

    public function updateDocument(string $id, array $attributes): void
    {
        DB::table('finance_ap_ar_documents')->where('id', $id)->update($attributes);
    }

    public function findExpenseClaimById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('finance_expense_claims')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateExpenseClaim(string $id, array $attributes): void
    {
        DB::table('finance_expense_claims')->where('id', $id)->update($attributes);
    }
}
