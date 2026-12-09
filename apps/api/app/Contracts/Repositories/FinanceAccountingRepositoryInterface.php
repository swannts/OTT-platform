<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface FinanceAccountingRepositoryInterface
{
    public function getOverviewData(string $period): array;

    public function findPeriodByCode(string $period, bool $lock = false): ?object;

    public function insertPeriod(array $attributes): void;

    public function updatePeriod(string $id, array $attributes): void;

    public function listTaxRules(): Collection;

    public function findTaxRuleByCode(string $code): ?object;

    public function findTaxRuleById(string $id): ?object;

    public function insertTaxRule(array $attributes): void;

    public function updateTaxRule(string $id, array $attributes): void;

    public function paginateSettlements(int $perPage): LengthAwarePaginator;

    public function paginateGlEntries(?string $period, ?string $accountCode, int $perPage = 50): LengthAwarePaginator;

    public function paginateDocuments(?string $docType, ?string $status, int $perPage = 25): LengthAwarePaginator;

    public function findDocumentByIdempotencyKey(string $idempotencyKey): ?object;

    public function findDocumentById(string $id, bool $lock = false): ?object;

    public function insertDocument(array $attributes): void;

    public function updateDocument(string $id, array $attributes): void;

    public function findExpenseClaimById(string $id, bool $lock = false): ?object;

    public function updateExpenseClaim(string $id, array $attributes): void;

    public function settlementBatchExists(string $batchId): bool;

    public function paginateAdjustments(?string $status, int $perPage = 25): LengthAwarePaginator;

    public function insertAdjustment(array $attributes): void;

    public function findAdjustmentById(string $id, bool $lock = false): ?object;

    public function updateAdjustment(string $id, array $attributes): void;

    public function listPolicies(): Collection;

    public function findPolicyByKey(string $key): ?object;

    public function upsertPolicy(string $key, array $value, ?string $description, int $actorId): object;

    public function reconciliationReportData(string $period): array;

    public function glEntriesForExport(?string $period, ?string $accountCode): Collection;
}
