<?php

namespace App\Repositories\Finance;

use App\Contracts\Repositories\FinanceBudgetRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FinanceBudgetRepository implements FinanceBudgetRepositoryInterface
{
    public function paginateVersions(array $filters): LengthAwarePaginator
    {
        $query = DB::table('finance_budget_versions as versions')
            ->join('finance_budget_scopes as scopes', 'scopes.id', '=', 'versions.scope_id')
            ->leftJoin('users as submitter', 'submitter.id', '=', 'versions.submitted_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'versions.reviewed_by')
            ->select([
                'versions.id', 'versions.scope_id', 'versions.revision', 'versions.amount_minor', 'versions.status',
                'versions.submission_reason', 'versions.submitted_by', 'versions.reviewed_by', 'versions.reviewed_at',
                'versions.decision_reason', 'versions.created_at', 'scopes.period', 'scopes.category', 'scopes.currency',
                'submitter.first_name as submitter_first_name', 'submitter.last_name as submitter_last_name',
                'submitter.email as submitter_email', 'reviewer.first_name as reviewer_first_name',
                'reviewer.last_name as reviewer_last_name', 'reviewer.email as reviewer_email',
            ]);

        if (isset($filters['period'])) {
            $query->where('scopes.period', $filters['period']);
        }
        if (isset($filters['category'])) {
            $query->where('scopes.category', $filters['category']);
        }
        if (isset($filters['currency'])) {
            $query->where('scopes.currency', strtoupper((string) $filters['currency']));
        }

        return $query->orderByDesc('scopes.period')
            ->orderBy('scopes.category')
            ->orderByDesc('versions.revision')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function getClaimTotalsForPeriods(Collection $periods, Collection $categories, Collection $currencies): Collection
    {
        if ($periods->isEmpty()) {
            return collect();
        }

        $from = $periods->first().'-01';
        $until = date('Y-m-d', strtotime($periods->last().'-01 +1 month'));

        return DB::table('finance_expense_claims')
            ->whereIn('category', $categories)
            ->whereIn('currency', $currencies)
            ->where('incurred_on', '>=', $from)
            ->where('incurred_on', '<', $until)
            ->select('category', 'currency', 'status')
            ->selectRaw("DATE_FORMAT(incurred_on, '%Y-%m') as period, SUM(amount_minor) as total_minor")
            ->groupBy('category', 'currency', 'status')
            ->groupByRaw("DATE_FORMAT(incurred_on, '%Y-%m')")
            ->get()
            ->keyBy(fn (object $row): string => $row->period.'|'.$row->category.'|'.$row->currency.'|'.$row->status);
    }

    public function findVersionByIdempotencyKey(string $idempotencyKey): ?object
    {
        return DB::table('finance_budget_versions')->where('idempotency_key', $idempotencyKey)->first();
    }

    public function ensureScopeAndLock(string $period, string $category, string $currency): object
    {
        $now = now();
        DB::table('finance_budget_scopes')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'period' => $period,
            'category' => $category,
            'currency' => $currency,
            'next_revision' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('finance_budget_scopes')
            ->where('period', $period)
            ->where('category', $category)
            ->where('currency', $currency)
            ->lockForUpdate()
            ->first();
    }

    public function hasPendingVersionForScope(string $scopeId): bool
    {
        return DB::table('finance_budget_versions')
            ->where('scope_id', $scopeId)
            ->where('status', 'pending_approval')
            ->exists();
    }

    public function insertVersion(array $attributes): void
    {
        DB::table('finance_budget_versions')->insert($attributes);
    }

    public function incrementScopeNextRevision(string $scopeId, int $nextRevision): void
    {
        DB::table('finance_budget_scopes')
            ->where('id', $scopeId)
            ->update(['next_revision' => $nextRevision, 'updated_at' => now()]);
    }

    public function findVersionById(string $versionId, bool $lock = false): ?object
    {
        $query = DB::table('finance_budget_versions')->where('id', $versionId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function findScopeForUpdate(string $scopeId): ?object
    {
        return DB::table('finance_budget_scopes')->where('id', $scopeId)->lockForUpdate()->first();
    }

    public function supersedeApprovedVersions(string $scopeId): void
    {
        DB::table('finance_budget_versions')
            ->where('scope_id', $scopeId)
            ->where('status', 'approved')
            ->update(['status' => 'superseded', 'updated_at' => now()]);
    }

    public function updateVersion(string $versionId, array $attributes): void
    {
        DB::table('finance_budget_versions')->where('id', $versionId)->update($attributes);
    }
}
