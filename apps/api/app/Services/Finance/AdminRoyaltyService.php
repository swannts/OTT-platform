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

        $id = (string) Str::uuid7();

        return DB::transaction(function () use ($id, $data, $actor): object {
            $partner = $this->repository->findPartnerForUpdate($data['partner_id']);
            abort_unless((bool) $partner, 422, 'The selected commercial partner no longer exists.');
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

    public function approveRule(User $actor, string $ruleId): object
    {
        return DB::transaction(function () use ($ruleId, $actor): object {
            $row = $this->repository->findRuleById($ruleId, true);
            abort_unless((bool) $row, 404);
            abort_if((int) $row->created_by === (int) $actor->getKey(), 403, 'Independent reviewer required.');
            abort_unless($row->status === 'draft', 409, 'Only draft rules can be approved.');
            $this->repository->findPartnerForUpdate($row->partner_id);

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

    public function saveAcquisitionCommercials(User $actor, string $opportunityId, array $data): object
    {
        $now = now('UTC');
        $existing = $this->repository->findCommercialsByOpportunity($opportunityId);
        if ($existing) {
            $this->repository->updateCommercials($existing->id, [
                'budget_minor' => (int) $data['budget_minor'],
                'approved_cost_minor' => (int) ($data['approved_cost_minor'] ?? $existing->approved_cost_minor),
                'currency' => strtoupper($data['currency'] ?? $existing->currency),
                'signed_contract_id' => $data['signed_contract_id'] ?? $existing->signed_contract_id,
                'licensor_document_ref' => $data['licensor_document_ref'] ?? $existing->licensor_document_ref,
                'contract_version' => (int) $existing->contract_version + 1,
                'obligations' => isset($data['obligations']) ? json_encode($data['obligations']) : $existing->obligations,
                'approval_status' => 'pending_approval',
                'submitted_by' => $actor->getKey(),
                'updated_at' => $now,
            ]);
            $id = $existing->id;
        } else {
            $id = (string) Str::uuid7();
            $this->repository->insertCommercials([
                'id' => $id,
                'opportunity_id' => $opportunityId,
                'budget_minor' => (int) $data['budget_minor'],
                'approved_cost_minor' => (int) ($data['approved_cost_minor'] ?? 0),
                'currency' => strtoupper($data['currency'] ?? 'BDT'),
                'signed_contract_id' => $data['signed_contract_id'] ?? null,
                'licensor_document_ref' => $data['licensor_document_ref'] ?? null,
                'contract_version' => 1,
                'obligations' => isset($data['obligations']) ? json_encode($data['obligations']) : null,
                'approval_status' => 'pending_approval',
                'submitted_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $this->audit->record($actor, 'licensing.acquisition.commercials_saved', 'content_acquisition_commercial', $id, null, $data);

        return $this->repository->findCommercialsById($id);
    }

    public function approveAcquisitionCommercials(User $actor, string $opportunityId): object
    {
        return DB::transaction(function () use ($opportunityId, $actor): object {
            $row = $this->repository->findCommercialsByOpportunity($opportunityId, true);
            abort_unless((bool) $row, 404);
            abort_if((int) $row->submitted_by === (int) $actor->getKey(), 403, 'Independent approver required.');
            $this->repository->updateCommercials($row->id, [
                'approval_status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'licensing.acquisition.commercials_approved', 'content_acquisition_commercial', $row->id, ['approval_status' => $row->approval_status], ['approval_status' => 'approved']);

            return $this->repository->findCommercialsById($row->id);
        }, 3);
    }
}
