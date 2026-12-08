<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\AdminContentReviewSubmission;
use App\Services\Content\AdminContentPublicationService;
use App\Services\Content\ContentDuplicateDetectionService;
use App\Services\Content\ContentPublicationReadinessService;
use App\Services\Content\ContentSuitabilityService;
use App\Support\Content\AdminContentSnapshot;
use App\Support\Content\PublishedContentRevisionData;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

class AdminContentWorkflowController extends Controller
{
    public function searchPublishedContent(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.submit'), 403);
        abort_unless(ExplicitPermission::allows($request->user(), 'content.update'), 403);
        $filters = $request->validate([
            'content_type' => ['required', 'in:entertainment,video,episode'],
            'search' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        $contentType = $filters['content_type'];
        $model = $this->contentModel($contentType);
        $search = trim($filters['search']);
        $columns = ['id', 'name', 'name_bn', 'release_date', 'poster_url'];
        if ($contentType !== 'episode') {
            $columns[] = 'type';
        }
        $items = $model::query()
            ->where('status', true)
            ->when($contentType === 'video', fn ($query) => $query->where('type', 'video'))
            ->where(function ($query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('name_bn', 'like', '%'.$search.'%')
                    ->orWhere('id', $search);
            })
            ->orderBy('name')
            ->limit(20)
            ->get($columns);

        return response()->json(['data' => $items->map(fn (Model $item): array => [
            'id' => (string) $item->getKey(),
            'name' => $item->getAttribute('name'),
            'name_bn' => $item->getAttribute('name_bn'),
            'type' => $contentType === 'video' ? 'video' : ($contentType === 'episode' ? 'episode' : $item->getAttribute('type')),
            'release_date' => $item->release_date?->toDateString(),
            'poster_url' => $item->getAttribute('poster_url'),
        ])->values()]);
    }

    public function queue(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:in_review,approved'],
            'content_type' => ['sometimes', 'in:entertainment,video,episode'],
        ]);
        $status = $filters['status'] ?? 'in_review';
        $contentType = $filters['content_type'] ?? 'entertainment';
        $mayViewQueue = $status === 'approved'
            ? ExplicitPermission::allows($request->user(), 'content.publish') || ExplicitPermission::allows($request->user(), 'content.reject')
            : ExplicitPermission::allows($request->user(), 'content.review');
        abort_unless($mayViewQueue, 403);

        $query = AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->where('status', $filters['status'] ?? 'in_review')
            ->with(['submitter:id,first_name,last_name,email'])
            ->latest('submitted_at');

        $submissions = $query->paginate(min(max($request->integer('per_page', 25), 1), 100));
        $contentIds = collect($submissions->items())->pluck('content_id')->unique();
        $model = $this->contentModel($contentType);
        $content = $model::query()->whereIn('id', $contentIds)->get()->keyBy(fn ($item) => (string) $item->getKey());

        return response()->json([
            'data' => collect($submissions->items())->map(function (AdminContentReviewSubmission $submission) use ($content, $contentType): array {
                $item = $content->get((string) $submission->content_id);
                return [
                    'id' => $submission->id,
                    'content_id' => $submission->content_id,
                    'revision' => $submission->revision,
                    'status' => $submission->status,
                    'submitted_by' => $submission->submitter ? [
                        'id' => $submission->submitter->id,
                        'name' => trim(($submission->submitter->first_name ?? '').' '.($submission->submitter->last_name ?? '')) ?: $submission->submitter->email,
                    ] : null,
                    'submitted_at' => $submission->submitted_at?->toIso8601String(),
                    'revision_kind' => $submission->revision_kind ?? 'initial',
                    'proposed_changes' => $submission->proposed_changes,
                    'submission_reason' => $submission->submission_reason,
                    'suitability_assessment' => $submission->suitability_assessment,
                    'content' => $item ? $this->contentPayload($item, $contentType) : null,
                ];
            })->values(),
            'meta' => ['current_page' => $submissions->currentPage(), 'last_page' => $submissions->lastPage(), 'per_page' => $submissions->perPage(), 'total' => $submissions->total()],
        ]);
    }

    public function findDuplicates(Request $request, ContentDuplicateDetectionService $duplicates): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);
        $data = $request->validate([
            'content_type' => ['required', 'in:entertainment,video,episode'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'title_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'exclude_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $titles = collect([$data['title'] ?? null, $data['title_bn'] ?? null])
            ->map(fn ($title): string => trim((string) $title))
            ->filter(fn (string $title): bool => mb_strlen($title) >= 3)
            ->unique(fn (string $title): string => mb_strtolower($title))
            ->values()
            ->all();

        return response()->json(['data' => $titles === [] ? [] : $duplicates->find($titles, $data['content_type'], $data['exclude_id'] ?? null)]);
    }

    public function submit(Request $request, string $content): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.submit'), 403);
        $data = $request->validate(['content_type' => ['sometimes', 'in:entertainment,video,episode']]);
        $contentType = $data['content_type'] ?? 'entertainment';
        $model = $this->contentModel($contentType);
        $item = $model::query()->findOrFail($content);
        abort_unless($contentType !== 'video' || $item->getAttribute('type') === 'video', 404);
        abort_if($contentType === 'video' && (bool) $item->getAttribute('status'), 409, 'Published standalone videos cannot be submitted through the draft workflow.');
        abort_if($contentType === 'episode' && (bool) $item->getAttribute('status'), 409, 'Published episodes cannot be submitted through the draft workflow.');
        abort_if($contentType === 'entertainment' && (bool) $item->getAttribute('status'), 409, 'Published content must be submitted as a reviewed metadata revision.');

        $submission = DB::transaction(function () use ($item, $request, $contentType): AdminContentReviewSubmission {
            $latest = AdminContentReviewSubmission::query()
                ->where('content_type', $contentType)->where('content_id', (string) $item->getKey())
                ->lockForUpdate()->latest('revision')->first();
            abort_if($latest?->status === 'in_review', 409, 'This content already has a pending review.');

            $snapshot = $this->snapshot($item, $contentType);
            $submission = AdminContentReviewSubmission::query()->create([
                'content_type' => $contentType,
                'content_id' => (string) $item->getKey(),
                'revision' => ($latest?->revision ?? 0) + 1,
                'status' => 'in_review',
                'submitted_by' => $request->user()->getKey(),
                'snapshot' => $snapshot,
                'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                'submitted_at' => now('UTC'),
            ]);
            $this->audit($request, 'content.submitted', $submission, null, ['revision' => $submission->revision, 'status' => $submission->status]);
            return $submission;
        });

        return response()->json(['data' => $this->submissionPayload($submission, $item, $contentType)], 201);
    }

    public function submitPublishedRevision(Request $request, string $contentType, string $content): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.submit'), 403);
        abort_unless(ExplicitPermission::allows($request->user(), 'content.update'), 403);
        abort_unless(in_array($contentType, ['entertainment', 'video', 'episode'], true), 404);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
            'changes' => ['required', 'array:name,name_bn,description,description_bn,poster_url,release_date'],
            'changes.name' => ['sometimes', 'required', 'string', 'min:1', 'max:255'],
            'changes.name_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'changes.description' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'changes.description_bn' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'changes.poster_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'changes.release_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $model = $this->contentModel($contentType);
        $changes = PublishedContentRevisionData::normalize($data['changes']);
        $item = $model::query()->findOrFail($content);
        abort_unless($contentType !== 'video' || $item->getAttribute('type') === 'video', 404);

        $reason = trim($data['reason']);
        $submission = DB::transaction(function () use ($request, $contentType, $model, $content, $changes, $reason): AdminContentReviewSubmission {
            $locked = $model::query()->whereKey($content)->lockForUpdate()->firstOrFail();
            abort_unless((bool) $locked->getAttribute('status'), 409, 'Only published catalog items can use this revision workflow.');
            abort_unless($contentType !== 'video' || $locked->getAttribute('type') === 'video', 404);
            $latest = AdminContentReviewSubmission::query()
                ->where('content_type', $contentType)->where('content_id', (string) $locked->getKey())
                ->lockForUpdate()->latest('revision')->first();
            abort_if(in_array($latest?->status, ['in_review', 'approved'], true), 409, 'This content already has a revision awaiting review or publication.');

            $snapshot = $this->snapshot($locked, $contentType);
            $submission = AdminContentReviewSubmission::query()->create([
                'content_type' => $contentType, 'content_id' => (string) $locked->getKey(),
                'revision' => ($latest?->revision ?? 0) + 1, 'revision_kind' => 'published_update',
                'status' => 'in_review', 'submitted_by' => $request->user()->getKey(),
                'snapshot' => $snapshot,
                'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                'proposed_changes' => $changes, 'proposed_changes_hash' => PublishedContentRevisionData::hash($changes),
                'submission_reason' => $reason,
                'submitted_at' => now('UTC'),
            ]);
            $this->audit($request, 'content.published_revision.submitted', $submission, null, [
                'revision' => $submission->revision, 'status' => $submission->status,
                'content_type' => $contentType, 'changed_fields' => array_keys($changes), 'reason' => $reason,
            ]);

            return $submission;
        }, 3);

        return response()->json(['data' => $this->submissionPayload($submission, $item, $contentType)], 201);
    }

    public function approve(Request $request, int $submission, ContentSuitabilityService $suitability): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.approve'), 403);
        abort_unless(ExplicitPermission::allows($request->user(), 'content.suitability.review'), 403);
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        [$record, $item] = DB::transaction(function () use ($request, $submission, $data, $suitability): array {
            $record = AdminContentReviewSubmission::query()->lockForUpdate()->findOrFail($submission);
            abort_if($record->status !== 'in_review', 409, 'Only pending submissions can be approved.');
            abort_if((string) $record->submitted_by === (string) $request->user()->getKey(), 403, 'Reviewers cannot approve their own submission.');
            $criteria = $suitability->activeCriteria(true);
            $suitability->assertAssessmentCurrent($record->suitability_assessment, $criteria);
            abort_if((string) ($record->suitability_assessment['assessed_by'] ?? '') === (string) $record->submitted_by, 409, 'The suitability assessment must be completed by a reviewer independent of the submitter.');
            $model = $this->contentModel($record->content_type);
            $item = $model::query()->lockForUpdate()->findOrFail($record->content_id);
            $currentSnapshot = $this->snapshot($item, $record->content_type);
            $submittedSnapshot = $record->snapshot ?? [];
            // Pre-assignment review records predate genre/talent IDs in catalog snapshots.
            // Preserve approval of unchanged historical submissions while enforcing the
            // expanded integrity check for submissions created with the new fields.
            $legacyEntertainmentSnapshot = $record->content_type === 'entertainment' && ! array_key_exists('genre_ids', $submittedSnapshot);
            if ($legacyEntertainmentSnapshot) {
                unset($currentSnapshot['genre_ids'], $currentSnapshot['talent_ids']);
            }
            $snapshot = json_encode($currentSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            abort_unless(hash_equals($record->snapshot_hash, hash('sha256', $snapshot)), 409, 'Content changed after submission; submit a new revision for review.');
            if (($record->revision_kind ?? 'initial') === 'published_update') {
                $changes = PublishedContentRevisionData::normalize((array) $record->proposed_changes);
                abort_unless(is_string($record->proposed_changes_hash) && hash_equals($record->proposed_changes_hash, PublishedContentRevisionData::hash($changes)), 409, 'The proposed content revision failed its integrity check.');
            }

            if ($legacyEntertainmentSnapshot) {
                $approvedSnapshot = $this->snapshot($item, $record->content_type);
                $record->forceFill([
                    'snapshot' => $approvedSnapshot,
                    'snapshot_hash' => hash('sha256', json_encode($approvedSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                ]);
            }

            $record->forceFill([
                'status' => 'approved', 'reviewed_by' => $request->user()->getKey(),
                'review_note' => $data['note'] ?? null, 'reviewed_at' => now('UTC'),
            ])->save();
            $this->audit($request, 'content.approved', $record, ['status' => 'in_review'], ['status' => 'approved', 'revision' => $record->revision]);
            return [$record, $item];
        }, 3);

        return response()->json(['data' => $this->submissionPayload($record, $item, $record->content_type)]);
    }

    public function reject(Request $request, int $submission): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.reject'), 403);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:2000']]);

        [$record, $item] = DB::transaction(function () use ($request, $submission, $data): array {
            $record = AdminContentReviewSubmission::query()->lockForUpdate()->findOrFail($submission);
            $previousStatus = $record->status;
            abort_unless(in_array($previousStatus, ['in_review', 'approved'], true), 409, 'Only pending or approved submissions awaiting publication can be returned for changes.');
            abort_if((string) $record->submitted_by === (string) $request->user()->getKey(), 403, 'Reviewers cannot reject their own submission.');
            $model = $this->contentModel($record->content_type);
            $item = $model::query()->lockForUpdate()->findOrFail($record->content_id);
            $record->forceFill([
                'status' => 'rejected', 'reviewed_by' => $request->user()->getKey(),
                'review_note' => $data['note'], 'reviewed_at' => now('UTC'),
            ])->save();
            $action = $previousStatus === 'approved' ? 'content.returned_for_changes' : 'content.rejected';
            $this->audit($request, $action, $record, ['status' => $previousStatus], ['status' => 'rejected', 'revision' => $record->revision, 'note' => $data['note']]);
            return [$record, $item];
        });

        return response()->json(['data' => $this->submissionPayload($record, $item, $record->content_type)]);
    }

    public function publish(Request $request, int $submission, AdminContentPublicationService $publication): JsonResponse
    {
        [$record, $item] = $publication->publish(
            $request->user(),
            $submission,
            substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null,
        );

        return response()->json(['data' => $this->submissionPayload($record, $item, $record->content_type)]);
    }

    public function publicationReadiness(Request $request, int $submission, ContentPublicationReadinessService $readiness): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.publish'), 403);
        $record = AdminContentReviewSubmission::query()->findOrFail($submission);
        $model = $this->contentModel($record->content_type);
        $item = $model::query()->findOrFail($record->content_id);

        return response()->json(['data' => [
            'submission_id' => $record->id,
            'content' => $this->contentPayload($item, $record->content_type),
            ...$readiness->inspect($record, $item),
            'checked_at' => now('UTC')->toIso8601String(),
            'final_publish_revalidates' => true,
        ]]);
    }

    private function contentPayload(Model $item, string $contentType): array
    {
        $name = $item->getAttribute('name');
        $poster = $item->getAttribute('poster_url') ?: $item->getAttribute('thumbnail_url') ?: $item->getAttribute('poster_tv_url');

        return [
            'id' => (string) $item->getKey(),
            'name' => $name,
            'name_bn' => $item->getAttribute('name_bn'),
            'description' => $item->getAttribute('description'),
            'description_bn' => $item->getAttribute('description_bn'),
            'type' => match ($contentType) {
                'video' => 'Standalone video',
                'episode' => 'Episode',
                default => $item->getAttribute('type'),
            },
            'content_rating' => $item->getAttribute('content_rating'), 'poster_url' => $poster,
            'release_date' => $item->release_date?->toDateString(), 'is_published' => (bool) $item->status,
        ];
    }

    private function submissionPayload(AdminContentReviewSubmission $submission, Model $item, string $contentType): array
    {
        return [
            'id' => $submission->id, 'content_id' => $submission->content_id, 'revision' => $submission->revision,
            'status' => $submission->status, 'revision_kind' => $submission->revision_kind ?? 'initial',
            'proposed_changes' => $submission->proposed_changes, 'submission_reason' => $submission->submission_reason,
            'suitability_assessment' => $submission->suitability_assessment,
            'note' => $submission->review_note,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'reviewed_at' => $submission->reviewed_at?->toIso8601String(), 'content' => $this->contentPayload($item, $contentType),
        ];
    }

    /** @return class-string<Model> */
    private function contentModel(string $contentType): string
    {
        return match ($contentType) {
            'video' => Video::class,
            'episode' => Episode::class,
            'entertainment' => Entertainment::class,
            default => abort(404),
        };
    }

    /** @return array<string,mixed> */
    private function snapshot(Model $item, string $contentType): array
    {
        return match ($contentType) {
            'video' => AdminContentSnapshot::forVideo($item),
            'episode' => AdminContentSnapshot::forEpisode($item),
            default => AdminContentSnapshot::forEntertainment($item),
        };
    }

    private function audit(Request $request, string $action, AdminContentReviewSubmission $record, ?array $before, ?array $after): void
    {
        AdminAuditLog::query()->create([
            'actor_id' => $request->user()->getKey(), 'action' => $action,
            'resource_type' => 'content_review_submission', 'resource_id' => (string) $record->id,
            'request_id' => substr((string) $request->header('X-Request-ID', ''), 0, 64) ?: null, 'before_values' => $before,
            'after_values' => $after, 'outcome' => 'success', 'created_at' => now('UTC'),
        ]);
    }
}
