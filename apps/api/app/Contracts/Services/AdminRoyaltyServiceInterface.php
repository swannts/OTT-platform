<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminRoyaltyServiceInterface
{
    public function rules(): LengthAwarePaginator;

    public function storeRule(User $actor, array $data): object;

    public function approveRule(User $actor, string $ruleId): object;

    public function statements(): LengthAwarePaginator;

    public function generateStatement(User $actor, array $data): object;

    public function approveAndSettleStatement(User $actor, string $statementId, array $data): object;

    public function addAdjustment(User $actor, string $statementId, array $data): object;

    public function disputes(): LengthAwarePaginator;

    public function storeDispute(User $actor, array $data): object;

    public function resolveDispute(User $actor, string $disputeId, array $data): object;

    public function getAcquisitionCommercials(string $opportunityId): array;

    public function saveAcquisitionCommercials(User $actor, string $opportunityId, array $data): object;

    public function approveAcquisitionCommercials(User $actor, string $opportunityId): object;

    public function fulfillAcquisitionObligation(User $actor, string $opportunityId, string $obligationId, array $data): object;

    public function listPartnerCommissions(string $partnerId): array;

    public function storePartnerCommission(User $actor, string $partnerId, array $data): object;

    public function approvePartnerCommission(User $actor, string $commissionId): object;

    public function partnerFinancialSummary(string $partnerId): array;
}
