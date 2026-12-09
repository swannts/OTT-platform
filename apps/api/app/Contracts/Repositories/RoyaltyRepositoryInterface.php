<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface RoyaltyRepositoryInterface
{
    public function paginateRules(int $perPage = 25): LengthAwarePaginator;

    public function findPartnerForUpdate(string $partnerId): ?object;

    public function getMaxRuleVersionForPartner(string $partnerId): int;

    public function insertRule(array $attributes): void;

    public function findRuleById(string $ruleId, bool $lock = false): ?object;

    public function findApprovedRulesForScopeForUpdate(string $partnerId, string $exceptRuleId, ?string $contentType, ?int $contentId): Collection;

    public function updateRule(string $ruleId, array $attributes): void;

    public function paginateStatements(int $perPage = 25): LengthAwarePaginator;

    public function findStatementById(string $statementId, bool $lock = false): ?object;

    public function updateStatement(string $statementId, array $attributes): void;

    public function insertAdjustment(array $attributes): void;

    public function paginateDisputes(int $perPage = 25): LengthAwarePaginator;

    public function insertDispute(array $attributes): void;

    public function findDisputeById(string $id, bool $lock = false): ?object;

    public function updateDispute(string $id, array $attributes): void;

    public function findCommercialsByOpportunity(string $opportunityId, bool $lock = false): ?object;

    public function findCommercialsById(string $id): ?object;

    public function insertCommercials(array $attributes): void;

    public function updateCommercials(string $id, array $attributes): void;

    public function acquisitionOpportunityExists(string $opportunityId): bool;

    public function signedContractExists(int $contractId): bool;

    public function findSignedContract(int $contractId): ?object;

    public function insertCommercialVersion(array $attributes): void;

    public function listCommercialVersions(string $opportunityId): Collection;

    public function updateLatestCommercialVersion(string $commercialId, int $version, array $attributes): void;

    public function insertObligation(array $attributes): void;

    public function listObligations(string $opportunityId): Collection;

    public function findObligation(string $obligationId, string $opportunityId, bool $lock = false): ?object;

    public function updateObligation(string $obligationId, array $attributes): void;

    public function listPartnerCommissions(string $partnerId): Collection;

    public function insertPartnerCommission(array $attributes): void;

    public function findPartnerCommission(string $commissionId, bool $lock = false): ?object;

    public function updatePartnerCommission(string $commissionId, array $attributes): void;

    public function supersedeApprovedPartnerCommissions(string $partnerId, string $exceptCommissionId, string $endDate): void;

    public function partnerStatements(string $partnerId): Collection;

    public function partnerDisputes(string $partnerId): Collection;
}
