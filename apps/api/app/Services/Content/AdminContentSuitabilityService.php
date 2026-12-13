<?php

namespace App\Services\Content;

use App\Contracts\Repositories\ContentSuitabilityRepositoryInterface;
use App\Contracts\Services\AdminContentSuitabilityServiceInterface;
use App\Models\ContentSuitabilityCriterion;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminContentSuitabilityService implements AdminContentSuitabilityServiceInterface
{
    public function __construct(
        private readonly ContentSuitabilityRepositoryInterface $repository,
        private readonly ContentSuitabilityService $suitability,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listCriteria(User $actor, bool $includeDisabled): Collection
    {
        $canManage = ExplicitPermission::allows($actor, Permissions::CONTENT_SUITABILITY_MANAGE);

        return $this->repository->listCriteria($canManage && $includeDisabled);
    }

    public function createCriterion(User $actor, array $data): ContentSuitabilityCriterion
    {
        return DB::transaction(function () use ($data, $actor): ContentSuitabilityCriterion {
            $this->repository->lockEnabledCriteria();
            $criterion = $this->repository->createCriterion([
                'id' => (string) Str::uuid7(),
                'code' => $data['code'],
                'label' => $data['label'],
                'label_bn' => $data['label_bn'] ?? null,
                'guidance' => $data['guidance'] ?? null,
                'enabled' => $data['enabled'] ?? true,
                'sort_order' => $data['sort_order'] ?? 0,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);

            $this->audit->record(
                $actor,
                'content.suitability_criterion.created',
                'content_suitability_criterion',
                $criterion->id,
                null,
                $this->criterionPayload($criterion) + ['reason' => $data['reason']]
            );

            return $criterion;
        }, 3);
    }

    public function updateCriterion(User $actor, string $criterionId, array $data): ContentSuitabilityCriterion
    {
        return DB::transaction(function () use ($criterionId, $data, $actor): ContentSuitabilityCriterion {
            $this->repository->lockEnabledCriteria();
            $row = $this->repository->findCriterionForUpdate($criterionId);
            $before = $this->criterionPayload($row);
            $changes = collect($data)->except('reason')->all();
            $willBeEnabled = filter_var($changes['enabled'] ?? $row->enabled, FILTER_VALIDATE_BOOLEAN);

            if (! $willBeEnabled && $row->enabled) {
                abort_if($this->repository->countEnabledCriteria() <= 1, 409, 'At least one active suitability criterion must remain.');
            }

            $row->fill($changes + ['updated_by' => $actor->getKey()])->save();
            $this->audit->record(
                $actor,
                'content.suitability_criterion.updated',
                'content_suitability_criterion',
                $row->id,
                $before,
                $this->criterionPayload($row) + ['reason' => $data['reason']]
            );

            return $row;
        }, 3);
    }

    public function getAssessment(int $submissionId): array
    {
        $record = $this->repository->findSubmission($submissionId);
        $criteria = $this->suitability->activeCriteria();

        return [
            'criteria' => $criteria,
            'criteria_hash' => $this->suitability->criteriaHash($criteria),
            'assessment' => $record->suitability_assessment,
        ];
    }

    public function saveAssessment(User $actor, int $submissionId, array $data): array
    {
        return DB::transaction(function () use ($actor, $submissionId, $data): array {
            $record = $this->repository->findSubmissionForUpdate($submissionId);
            abort_if($record->status !== 'in_review', 409, 'Only pending submissions can be assessed.');
            abort_if(
                (string) $record->submitted_by === (string) $actor->getKey()
                    && ! ExplicitPermission::isSuperAdmin($actor),
                403,
                'Reviewers cannot assess their own submission.'
            );

            $criteria = $this->suitability->activeCriteria(true);
            $hash = $this->suitability->criteriaHash($criteria);
            abort_unless(hash_equals($hash, $data['criteria_hash']), 409, 'Suitability criteria changed; reload the checklist before saving.');

            $answers = collect($data['answers']);
            $ids = $answers->pluck('criterion_id')->map(fn ($id): string => (string) $id);
            abort_unless($ids->unique()->count() === $ids->count(), 422, 'Each suitability criterion must be assessed exactly once.');

            $expectedIds = $criteria->map(fn ($criterion): string => (string) $criterion->id)->sort()->values()->all();
            $providedIds = $ids->sort()->values()->all();
            abort_unless($expectedIds === $providedIds, 422, 'Assess every active suitability criterion exactly once.');

            $assessment = [
                'criteria_hash' => $hash,
                'assessed_by' => (string) $actor->getKey(),
                'assessed_at' => now('UTC')->toIso8601String(),
                'notes' => $data['notes'] ?? null,
                'answers' => $criteria->map(function (ContentSuitabilityCriterion $criterion) use ($answers): array {
                    $answer = $answers->first(fn (array $item): bool => (string) $item['criterion_id'] === (string) $criterion->id);

                    return [
                        'criterion_id' => (string) $criterion->id,
                        'code' => $criterion->code,
                        'label' => $criterion->label,
                        'label_bn' => $criterion->label_bn,
                        'level' => $answer['level'],
                        'notes' => $answer['notes'] ?? null,
                    ];
                })->values()->all(),
            ];

            $before = $record->suitability_assessment;
            $record->forceFill(['suitability_assessment' => $assessment])->save();
            $this->audit->record(
                $actor,
                'content.suitability_assessed',
                'content_review_submission',
                $record->id,
                ['criteria_hash' => $before['criteria_hash'] ?? null],
                ['criteria_hash' => $hash, 'answer_count' => count($assessment['answers']), 'notes' => $assessment['notes']]
            );

            return $assessment;
        }, 3);
    }

    private function criterionPayload(ContentSuitabilityCriterion $criterion): array
    {
        return [
            'id' => (string) $criterion->id,
            'code' => $criterion->code,
            'label' => $criterion->label,
            'label_bn' => $criterion->label_bn,
            'guidance' => $criterion->guidance,
            'enabled' => (bool) $criterion->enabled,
            'sort_order' => (int) $criterion->sort_order,
        ];
    }
}
