<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AdminContentReviewSubmission;
use App\Models\ContentSuitabilityCriterion;
use App\Services\Content\ContentSuitabilityService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AdminContentSuitabilityController extends Controller
{
    public function criteria(Request $request): JsonResponse
    {
        $canManage = ExplicitPermission::allows($request->user(), 'content.suitability.manage');
        abort_unless($canManage || ExplicitPermission::allows($request->user(), 'content.suitability.review'), 403);

        $query = ContentSuitabilityCriterion::query()->orderBy('sort_order')->orderBy('id');
        if (! $canManage || ! $request->boolean('include_disabled')) {
            $query->where('enabled', true);
        }

        return response()->json(['data' => $query->get()->map(fn (ContentSuitabilityCriterion $criterion): array => $this->criterionPayload($criterion))->values()]);
    }

    public function storeCriterion(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.suitability.manage'), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,63}$/', 'unique:content_suitability_criteria,code'],
            'label' => ['required', 'string', 'max:160'],
            'label_bn' => ['nullable', 'string', 'max:160'],
            'guidance' => ['nullable', 'string', 'max:2000'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);

        $criterion = DB::transaction(function () use ($data, $request, $audit): ContentSuitabilityCriterion {
            ContentSuitabilityCriterion::query()->where('enabled', true)->lockForUpdate()->get(['id']);
            $criterion = ContentSuitabilityCriterion::query()->forceCreate([
                'id' => (string) Str::uuid7(), 'code' => $data['code'], 'label' => $data['label'],
                'label_bn' => $data['label_bn'] ?? null, 'guidance' => $data['guidance'] ?? null,
                'enabled' => $data['enabled'] ?? true, 'sort_order' => $data['sort_order'] ?? 0,
                'created_by' => $request->user()->getKey(), 'updated_by' => $request->user()->getKey(),
            ]);
            $audit->record($request->user(), 'content.suitability_criterion.created', 'content_suitability_criterion', $criterion->id, null, $this->criterionPayload($criterion) + ['reason' => $data['reason']]);
            return $criterion;
        }, 3);

        return response()->json(['data' => $this->criterionPayload($criterion)], 201);
    }

    public function updateCriterion(Request $request, string $criterion, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.suitability.manage'), 403);
        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:160'],
            'label_bn' => ['sometimes', 'nullable', 'string', 'max:160'],
            'guidance' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        abort_if(count(array_diff(array_keys($data), ['reason'])) === 0, 422, 'Provide at least one criterion change.');

        $criterionModel = DB::transaction(function () use ($criterion, $data, $request, $audit): ContentSuitabilityCriterion {
            ContentSuitabilityCriterion::query()->where('enabled', true)->lockForUpdate()->get(['id']);
            $row = ContentSuitabilityCriterion::query()->lockForUpdate()->findOrFail($criterion);
            $before = $this->criterionPayload($row);
            $changes = collect($data)->except('reason')->all();
            $willBeEnabled = filter_var($changes['enabled'] ?? $row->enabled, FILTER_VALIDATE_BOOLEAN);
            if (! $willBeEnabled && $row->enabled) {
                abort_if(ContentSuitabilityCriterion::query()->where('enabled', true)->count() <= 1, 409, 'At least one active suitability criterion must remain.');
            }
            $row->fill($changes + ['updated_by' => $request->user()->getKey()])->save();
            $audit->record($request->user(), 'content.suitability_criterion.updated', 'content_suitability_criterion', $row->id, $before, $this->criterionPayload($row) + ['reason' => $data['reason']]);
            return $row;
        }, 3);

        return response()->json(['data' => $this->criterionPayload($criterionModel)]);
    }

    public function showAssessment(Request $request, int $submission, ContentSuitabilityService $suitability): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.suitability.review'), 403);
        $record = AdminContentReviewSubmission::query()->findOrFail($submission);
        $criteria = $suitability->activeCriteria();
        return response()->json(['data' => [
            'criteria' => $criteria->map(fn (ContentSuitabilityCriterion $criterion): array => $this->criterionPayload($criterion))->values(),
            'criteria_hash' => $suitability->criteriaHash($criteria),
            'assessment' => $record->suitability_assessment,
        ]]);
    }

    public function saveAssessment(Request $request, int $submission, ContentSuitabilityService $suitability, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.suitability.review'), 403);
        $data = $request->validate([
            'criteria_hash' => ['required', 'string', 'size:64'],
            'answers' => ['required', 'array', 'min:1'],
            'answers.*.criterion_id' => ['required', 'uuid'],
            'answers.*.level' => ['required', Rule::in(ContentSuitabilityService::LEVELS)],
            'answers.*.notes' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $assessment = DB::transaction(function () use ($request, $submission, $data, $suitability, $audit): array {
            $record = AdminContentReviewSubmission::query()->lockForUpdate()->findOrFail($submission);
            abort_if($record->status !== 'in_review', 409, 'Only pending submissions can be assessed.');
            abort_if((string) $record->submitted_by === (string) $request->user()->getKey(), 403, 'Reviewers cannot assess their own submission.');
            $criteria = $suitability->activeCriteria(true);
            $hash = $suitability->criteriaHash($criteria);
            abort_unless(hash_equals($hash, $data['criteria_hash']), 409, 'Suitability criteria changed; reload the checklist before saving.');
            $answers = collect($data['answers']);
            $ids = $answers->pluck('criterion_id')->map(fn ($id): string => (string) $id);
            abort_unless($ids->unique()->count() === $ids->count(), 422, 'Each suitability criterion must be assessed exactly once.');
            $expectedIds = $criteria->map(fn ($criterion): string => (string) $criterion->id)->sort()->values()->all();
            $providedIds = $ids->sort()->values()->all();
            abort_unless($expectedIds === $providedIds, 422, 'Assess every active suitability criterion exactly once.');

            $assessment = [
                'criteria_hash' => $hash,
                'assessed_by' => (string) $request->user()->getKey(),
                'assessed_at' => now('UTC')->toIso8601String(),
                'notes' => $data['notes'] ?? null,
                'answers' => $criteria->map(function (ContentSuitabilityCriterion $criterion) use ($answers): array {
                    $answer = $answers->first(fn (array $item): bool => (string) $item['criterion_id'] === (string) $criterion->id);
                    return [
                        'criterion_id' => (string) $criterion->id, 'code' => $criterion->code,
                        'label' => $criterion->label, 'label_bn' => $criterion->label_bn,
                        'level' => $answer['level'], 'notes' => $answer['notes'] ?? null,
                    ];
                })->values()->all(),
            ];
            $before = $record->suitability_assessment;
            $record->forceFill(['suitability_assessment' => $assessment])->save();
            $audit->record($request->user(), 'content.suitability_assessed', 'content_review_submission', $record->id, ['criteria_hash' => $before['criteria_hash'] ?? null], ['criteria_hash' => $hash, 'answer_count' => count($assessment['answers']), 'notes' => $assessment['notes']]);
            return $assessment;
        }, 3);

        return response()->json(['data' => $assessment]);
    }

    private function criterionPayload(ContentSuitabilityCriterion $criterion): array
    {
        return [
            'id' => (string) $criterion->id, 'code' => $criterion->code, 'label' => $criterion->label,
            'label_bn' => $criterion->label_bn, 'guidance' => $criterion->guidance,
            'enabled' => (bool) $criterion->enabled, 'sort_order' => (int) $criterion->sort_order,
        ];
    }
}
