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

    public function findDisputeById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('royalty_disputes')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateDispute(string $id, array $attributes): void
    {
        DB::table('royalty_disputes')->where('id', $id)->update($attributes);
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

    public function acquisitionOpportunityExists(string $opportunityId): bool
    {
        return DB::table('content_acquisition_opportunities')->where('id', $opportunityId)->exists();
    }

    public function signedContractExists(int $contractId): bool
    {
        return DB::table('content_rights_contracts')->where('id', $contractId)->exists();
    }

    public function findSignedContract(int $contractId): ?object
    {
        return DB::table('content_rights_contracts')->where('id', $contractId)->first();
    }

    public function insertCommercialVersion(array $attributes): void
    {
        DB::table('content_acquisition_contract_versions')->insert($attributes);
    }

    public function listCommercialVersions(string $opportunityId): Collection
    {
        return DB::table('content_acquisition_contract_versions')
            ->where('opportunity_id', $opportunityId)
            ->orderByDesc('contract_version')
            ->get();
    }

    public function updateLatestCommercialVersion(string $commercialId, int $version, array $attributes): void
    {
        DB::table('content_acquisition_contract_versions')
            ->where('commercial_id', $commercialId)
            ->where('contract_version', $version)
            ->update($attributes);
    }

    public function insertObligation(array $attributes): void
    {
        DB::table('content_acquisition_obligations')->insert($attributes);
    }

    public function listObligations(string $opportunityId): Collection
    {
        return DB::table('content_acquisition_obligations')
            ->where('opportunity_id', $opportunityId)
            ->orderBy('created_at')
            ->get();
    }

    public function findObligation(string $obligationId, string $opportunityId, bool $lock = false): ?object
    {
        $query = DB::table('content_acquisition_obligations')
            ->where('id', $obligationId)
            ->where('opportunity_id', $opportunityId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateObligation(string $obligationId, array $attributes): void
    {
        DB::table('content_acquisition_obligations')->where('id', $obligationId)->update($attributes);
    }

    public function listPartnerCommissions(string $partnerId): Collection
    {
        return DB::table('commercial_partner_commissions')
            ->where('partner_id', $partnerId)
            ->orderByDesc('created_at')
            ->get();
    }

    public function insertPartnerCommission(array $attributes): void
    {
        DB::table('commercial_partner_commissions')->insert($attributes);
    }

    public function findPartnerCommission(string $commissionId, bool $lock = false): ?object
    {
        $query = DB::table('commercial_partner_commissions')->where('id', $commissionId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updatePartnerCommission(string $commissionId, array $attributes): void
    {
        DB::table('commercial_partner_commissions')->where('id', $commissionId)->update($attributes);
    }

    public function supersedeApprovedPartnerCommissions(string $partnerId, string $exceptCommissionId, string $endDate): void
    {
        DB::table('commercial_partner_commissions')
            ->where('partner_id', $partnerId)
            ->where('id', '<>', $exceptCommissionId)
            ->where('status', 'approved')
            ->update([
                'status' => 'superseded',
                'effective_to' => $endDate,
                'updated_at' => now('UTC'),
            ]);
    }

    public function partnerStatements(string $partnerId): Collection
    {
        return DB::table('royalty_statements')
            ->where('partner_id', $partnerId)
            ->orderByDesc('period')
            ->orderByDesc('created_at')
            ->get();
    }

    public function partnerDisputes(string $partnerId): Collection
    {
        return DB::table('royalty_disputes')
            ->where('partner_id', $partnerId)
            ->orderByDesc('created_at')
            ->get();
    }
}
