<?php

namespace App\Services\Finance;

use App\Contracts\Repositories\FinanceBudgetRepositoryInterface;
use App\Contracts\Services\AdminFinanceBudgetServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminFinanceBudgetService implements AdminFinanceBudgetServiceInterface
{
    public function __construct(
        private readonly FinanceBudgetRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listBudgets(array $filters): array
    {
        $page = $this->repository->paginateVersions($filters);
        $versions = $page->items();
        $periods = collect($versions)->pluck('period')->unique()->sort()->values();
        $categories = collect($versions)->pluck('category')->unique()->values();
        $currencies = collect($versions)->pluck('currency')->unique()->values();
        $claimTotals = $this->repository->getClaimTotalsForPeriods($periods, $categories, $currencies);

        return [
            'page' => $page,
            'claim_totals' => $claimTotals,
        ];
    }

    public function createBudget(User $actor, array $data): array
    {
        $data['currency'] = strtoupper($data['currency']);
        $data['amount_minor'] = (int) $data['amount_minor'];
        $data['submission_reason'] = trim($data['submission_reason']);
        $idempotency = strtolower($data['idempotency_key']);
        $hash = hash('sha256', json_encode(array_intersect_key($data, array_flip(['period', 'category', 'currency', 'amount_minor', 'submission_reason'])), JSON_THROW_ON_ERROR));

        $existing = $this->repository->findVersionByIdempotencyKey($idempotency);
        if ($existing) {
            return $this->replayOrConflict($existing, $actor, $hash);
        }

        try {
            $version = DB::transaction(function () use ($data, $idempotency, $hash, $actor): object {
                $now = now();
                $scope = $this->repository->ensureScopeAndLock($data['period'], $data['category'], $data['currency']);
                abort_if($this->repository->hasPendingVersionForScope($scope->id), 409, 'A budget revision for this period and category is already awaiting review.');

                $revision = (int) $scope->next_revision;
                $id = (string) Str::uuid7();
                $this->repository->insertVersion([
                    'id' => $id,
                    'scope_id' => $scope->id,
                    'revision' => $revision,
                    'amount_minor' => $data['amount_minor'],
                    'status' => 'pending_approval',
                    'submission_reason' => $data['submission_reason'],
                    'idempotency_key' => $idempotency,
                    'request_hash' => $hash,
                    'submitted_by' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->repository->incrementScopeNextRevision($scope->id, $revision + 1);
                $this->audit->record($actor, 'finance.budget_revision.submitted', 'finance_budget_version', $id, null, [
                    'period' => $data['period'],
                    'category' => $data['category'],
                    'currency' => $data['currency'],
                    'amount_minor' => $data['amount_minor'],
                    'revision' => $revision,
                    'reason' => $data['submission_reason'],
                ]);

                return $this->repository->findVersionById($id);
            });
        } catch (QueryException $exception) {
            $replay = $this->repository->findVersionByIdempotencyKey($idempotency);
            if ($replay) {
                return $this->replayOrConflict($replay, $actor, $hash);
            }
            throw $exception;
        }

        return [
            'data' => ['id' => $version->id, 'revision' => (int) $version->revision, 'status' => $version->status],
            'idempotent_replay' => false,
            'status_code' => 201,
        ];
    }

    public function reviewBudget(User $actor, string $versionId, array $data): array
    {
        abort_unless(Str::isUuid($versionId), 404);

        $version = DB::transaction(function () use ($versionId, $data, $actor): object {
            $candidate = $this->repository->findVersionById($versionId);
            abort_if(! $candidate, 404);
            $scope = $this->repository->findScopeForUpdate($candidate->scope_id);
            $row = $this->repository->findVersionById($versionId, true);
            abort_unless((int) $row->submitted_by !== (int) $actor->id, 403, 'Budget revisions require an independent reviewer.');
            abort_unless($row->status === 'pending_approval', 409, 'This budget revision has already been reviewed.');
            abort_unless((int) $row->revision === (int) $scope->next_revision - 1, 409, 'A newer budget revision exists; review the latest revision instead.');

            $now = now();
            $status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            if ($status === 'approved') {
                $this->repository->supersedeApprovedVersions($scope->id);
            }
            $this->repository->updateVersion($versionId, [
                'status' => $status,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $now,
                'decision_reason' => trim($data['reason']),
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'finance.budget_revision.'.$status, 'finance_budget_version', $versionId,
                ['status' => $row->status], ['status' => $status, 'reviewed_by' => $actor->id, 'reason' => trim($data['reason'])]);

            return $this->repository->findVersionById($versionId);
        });

        return [
            'id' => $version->id,
            'revision' => (int) $version->revision,
            'status' => $version->status,
            'decision_reason' => $version->decision_reason,
        ];
    }

    private function replayOrConflict(object $existing, User $actor, string $hash): array
    {
        abort_unless((int) $existing->submitted_by === (int) $actor->id && hash_equals($existing->request_hash, $hash), 409, 'This idempotency key is already bound to another budget revision.');

        return [
            'data' => ['id' => $existing->id, 'revision' => (int) $existing->revision, 'status' => $existing->status],
            'idempotent_replay' => true,
            'status_code' => 200,
        ];
    }
}
