<?php

namespace App\Services\Content;

use App\Contracts\Repositories\ContentAcquisitionRepositoryInterface;
use App\Contracts\Services\AdminContentAcquisitionServiceInterface;
use App\Contracts\Services\AdminTaskServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AdminContentAcquisitionService implements AdminContentAcquisitionServiceInterface
{
    public function __construct(
        private readonly ContentAcquisitionRepositoryInterface $repository,
        private readonly AdminTaskServiceInterface $tasks,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listLicensors(array $filters): LengthAwarePaginator
    {
        return $this->repository->paginateLicensors($filters);
    }

    public function createLicensor(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();

        DB::transaction(function () use ($id, $data, $actor): void {
            $this->repository->insertLicensor($data + [
                'id' => $id,
                'status' => 'active',
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor, 'content_acquisition.licensor.created', 'content_acquisition_licensor', $id, null, $data + ['status' => 'active']);
        }, 3);

        return $this->repository->findLicensorById($id);
    }

    public function updateLicensor(User $actor, string $licensorId, array $data): object
    {
        return DB::transaction(function () use ($actor, $licensorId, $data): object {
            $before = $this->repository->findLicensorById($licensorId, true);
            abort_if(! $before, 404);
            $statusReason = trim((string) ($data['status_reason'] ?? ''));
            unset($data['status_reason']);
            if ($before->status !== $data['status'] && mb_strlen($statusReason) < 8) {
                throw ValidationException::withMessages(['status_reason' => ['Provide a reason of at least 8 characters when changing licensor status.']]);
            }
            $this->repository->updateLicensor($licensorId, $data + [
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);
            $after = $this->repository->findLicensorById($licensorId);
            $afterValues = (array) $after;
            if ($before->status !== $after->status) {
                $afterValues['status_reason'] = $statusReason;
            }
            $this->audit->record($actor, 'content_acquisition.licensor.updated', 'content_acquisition_licensor', $licensorId, (array) $before, $afterValues);

            return $after;
        }, 3);
    }

    public function listOpportunities(array $filters): LengthAwarePaginator
    {
        return $this->repository->paginateOpportunities($filters);
    }

    public function createOpportunity(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();

        DB::transaction(function () use ($id, $data, $actor): void {
            $licensor = $this->repository->findLicensorById($data['licensor_id'], true);
            abort_if(! $licensor || $licensor->status !== 'active', 422, 'Choose an active licensor.');
            $this->repository->insertOpportunity($this->opportunityInsert($data) + [
                'id' => $id,
                'stage' => 'draft',
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor, 'content_acquisition.opportunity.created', 'content_acquisition_opportunity', $id, null, $data + ['stage' => 'draft']);
        }, 3);

        $row = $this->repository->findOpportunityWithLicensor($id);
        abort_if(! $row, 404);

        return $row;
    }

    public function updateOpportunity(User $actor, string $opportunityId, array $data): object
    {
        $id = DB::transaction(function () use ($actor, $opportunityId, $data): string {
            $before = $this->repository->findOpportunityById($opportunityId, true);
            abort_if(! $before, 404);
            abort_unless(in_array($before->stage, ['draft', 'rejected'], true), 409, 'Only draft or rejected opportunities can be edited.');
            $licensor = $this->repository->findLicensorById($data['licensor_id'], true);
            abort_if(! $licensor || $licensor->status !== 'active', 422, 'Choose an active licensor.');
            $this->repository->updateOpportunity($opportunityId, $this->opportunityInsert($data) + [
                'stage' => 'draft',
                'decision_reason' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
                'submitted_by' => null,
                'submitted_at' => null,
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor, 'content_acquisition.opportunity.updated', 'content_acquisition_opportunity', $opportunityId, (array) $before, $data + ['stage' => 'draft']);

            return $opportunityId;
        }, 3);

        $row = $this->repository->findOpportunityWithLicensor($id);
        abort_if(! $row, 404);

        return $row;
    }

    public function submitOpportunity(User $actor, string $opportunityId): object
    {
        return DB::transaction(function () use ($actor, $opportunityId): object {
            $row = $this->repository->findOpportunityById($opportunityId, true);
            abort_if(! $row, 404);
            abort_unless($row->stage === 'draft', 409, 'Only a draft acquisition opportunity can be submitted.');
            $this->repository->updateOpportunity($opportunityId, [
                'stage' => 'in_review',
                'submitted_by' => $actor->getKey(),
                'submitted_at' => now(),
                'decision_reason' => null,
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);
            $after = $this->repository->findOpportunityById($opportunityId);
            $this->audit->record($actor, 'content_acquisition.opportunity.submitted', 'content_acquisition_opportunity', $opportunityId, ['stage' => $row->stage], ['stage' => $after->stage]);

            return $after;
        }, 3);
    }

    public function decideOpportunity(User $actor, string $opportunityId, array $data): object
    {
        return DB::transaction(function () use ($actor, $opportunityId, $data): object {
            $before = $this->repository->findOpportunityById($opportunityId, true);
            abort_if(! $before, 404);
            abort_unless($before->stage === 'in_review', 409, 'Only submitted opportunities can be decided.');
            abort_if((string) $before->submitted_by === (string) $actor->getKey(), 403, 'A staff member cannot approve their own acquisition submission.');
            if ($data['decision'] === 'approved_to_negotiate') {
                $licensor = $this->repository->findLicensorById($before->licensor_id, true);
                abort_unless($licensor && $licensor->status === 'active', 409, 'An inactive licensor cannot be approved for negotiation.');
            }
            $this->repository->updateOpportunity($opportunityId, [
                'stage' => $data['decision'],
                'decision_reason' => trim($data['reason']),
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);
            $after = $this->repository->findOpportunityById($opportunityId);
            $this->audit->record(
                $actor,
                'content_acquisition.opportunity.'.$data['decision'],
                'content_acquisition_opportunity',
                $opportunityId,
                ['stage' => $before->stage],
                ['stage' => $after->stage, 'reason' => $after->decision_reason]
            );

            return $after;
        }, 3);
    }

    public function negotiationHistory(User $actor, string $opportunityId): array
    {
        $this->assertNegotiationAllowed($opportunityId);
        $actorId = $actor->getKey();
        $canViewAllTasks = ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN);

        $entries = $this->repository->getNegotiationHistory($opportunityId)
            ->map(function (object $entry) use ($actorId, $canViewAllTasks): array {
                $canViewTask = $canViewAllTasks || (int) $entry->task_creator_id === (int) $actorId || (int) $entry->task_assignee_id === (int) $actorId;
                $payload = (array) $entry;
                unset($payload['task_creator_id'], $payload['task_assignee_id']);
                if (! $canViewTask) {
                    $payload['follow_up_task_id'] = null;
                }

                return $payload;
            })->values();

        return [
            'entries' => $entries,
            'idempotency_key' => (string) Str::uuid7(),
        ];
    }

    public function recordNegotiation(User $actor, string $opportunityId, array $data): array
    {
        $id = (string) Str::uuid7();
        $idempotencyKey = strtolower($data['idempotency_key']);
        $requestHash = hash('sha256', json_encode([
            'contact_method' => $data['contact_method'],
            'summary' => trim($data['summary']),
            'follow_up' => trim((string) ($data['follow_up'] ?? '')),
            'create_follow_up_task' => (bool) ($data['create_follow_up_task'] ?? false),
        ], JSON_THROW_ON_ERROR));

        [$entry, $created] = DB::transaction(function () use ($actor, $opportunityId, $data, $id, $idempotencyKey, $requestHash): array {
            $opportunityRow = $this->assertNegotiationAllowed($opportunityId, true);
            $existing = $this->repository->findNegotiationByIdempotencyKey($opportunityId, $idempotencyKey);
            if ($existing) {
                abort_unless(is_string($existing->request_hash) && hash_equals($existing->request_hash, $requestHash), 409, 'This idempotency key was already used for a different negotiation update.');
                unset($existing->idempotency_key, $existing->request_hash);

                return [$existing, false];
            }

            $taskId = null;
            if ($data['create_follow_up_task'] ?? false) {
                $task = $this->tasks->create($actor, [
                    'title' => 'Acquisition follow-up: '.mb_substr($opportunityRow->content_title, 0, 130),
                    'description' => "Acquisition opportunity {$opportunityId}\n\n".trim($data['follow_up']),
                    'priority' => 'normal',
                    'assigned_to' => $actor->getKey(),
                ], $this->audit);
                $taskId = $task['id'];
            }

            $timestamp = now('UTC');
            $this->repository->insertNegotiationLog([
                'id' => $id,
                'opportunity_id' => $opportunityId,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'contact_method' => $data['contact_method'],
                'summary' => trim($data['summary']),
                'follow_up' => isset($data['follow_up']) ? trim($data['follow_up']) : null,
                'follow_up_task_id' => $taskId,
                'recorded_by' => $actor->getKey(),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $this->audit->record($actor, 'content_acquisition.negotiation.recorded', 'content_acquisition_opportunity', $opportunityId, null, [
                'negotiation_log_id' => $id,
                'contact_method' => $data['contact_method'],
            ]);

            return [$this->repository->findNegotiationLogById($id), true];
        }, 3);

        return ['entry' => $entry, 'created' => $created];
    }

    private function assertNegotiationAllowed(string $opportunityId, bool $lock = false): object
    {
        $row = $this->repository->findOpportunityById($opportunityId, $lock);
        abort_if(! $row, 404);
        abort_unless($row->stage === 'approved_to_negotiate', 409, 'Negotiation history is available only after independent approval to negotiate.');

        return $row;
    }

    private function opportunityInsert(array $data): array
    {
        $data['territory_codes'] = isset($data['territory_codes']) ? json_encode(array_values($data['territory_codes']), JSON_THROW_ON_ERROR) : null;
        $data['content_title_bn'] ??= null;
        $data['synopsis'] ??= null;
        $data['original_language'] ??= null;
        $data['proposed_rights_start_date'] ??= null;
        $data['proposed_rights_end_date'] ??= null;

        return $data;
    }
}
