<?php

namespace App\Services\Finance;

use App\Contracts\Repositories\RoyaltyRepositoryInterface;
use App\Contracts\Services\AdminRoyaltyServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminRoyaltyService implements AdminRoyaltyServiceInterface
{
    public function __construct(
        private readonly RoyaltyRepositoryInterface $repository,
        private readonly RoyaltyService $royalties,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function rules(): LengthAwarePaginator
    {
        return $this->repository->paginateRules();
    }

    public function storeRule(User $actor, array $data): object
    {
        if (in_array($data['licensing_model'], ['revenue_share', 'minimum_guarantee'], true) && ! isset($data['percentage_bps'])) {
            abort(422, 'Explicit contractual percentage_bps is required for revenue share or minimum guarantee rules.');
        }
        if (empty($data['content_type']) !== empty($data['content_id'])) {
            abort(422, 'Both content_type and content_id must be provided together when scoping a rule to content.');
        }

        $revenueSource = (string) ($data['revenue_source'] ?? 'ppv');
        if (in_array($revenueSource, ['subscription', 'advertising', 'all'], true) && empty($data['allocation_weight_bps'])) {
            abort(422, 'An explicit contractual allocation_weight_bps is required for subscription or advertising revenue allocation.');
        }

        $id = (string) Str::uuid7();

        return DB::transaction(function () use ($id, $data, $actor): object {
            $partner = $this->repository->findPartnerForUpdate($data['partner_id']);
            abort_unless((bool) $partner, 422, 'The selected commercial partner no longer exists.');
            $this->assertAllocationWeightWithinLimit(
                null,
                $revenueSource,
                isset($data['allocation_weight_bps']) ? (int) $data['allocation_weight_bps'] : null,
                (string) $data['effective_from'],
                $data['effective_to'] ?? null
            );
            $latestVersion = $this->repository->getMaxRuleVersionForPartner($data['partner_id']);

            $now = now('UTC');
            $this->repository->insertRule([
                'id' => $id,
                'partner_id' => $data['partner_id'],
                'content_type' => $data['content_type'] ?? null,
                'content_id' => $data['content_id'] ?? null,
                'rule_version' => $latestVersion + 1,
                'licensing_model' => $data['licensing_model'],
                'percentage_bps' => $data['percentage_bps'] ?? null,
                'fixed_fee_minor' => (int) ($data['fixed_fee_minor'] ?? 0),
                'minimum_guarantee_minor' => (int) ($data['minimum_guarantee_minor'] ?? 0),
                'currency' => strtoupper($data['currency'] ?? 'BDT'),
                'allocation_rule' => $data['allocation_rule'] ?? 'contract_explicit',
                'revenue_source' => $revenueSource,
                'allocation_weight_bps' => $data['allocation_weight_bps'] ?? null,
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'status' => 'draft',
                'created_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'finance.royalty.rule_created', 'royalty_rule', $id, null, $data);

            return $this->repository->findRuleById($id);
        }, 3);
    }

    private function assertAllocationWeightWithinLimit(
        ?string $excludeRuleId,
        string $revenueSource,
        ?int $weightBps,
        string $effectiveFrom,
        ?string $effectiveTo
    ): void {
        if ($weightBps === null || $weightBps <= 0 || ! in_array($revenueSource, ['subscription', 'advertising', 'all'], true)) {
            return;
        }

        $overlappingSum = (int) DB::table('royalty_rules')
            ->where('status', 'approved')
            ->when($excludeRuleId !== null, fn ($q) => $q->where('id', '<>', $excludeRuleId))
            ->where('revenue_source', $revenueSource)
            ->whereNotNull('allocation_weight_bps')
            ->when($effectiveTo !== null, fn ($q) => $q->where('effective_from', '<=', $effectiveTo))
            ->where(function ($q) use ($effectiveFrom): void {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $effectiveFrom);
            })
            ->lockForUpdate()
            ->sum('allocation_weight_bps');

        abort_if(
            ($overlappingSum + $weightBps) > 10000,
            422,
            sprintf(
                'Total [%s] allocation weight (%d bps) would exceed 10000 bps (100%%) across overlapping approved rules.',
                $revenueSource,
                $overlappingSum + $weightBps
            )
        );
    }

    public function approveRule(User $actor, string $ruleId): object
    {
        return DB::transaction(function () use ($ruleId, $actor): object {
            $row = $this->repository->findRuleById($ruleId, true);
            abort_unless((bool) $row, 404);
            abort_if((int) $row->created_by === (int) $actor->getKey(), 403, 'Independent reviewer required.');
            abort_unless($row->status === 'draft', 409, 'Only draft rules can be approved.');
            $this->repository->findPartnerForUpdate($row->partner_id);

            $this->assertAllocationWeightWithinLimit(
                $ruleId,
                (string) ($row->revenue_source ?? 'ppv'),
                $row->allocation_weight_bps !== null ? (int) $row->allocation_weight_bps : null,
                (string) $row->effective_from,
                $row->effective_to ? (string) $row->effective_to : null
            );

            $previousRules = $this->repository->findApprovedRulesForScopeForUpdate(
                $row->partner_id,
                $ruleId,
                $row->content_type,
                $row->content_id !== null ? (int) $row->content_id : null
            );

            $newEffectiveFrom = Carbon::parse((string) $row->effective_from, 'UTC');
            foreach ($previousRules as $previous) {
                $endBeforeNextRule = $newEffectiveFrom->copy()->subDay()->toDateString();
                $previousEffectiveTo = $previous->effective_to
                    ? min((string) $previous->effective_to, $endBeforeNextRule)
                    : $endBeforeNextRule;
                $this->repository->updateRule($previous->id, [
                    'status' => 'superseded',
                    'effective_to' => $previousEffectiveTo,
                    'updated_at' => now('UTC'),
                ]);
            }

            $this->repository->updateRule($ruleId, [
                'status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'finance.royalty.rule_approved', 'royalty_rule', $ruleId, ['status' => 'draft'], ['status' => 'approved']);

            return $this->repository->findRuleById($ruleId);
        }, 3);
    }

    public function statements(): LengthAwarePaginator
    {
        return $this->repository->paginateStatements();
    }

    public function generateStatement(User $actor, array $data): object
    {
        return $this->royalties->generateStatement($actor, $data['rule_id'], $data['period'], (int) ($data['deductions_minor'] ?? 0));
    }

    public function approveAndSettleStatement(User $actor, string $statementId, array $data): object
    {
        return DB::transaction(function () use ($statementId, $data, $actor): object {
            $row = $this->repository->findStatementById($statementId, true);
            abort_unless((bool) $row, 404);
            if ($data['action'] === 'approve') {
                abort_if((int) $row->generated_by === (int) $actor->getKey(), 403, 'Independent approver required.');
                abort_unless($row->status === 'pending_approval', 409, 'Statement is not pending approval.');
                $this->repository->updateStatement($statementId, [
                    'status' => 'approved',
                    'approved_by' => $actor->getKey(),
                    'approved_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);
            } else {
                abort_unless($row->status === 'approved', 409, 'Statement must be approved before settlement.');
                $this->repository->updateStatement($statementId, [
                    'status' => 'settled',
                    'settled_at' => now('UTC'),
                    'settlement_reference' => trim((string) $data['settlement_reference']),
                    'updated_at' => now('UTC'),
                ]);
            }
            $this->audit->record($actor, 'finance.royalty.statement_'.$data['action'], 'royalty_statement', $statementId, ['status' => $row->status], ['status' => $data['action']]);

            return $this->repository->findStatementById($statementId);
        }, 3);
    }

    public function addAdjustment(User $actor, string $statementId, array $data): object
    {
        return DB::transaction(function () use ($statementId, $data, $actor): object {
            $row = $this->repository->findStatementById($statementId, true);
            abort_unless((bool) $row, 404);
            abort_if($row->status === 'settled', 409, 'Settled statements are immutable.');

            $this->repository->insertAdjustment([
                'id' => (string) Str::uuid7(),
                'statement_id' => $statementId,
                'amount_minor' => (int) $data['amount_minor'],
                'currency' => $row->currency,
                'reason' => trim($data['reason']),
                'created_by' => $actor->getKey(),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $newAdj = (int) $row->adjustments_minor + (int) $data['amount_minor'];
            $newNet = max(0, (int) $row->calculated_royalty_minor + $newAdj);
            $this->repository->updateStatement($statementId, [
                'adjustments_minor' => $newAdj,
                'net_payable_minor' => $newNet,
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'finance.royalty.adjustment_added', 'royalty_statement', $statementId, null, $data);

            return $this->repository->findStatementById($statementId);
        }, 3);
    }

    public function disputes(): LengthAwarePaginator
    {
        return $this->repository->paginateDisputes();
    }

    public function storeDispute(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertDispute([
            'id' => $id,
            'partner_id' => $data['partner_id'],
            'statement_id' => $data['statement_id'] ?? null,
            'summary' => trim($data['summary']),
            'status' => 'open',
            'opened_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'finance.royalty.dispute_opened', 'royalty_dispute', $id, null, $data);

        return $this->repository->findDisputeById($id);
    }

    public function resolveDispute(User $actor, string $disputeId, array $data): object
    {
        return DB::transaction(function () use ($actor, $disputeId, $data): object {
            $dispute = $this->repository->findDisputeById($disputeId, true);
            abort_unless((bool) $dispute, 404, 'Royalty dispute not found.');
            abort_unless($dispute->status === 'open', 409, 'Only open disputes can be resolved.');
            abort_if((int) $dispute->opened_by === (int) $actor->getKey(), 403, 'Independent reviewer required to resolve a dispute.');

            $now = now('UTC');
            $this->repository->updateDispute($disputeId, [
                'status' => $data['status'],
                'resolution_note' => trim((string) $data['resolution_note']),
                'resolved_by' => $actor->getKey(),
                'resolved_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record($actor, 'finance.royalty.dispute_'.$data['status'], 'royalty_dispute', $disputeId, [
                'status' => $dispute->status,
            ], [
                'status' => $data['status'],
                'resolution_note' => trim((string) $data['resolution_note']),
            ]);

            return $this->repository->findDisputeById($disputeId);
        }, 3);
    }

    public function getAcquisitionCommercials(string $opportunityId): array
    {
        abort_unless($this->repository->acquisitionOpportunityExists($opportunityId), 404, 'Acquisition opportunity not found.');
        $commercials = $this->repository->findCommercialsByOpportunity($opportunityId);
        $signedContract = ($commercials && $commercials->signed_contract_id)
            ? $this->repository->findSignedContract((int) $commercials->signed_contract_id)
            : null;

        return [
            'commercials' => $commercials,
            'signed_contract' => $signedContract,
            'versions' => $this->repository->listCommercialVersions($opportunityId),
            'obligations' => $this->repository->listObligations($opportunityId),
        ];
    }

    public function saveAcquisitionCommercials(User $actor, string $opportunityId, array $data): object
    {
        abort_unless($this->repository->acquisitionOpportunityExists($opportunityId), 404, 'Acquisition opportunity not found.');

        return DB::transaction(function () use ($actor, $opportunityId, $data): object {
            $now = now('UTC');
            $existing = $this->repository->findCommercialsByOpportunity($opportunityId, true);

            $signedContractId = array_key_exists('signed_contract_id', $data)
                ? ($data['signed_contract_id'] !== null ? (int) $data['signed_contract_id'] : null)
                : ($existing?->signed_contract_id !== null ? (int) $existing->signed_contract_id : null);

            if ($signedContractId !== null) {
                abort_unless($this->repository->signedContractExists($signedContractId), 422, 'The referenced signed content rights contract does not exist.');
            }

            $budgetMinor = (int) $data['budget_minor'];
            $approvedCostMinor = (int) ($data['approved_cost_minor'] ?? ($existing->approved_cost_minor ?? 0));
            abort_if($budgetMinor > 0 && $approvedCostMinor > $budgetMinor, 422, 'Approved acquisition cost cannot exceed the acquisition budget.');

            $currency = strtoupper((string) ($data['currency'] ?? ($existing->currency ?? 'BDT')));
            $licensorDocRef = $data['licensor_document_ref'] ?? ($existing->licensor_document_ref ?? null);
            $obligationsJson = isset($data['obligations']) ? json_encode($data['obligations']) : ($existing->obligations ?? null);

            if ($existing) {
                $version = (int) $existing->contract_version + 1;
                $this->repository->updateCommercials($existing->id, [
                    'budget_minor' => $budgetMinor,
                    'approved_cost_minor' => $approvedCostMinor,
                    'currency' => $currency,
                    'signed_contract_id' => $signedContractId,
                    'licensor_document_ref' => $licensorDocRef,
                    'contract_version' => $version,
                    'obligations' => $obligationsJson,
                    'approval_status' => 'pending_approval',
                    'submitted_by' => $actor->getKey(),
                    'updated_at' => $now,
                ]);
                $id = $existing->id;
            } else {
                $version = 1;
                $id = (string) Str::uuid7();
                $this->repository->insertCommercials([
                    'id' => $id,
                    'opportunity_id' => $opportunityId,
                    'budget_minor' => $budgetMinor,
                    'approved_cost_minor' => $approvedCostMinor,
                    'currency' => $currency,
                    'signed_contract_id' => $signedContractId,
                    'licensor_document_ref' => $licensorDocRef,
                    'contract_version' => $version,
                    'obligations' => $obligationsJson,
                    'approval_status' => 'pending_approval',
                    'submitted_by' => $actor->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->repository->insertCommercialVersion([
                'id' => (string) Str::uuid7(),
                'commercial_id' => $id,
                'opportunity_id' => $opportunityId,
                'contract_version' => $version,
                'signed_contract_id' => $signedContractId,
                'licensor_document_ref' => $licensorDocRef,
                'budget_minor' => $budgetMinor,
                'approved_cost_minor' => $approvedCostMinor,
                'currency' => $currency,
                'obligations' => $obligationsJson,
                'approval_status' => 'pending_approval',
                'submitted_by' => $actor->getKey(),
                'created_at' => $now,
            ]);

            if (! empty($data['obligations']) && is_array($data['obligations'])) {
                foreach ($data['obligations'] as $obligation) {
                    $title = is_array($obligation) ? trim((string) ($obligation['title'] ?? '')) : trim((string) $obligation);
                    if ($title === '') {
                        continue;
                    }
                    $this->repository->insertObligation([
                        'id' => (string) Str::uuid7(),
                        'commercial_id' => $id,
                        'opportunity_id' => $opportunityId,
                        'title' => mb_substr($title, 0, 255),
                        'due_date' => is_array($obligation) && ! empty($obligation['due_date']) ? $obligation['due_date'] : null,
                        'status' => 'pending',
                        'created_by' => $actor->getKey(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            $this->audit->record($actor, 'licensing.acquisition.commercials_saved', 'content_acquisition_commercial', $id, null, $data + ['contract_version' => $version]);

            return $this->repository->findCommercialsById($id);
        }, 3);
    }

    public function approveAcquisitionCommercials(User $actor, string $opportunityId): object
    {
        return DB::transaction(function () use ($opportunityId, $actor): object {
            $row = $this->repository->findCommercialsByOpportunity($opportunityId, true);
            abort_unless((bool) $row, 404);
            abort_if((int) $row->submitted_by === (int) $actor->getKey(), 403, 'Independent approver required.');
            $now = now('UTC');
            $this->repository->updateCommercials($row->id, [
                'approval_status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => $now,
                'updated_at' => $now,
            ]);
            $this->repository->updateLatestCommercialVersion($row->id, (int) $row->contract_version, [
                'approval_status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => $now,
            ]);
            $this->audit->record($actor, 'licensing.acquisition.commercials_approved', 'content_acquisition_commercial', $row->id, ['approval_status' => $row->approval_status], ['approval_status' => 'approved']);

            return $this->repository->findCommercialsById($row->id);
        }, 3);
    }

    public function fulfillAcquisitionObligation(User $actor, string $opportunityId, string $obligationId, array $data): object
    {
        return DB::transaction(function () use ($actor, $opportunityId, $obligationId, $data): object {
            $obligation = $this->repository->findObligation($obligationId, $opportunityId, true);
            abort_unless((bool) $obligation, 404, 'Commercial obligation not found.');
            abort_unless($obligation->status === 'pending', 409, 'Only pending commercial obligations can be updated.');

            $now = now('UTC');
            $this->repository->updateObligation($obligationId, [
                'status' => $data['status'],
                'fulfilled_by' => $actor->getKey(),
                'fulfilled_at' => $now,
                'evidence_ref' => isset($data['evidence_ref']) ? trim((string) $data['evidence_ref']) : null,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'licensing.acquisition.obligation_'.$data['status'], 'content_acquisition_obligation', $obligationId, [
                'status' => $obligation->status,
            ], [
                'status' => $data['status'],
                'evidence_ref' => $data['evidence_ref'] ?? null,
            ]);

            return $this->repository->findObligation($obligationId, $opportunityId);
        }, 3);
    }

    public function listPartnerCommissions(string $partnerId): array
    {
        return [
            'data' => $this->repository->listPartnerCommissions($partnerId),
        ];
    }

    public function storePartnerCommission(User $actor, string $partnerId, array $data): object
    {
        if ($data['commission_type'] === 'percentage_bps' && ! isset($data['rate_bps'])) {
            abort(422, 'Explicit rate_bps is required for percentage-based partner commissions.');
        }

        return DB::transaction(function () use ($actor, $partnerId, $data): object {
            $partner = $this->repository->findPartnerForUpdate($partnerId);
            abort_unless((bool) $partner, 404, 'Commercial partner not found.');

            $id = (string) Str::uuid7();
            $now = now('UTC');
            $this->repository->insertPartnerCommission([
                'id' => $id,
                'partner_id' => $partnerId,
                'commission_type' => $data['commission_type'],
                'rate_bps' => $data['rate_bps'] ?? null,
                'fixed_minor' => (int) ($data['fixed_minor'] ?? 0),
                'currency' => strtoupper((string) ($data['currency'] ?? 'BDT')),
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'status' => 'draft',
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'finance.partner.commission_created', 'commercial_partner_commission', $id, null, $data + ['partner_id' => $partnerId]);

            return $this->repository->findPartnerCommission($id);
        }, 3);
    }

    public function approvePartnerCommission(User $actor, string $commissionId): object
    {
        return DB::transaction(function () use ($actor, $commissionId): object {
            $commission = $this->repository->findPartnerCommission($commissionId, true);
            abort_unless((bool) $commission, 404, 'Partner commission not found.');
            abort_if((int) $commission->created_by === (int) $actor->getKey(), 403, 'Independent approver required.');
            abort_unless($commission->status === 'draft', 409, 'Only draft partner commissions can be approved.');

            $endBefore = Carbon::parse((string) $commission->effective_from, 'UTC')->subDay()->toDateString();
            $this->repository->supersedeApprovedPartnerCommissions($commission->partner_id, $commissionId, $endBefore);

            $now = now('UTC');
            $this->repository->updatePartnerCommission($commissionId, [
                'status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'finance.partner.commission_approved', 'commercial_partner_commission', $commissionId, ['status' => 'draft'], ['status' => 'approved']);

            return $this->repository->findPartnerCommission($commissionId);
        }, 3);
    }

    public function partnerFinancialSummary(string $partnerId): array
    {
        $partner = $this->repository->findPartnerForUpdate($partnerId);
        abort_unless((bool) $partner, 404, 'Commercial partner not found.');

        $statements = $this->repository->partnerStatements($partnerId);
        $commissions = $this->repository->listPartnerCommissions($partnerId);
        $disputes = $this->repository->partnerDisputes($partnerId);

        $totalsByCurrency = [];
        foreach ($statements as $statement) {
            $currency = (string) ($statement->currency ?? 'BDT');
            if (! isset($totalsByCurrency[$currency])) {
                $totalsByCurrency[$currency] = [
                    'currency' => $currency,
                    'pending_approval_minor' => 0,
                    'approved_minor' => 0,
                    'settled_minor' => 0,
                ];
            }
            $amount = (int) $statement->net_payable_minor;
            if ($statement->status === 'settled') {
                $totalsByCurrency[$currency]['settled_minor'] += $amount;
            } elseif ($statement->status === 'approved') {
                $totalsByCurrency[$currency]['approved_minor'] += $amount;
            } elseif ($statement->status === 'pending_approval') {
                $totalsByCurrency[$currency]['pending_approval_minor'] += $amount;
            }
        }

        return [
            'partner' => $partner,
            'totals_by_currency' => array_values($totalsByCurrency),
            'statements' => $statements,
            'commissions' => $commissions,
            'disputes' => $disputes,
        ];
    }
}
