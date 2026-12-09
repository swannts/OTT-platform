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

    public function findDisputeById(string $id): ?object;

    public function findCommercialsByOpportunity(string $opportunityId, bool $lock = false): ?object;

    public function findCommercialsById(string $id): ?object;

    public function insertCommercials(array $attributes): void;

    public function updateCommercials(string $id, array $attributes): void;
}
