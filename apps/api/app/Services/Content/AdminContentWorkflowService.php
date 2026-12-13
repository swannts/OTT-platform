<?php

namespace App\Services\Content;

use App\Contracts\Repositories\ContentWorkflowRepositoryInterface;
use App\Contracts\Services\AdminContentWorkflowServiceInterface;
use App\Models\AdminAuditLog;
use App\Models\AdminContentReviewSubmission;
use App\Models\User;
use App\Support\Content\AdminContentSnapshot;
use App\Support\Content\PublishedContentRevisionData;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class AdminContentWorkflowService implements AdminContentWorkflowServiceInterface
{
    public function __construct(
        private readonly ContentWorkflowRepositoryInterface $repository,
        private readonly ContentDuplicateDetectionService $duplicates,
        private readonly ContentSuitabilityService $suitability,
        private readonly AdminContentPublicationService $publication,
        private readonly ContentPublicationReadinessService $readiness,
    ) {}

    public function searchPublished(string $contentType, string $search): EloquentCollection
    {
        return $this->repository->searchPublished($contentType, trim($search));
    }

    public function queue(array $filters): array
    {
        $status = $filters['status'] ?? 'in_review';
        $contentType = $filters['content_type'] ?? 'entertainment';
        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 100);

        $search = trim((string) ($filters['search'] ?? ''));
        $submissions = $contentType === 'all'
            ? $this->repository->paginateAllSubmissions($status, $perPage, $search)
            : $this->repository->paginateSubmissions($contentType, $status, $perPage, $search);

        if ($contentType === 'all') {
            $contentMap = collect();
            foreach (collect($submissions->items())->groupBy('content_type') as $type => $items) {
                $contentIds = $items->pluck('content_id')->unique()->all();
                $contentMap->put($type, $this->repository->findContentMapByIds($type, $contentIds));
            }
        } else {
            $contentIds = collect($submissions->items())->pluck('content_id')->unique()->all();
            $contentMap = $this->repository->findContentMapByIds($contentType, $contentIds);
        }

        return [
            'submissions' => $submissions,
            'content_map' => $contentMap,
            'content_type' => $contentType,
        ];
    }

    public function findDuplicates(array $data): array
    {
        $titles = collect([$data['title'] ?? null, $data['title_bn'] ?? null])
            ->map(fn ($title): string => trim((string) $title))
            ->filter(fn (string $title): bool => mb_strlen($title) >= 3)
            ->unique(fn (string $title): string => mb_strtolower($title))
            ->values()
            ->all();

        return $titles === [] ? [] : $this->duplicates->find($titles, $data['content_type'], $data['exclude_id'] ?? null);
    }

    public function submit(User $actor, string $contentId, string $contentType, ?string $requestId): array
    {
        $item = $this->repository->findContentOrFail($contentType, $contentId);
        abort_unless($contentType !== 'video' || $item->getAttribute('type') === 'video', 404);
        abort_if($contentType === 'video' && (bool) $item->getAttribute('status'), 409, 'Published standalone videos cannot be submitted through the draft workflow.');
        abort_if($contentType === 'episode' && (bool) $item->getAttribute('status'), 409, 'Published episodes cannot be submitted through the draft workflow.');
        abort_if($contentType === 'entertainment' && (bool) $item->getAttribute('status'), 409, 'Published content must be submitted as a reviewed metadata revision.');

        $submission = DB::transaction(function () use ($item, $actor, $contentType, $requestId): AdminContentReviewSubmission {
            $latest = $this->repository->findLatestSubmissionForUpdate($contentType, (string) $item->getKey());
            abort_if($latest?->status === 'in_review', 409, 'This content already has a pending review.');

            $snapshot = $this->snapshot($item, $contentType);
            $submission = $this->repository->createSubmission([
                'content_type' => $contentType,
                'content_id' => (string) $item->getKey(),
                'revision' => ($latest?->revision ?? 0) + 1,
                'status' => 'in_review',
                'submitted_by' => $actor->getKey(),
                'snapshot' => $snapshot,
                'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                'submitted_at' => now('UTC'),
            ]);
            $this->audit($actor, $requestId, 'content.submitted', $submission, null, ['revision' => $submission->revision, 'status' => $submission->status]);

            return $submission;
        });

        return ['submission' => $submission, 'item' => $item, 'content_type' => $contentType];
    }

    public function submitPublishedRevision(User $actor, string $contentType, string $contentId, array $data, ?string $requestId): array
    {
        abort_unless(in_array($contentType, ['entertainment', 'video', 'episode'], true), 404);
        $changes = PublishedContentRevisionData::normalize($data['changes']);
        $item = $this->repository->findContentOrFail($contentType, $contentId);
        abort_unless($contentType !== 'video' || $item->getAttribute('type') === 'video', 404);

        $reason = trim($data['reason']);
        $submission = DB::transaction(function () use ($actor, $contentType, $contentId, $changes, $reason, $requestId): AdminContentReviewSubmission {
            $locked = $this->repository->findContentOrFail($contentType, $contentId, true);
            abort_unless((bool) $locked->getAttribute('status'), 409, 'Only published catalog items can use this revision workflow.');
            abort_unless($contentType !== 'video' || $locked->getAttribute('type') === 'video', 404);

            $latest = $this->repository->findLatestSubmissionForUpdate($contentType, (string) $locked->getKey());
            abort_if(in_array($latest?->status, ['in_review', 'approved'], true), 409, 'This content already has a revision awaiting review or publication.');

            $snapshot = $this->snapshot($locked, $contentType);
            $submission = $this->repository->createSubmission([
                'content_type' => $contentType,
                'content_id' => (string) $locked->getKey(),
                'revision' => ($latest?->revision ?? 0) + 1,
                'revision_kind' => 'published_update',
                'status' => 'in_review',
                'submitted_by' => $actor->getKey(),
                'snapshot' => $snapshot,
                'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                'proposed_changes' => $changes,
                'proposed_changes_hash' => PublishedContentRevisionData::hash($changes),
                'submission_reason' => $reason,
                'submitted_at' => now('UTC'),
            ]);
            $this->audit($actor, $requestId, 'content.published_revision.submitted', $submission, null, [
                'revision' => $submission->revision,
                'status' => $submission->status,
                'content_type' => $contentType,
                'changed_fields' => array_keys($changes),
                'reason' => $reason,
            ]);

            return $submission;
        }, 3);

        return ['submission' => $submission, 'item' => $item, 'content_type' => $contentType];
    }

    public function approve(User $actor, int $submissionId, ?string $note, ?string $requestId): array
    {
        [$record, $item] = DB::transaction(function () use ($actor, $submissionId, $note, $requestId): array {
            $record = $this->repository->findSubmissionOrFail($submissionId, true);
            abort_if($record->status !== 'in_review', 409, 'Only pending submissions can be approved.');
            abort_if(
                (string) $record->submitted_by === (string) $actor->getKey()
                    && ! ExplicitPermission::isSuperAdmin($actor),
                403,
                'Reviewers cannot approve their own submission.'
            );

            $criteria = $this->suitability->activeCriteria(true);
            $this->suitability->assertAssessmentCurrent($record->suitability_assessment, $criteria);
            $assessmentWasSelfCompleted = (string) ($record->suitability_assessment['assessed_by'] ?? '') === (string) $record->submitted_by;
            if ($assessmentWasSelfCompleted) {
                $submitter = User::query()->find($record->submitted_by);
                abort_unless(
                    $submitter !== null && ExplicitPermission::isSuperAdmin($submitter),
                    409,
                    'The suitability assessment must be completed by a reviewer independent of the submitter.'
                );
            }

            $item = $this->repository->findContentOrFail($record->content_type, (string) $record->content_id, true);
            $currentSnapshot = $this->snapshot($item, $record->content_type);
            $submittedSnapshot = $record->snapshot ?? [];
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
                'status' => 'approved',
                'reviewed_by' => $actor->getKey(),
                'review_note' => $note,
                'reviewed_at' => now('UTC'),
            ])->save();
            $this->audit($actor, $requestId, 'content.approved', $record, ['status' => 'in_review'], ['status' => 'approved', 'revision' => $record->revision]);

            return [$record, $item];
        }, 3);

        return ['submission' => $record, 'item' => $item, 'content_type' => $record->content_type];
    }

    public function reject(User $actor, int $submissionId, string $note, ?string $requestId): array
    {
        [$record, $item] = DB::transaction(function () use ($actor, $submissionId, $note, $requestId): array {
            $record = $this->repository->findSubmissionOrFail($submissionId, true);
            $previousStatus = $record->status;
            abort_unless(in_array($previousStatus, ['in_review', 'approved'], true), 409, 'Only pending or approved submissions awaiting publication can be returned for changes.');
            abort_if(
                (string) $record->submitted_by === (string) $actor->getKey()
                    && ! ExplicitPermission::isSuperAdmin($actor),
                403,
                'Reviewers cannot reject their own submission.'
            );

            $item = $this->repository->findContentOrFail($record->content_type, (string) $record->content_id, true);
            $record->forceFill([
                'status' => 'rejected',
                'reviewed_by' => $actor->getKey(),
                'review_note' => $note,
                'reviewed_at' => now('UTC'),
            ])->save();
            $action = $previousStatus === 'approved' ? 'content.returned_for_changes' : 'content.rejected';
            $this->audit($actor, $requestId, $action, $record, ['status' => $previousStatus], ['status' => 'rejected', 'revision' => $record->revision, 'note' => $note]);

            return [$record, $item];
        });

        return ['submission' => $record, 'item' => $item, 'content_type' => $record->content_type];
    }

    public function publish(User $actor, int $submissionId, ?string $requestId): array
    {
        [$record, $item] = $this->publication->publish($actor, $submissionId, $requestId);

        return ['submission' => $record, 'item' => $item, 'content_type' => $record->content_type];
    }

    public function publicationReadiness(int $submissionId): array
    {
        $record = $this->repository->findSubmissionOrFail($submissionId);
        $item = $this->repository->findContentOrFail($record->content_type, (string) $record->content_id);

        return [
            'record' => $record,
            'item' => $item,
            'readiness' => $this->readiness->inspect($record, $item),
            'checked_at' => now('UTC')->toIso8601String(),
        ];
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

    private function audit(User $actor, ?string $requestId, string $action, AdminContentReviewSubmission $record, ?array $before, ?array $after): void
    {
        AdminAuditLog::query()->create([
            'actor_id' => $actor->getKey(),
            'action' => $action,
            'resource_type' => 'content_review_submission',
            'resource_id' => (string) $record->id,
            'request_id' => $requestId,
            'before_values' => $before,
            'after_values' => $after,
            'outcome' => 'success',
            'created_at' => now('UTC'),
        ]);
    }
}
