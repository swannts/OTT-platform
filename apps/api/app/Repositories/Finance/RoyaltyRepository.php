<?php

namespace App\Repositories\Finance;

use App\Contracts\Repositories\RoyaltyRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RoyaltyRepository implements RoyaltyRepositoryInterface
{
    public function paginateRules(int $perPage = 25): LengthAwarePaginator
    {
        return DB::table('royalty_rules as r')
            ->leftJoin('commercial_partners as p', 'p.id', '=', 'r.partner_id')
            ->select('r.*', 'p.display_name as partner_name')
            ->orderByDesc('r.created_at')
            ->paginate($perPage);
    }

    public function findPartnerForUpdate(string $partnerId): ?object
    {
        return DB::table('commercial_partners')->where('id', $partnerId)->lockForUpdate()->first();
    }

    public function getMaxRuleVersionForPartner(string $partnerId): int
    {
        return (int) DB::table('royalty_rules')->where('partner_id', $partnerId)->max('rule_version');
    }

    public function insertRule(array $attributes): void
    {
        DB::table('royalty_rules')->insert($attributes);
    }

    public function findRuleById(string $ruleId, bool $lock = false): ?object
    {
        $query = DB::table('royalty_rules')->where('id', $ruleId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function findApprovedRulesForScopeForUpdate(string $partnerId, string $exceptRuleId, ?string $contentType, ?int $contentId): Collection
    {
        return DB::table('royalty_rules')
            ->where('partner_id', $partnerId)
            ->where('id', '!=', $exceptRuleId)
            ->where('status', 'approved')
            ->when($contentType, fn ($q) => $q->where('content_type', $contentType)->where('content_id', $contentId))
            ->when(! $contentType, fn ($q) => $q->whereNull('content_type')->whereNull('content_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function updateRule(string $ruleId, array $attributes): void
    {
        DB::table('royalty_rules')->where('id', $ruleId)->update($attributes);
    }

    public function paginateStatements(int $perPage = 25): LengthAwarePaginator
    {
        return DB::table('royalty_statements as s')
            ->leftJoin('commercial_partners as p', 'p.id', '=', 's.partner_id')
            ->select('s.*', 'p.display_name as partner_name')
            ->orderByDesc('s.created_at')
            ->paginate($perPage);
    }

    public function findStatementById(string $statementId, bool $lock = false): ?object
    {
        $query = DB::table('royalty_statements')->where('id', $statementId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateStatement(string $statementId, array $attributes): void
    {
        DB::table('royalty_statements')->where('id', $statementId)->update($attributes);
    }

    public function insertAdjustment(array $attributes): void
    {
        DB::table('royalty_adjustments')->insert($attributes);
    }

    public function paginateDisputes(int $perPage = 25): LengthAwarePaginator
    {
        return DB::table('royalty_disputes')->orderByDesc('created_at')->paginate($perPage);
    }

    public function insertDispute(array $attributes): void
    {
        DB::table('royalty_disputes')->insert($attributes);
    }

    public function findDisputeById(string $id): ?object
    {
        return DB::table('royalty_disputes')->where('id', $id)->first();
    }

    public function findCommercialsByOpportunity(string $opportunityId, bool $lock = false): ?object
    {
        $query = DB::table('content_acquisition_commercials')->where('opportunity_id', $opportunityId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function findCommercialsById(string $id): ?object
    {
        return DB::table('content_acquisition_commercials')->where('id', $id)->first();
    }

    public function insertCommercials(array $attributes): void
    {
        DB::table('content_acquisition_commercials')->insert($attributes);
    }

    public function updateCommercials(string $id, array $attributes): void
    {
        DB::table('content_acquisition_commercials')->where('id', $id)->update($attributes);
    }
}
