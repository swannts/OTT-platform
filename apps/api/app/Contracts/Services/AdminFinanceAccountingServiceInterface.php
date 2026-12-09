<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AdminFinanceAccountingServiceInterface
{
    public function overview(?string $period): array;

    public function transitionPeriod(User $actor, array $data): object;

    public function taxRules(): Collection;

    public function saveTaxRule(User $actor, array $data): object;

    public function settlements(int $perPage): LengthAwarePaginator;

    public function importSettlement(User $actor, array $data): object;

    public function postSettlement(User $actor, string $batchId): object;

    public function glEntries(?string $period, ?string $accountCode): LengthAwarePaginator;

    public function postGlJournal(User $actor, array $data): void;

    public function documents(?string $docType, ?string $status): LengthAwarePaginator;

    public function storeDocument(User $actor, array $data): object;

    public function reviewDocument(User $actor, string $docId, array $data): object;

    public function settleDocument(User $actor, string $docId, int $amountMinor): object;

    public function markExpensePaid(User $actor, string $claimId, string $paymentReference): object;
}
