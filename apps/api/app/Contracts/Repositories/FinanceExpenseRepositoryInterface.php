<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface FinanceExpenseRepositoryInterface
{
    public function getApprovedClaimsSummary(): Collection;

    public function countByStatus(string $status): int;

    public function paginateClaims(array $filters): LengthAwarePaginator;

    public function findByIdempotencyKey(string $idempotencyKey): ?object;

    public function existsBySupplierInvoiceKey(string $invoiceKey): bool;

    public function insertClaim(array $attributes): void;

    public function findClaimById(string $claimId, bool $lock = false): ?object;

    public function updateClaim(string $claimId, array $attributes): void;
}
