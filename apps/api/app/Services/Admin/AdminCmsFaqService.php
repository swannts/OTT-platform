<?php

namespace App\Services\Admin;

use App\Contracts\Repositories\AdminCmsFaqRepositoryInterface;
use App\Contracts\Services\AdminCmsFaqServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminCmsFaqService implements AdminCmsFaqServiceInterface
{
    public function __construct(
        private readonly AdminCmsFaqRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function faqs(array $filters): array
    {
        $page = $this->repository->paginateFaqs($filters);
        $page->through(fn (object $faq): array => [
            'public_id' => $faq->public_id,
            'question' => $faq->question,
            'question_bn' => $faq->question_bn,
            'answer' => $faq->answer,
            'answer_bn' => $faq->answer_bn,
            'status' => (bool) $faq->status,
            'updated_at' => $faq->updated_at,
        ]);

        return $page->toArray();
    }

    public function revisions(array $filters): array
    {
        $page = $this->repository->paginateRevisions($filters);
        $page->through(static fn (object $revision): array => [
            'id' => $revision->id,
            'faq_public_id' => $revision->faq_public_id,
            'operation' => $revision->operation,
            'question' => $revision->question,
            'question_bn' => $revision->question_bn,
            'answer' => $revision->answer,
            'answer_bn' => $revision->answer_bn,
            'publish_status' => (bool) $revision->publish_status,
            'status' => $revision->status,
            'change_reason' => $revision->change_reason,
            'review_note' => $revision->review_note,
            'submitted_at' => $revision->submitted_at,
            'reviewed_at' => $revision->reviewed_at,
            'created_at' => $revision->created_at,
            'updated_at' => $revision->updated_at,
            'submitter' => trim(($revision->submitter_first_name ?? '').' '.($revision->submitter_last_name ?? '')) ?: null,
            'reviewer' => trim(($revision->reviewer_first_name ?? '').' '.($revision->reviewer_last_name ?? '')) ?: null,
        ]);

        return $page->toArray();
    }

    public function createRevision(User $actor, array $data): array
    {
        $faq = isset($data['faq_public_id'])
            ? $this->repository->findActiveFaqByPublicId($data['faq_public_id'])
            : null;
        abort_if(isset($data['faq_public_id']) && ! $faq, 404);
        abort_if(($data['operation'] === 'create') !== ($faq === null), 422, 'Create revisions cannot reference an FAQ; update revisions must reference one.');

        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $data, $faq, $id): void {
            $now = now('UTC');
            $this->repository->insertRevision([
                'id' => $id,
                'faq_id' => $faq?->id,
                'operation' => $data['operation'],
                'question' => $data['question'],
                'question_bn' => $data['question_bn'],
                'answer' => $data['answer'],
                'answer_bn' => $data['answer_bn'],
                'publish_status' => $data['publish_status'],
                'status' => 'draft',
                'source_hash' => $faq ? $this->faqHash($faq) : null,
                'change_reason' => $data['reason'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record(
                $actor,
                'cms.faq.revision.created',
                'admin_cms_faq_revision',
                $id,
                null,
                ['faq_public_id' => $data['faq_public_id'] ?? null, 'operation' => $data['operation'], 'status' => 'draft', 'reason' => $data['reason']],
            );
        }, 3);

        return $this->revisionPayload($id);
    }

    public function updateRevision(User $actor, string $revisionId, array $data): array
    {
        DB::transaction(function () use ($actor, $revisionId, $data): void {
            $record = $this->repository->lockRevisionById($revisionId);
            abort_unless($record, 404);
            abort_unless(in_array($record->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected FAQ revisions may be edited.');
            $faq = $record->faq_id ? $this->repository->lockActiveFaqById((int) $record->faq_id) : null;
            abort_if($record->faq_id !== null && ! $faq, 409, 'The FAQ record is no longer available.');

            $this->repository->updateRevision($revisionId, [
                'question' => $data['question'],
                'question_bn' => $data['question_bn'],
                'answer' => $data['answer'],
                'answer_bn' => $data['answer_bn'],
                'publish_status' => $data['publish_status'],
                'status' => 'draft',
                'source_hash' => $faq ? $this->faqHash($faq) : null,
                'submitted_by' => null,
                'submitted_at' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_note' => null,
                'change_reason' => $data['reason'],
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record(
                $actor,
                'cms.faq.revision.updated',
                'admin_cms_faq_revision',
                $revisionId,
                ['status' => $record->status],
                ['status' => 'draft', 'reason' => $data['reason']],
            );
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function submit(User $actor, string $revisionId): array
    {
        DB::transaction(function () use ($actor, $revisionId): void {
            $record = $this->repository->lockRevisionById($revisionId);
            abort_unless($record, 404);
            abort_unless($record->status === 'draft', 409, 'Only a draft FAQ revision can be submitted.');
            $this->repository->updateRevision($revisionId, [
                'status' => 'pending_approval',
                'submitted_by' => $actor->id,
                'submitted_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record(
                $actor,
                'cms.faq.revision.submitted',
                'admin_cms_faq_revision',
                $revisionId,
                ['status' => 'draft'],
                ['status' => 'pending_approval', 'reason' => $record->change_reason],
            );
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function approve(User $actor, string $revisionId, ?string $reviewNote): array
    {
        DB::transaction(function () use ($actor, $revisionId, $reviewNote): void {
            $record = $this->repository->lockRevisionById($revisionId);
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted FAQ revision can be approved.');
            abort_if((string) $record->submitted_by === (string) $actor->id, 403, 'The submitting administrator cannot approve this FAQ revision.');
            $faq = $record->faq_id ? $this->repository->lockActiveFaqById((int) $record->faq_id) : null;
            abort_if($record->faq_id !== null && ! $faq, 409, 'The FAQ record is no longer available.');
            abort_if($faq && (! $record->source_hash || ! hash_equals($record->source_hash, $this->faqHash($faq))), 409, 'The published FAQ changed after this revision was created. Rebase the draft and resubmit it.');

            $attributes = [
                'question' => $record->question,
                'question_bn' => $record->question_bn,
                'answer' => $record->answer,
                'answer_bn' => $record->answer_bn,
                'status' => (bool) $record->publish_status,
                'updated_by' => $actor->id,
                'updated_at' => now('UTC'),
            ];
            if ($faq) {
                $before = ['question' => $faq->question, 'status' => (bool) $faq->status];
                $this->repository->updateFaq((int) $faq->id, $attributes);
                $publicId = $faq->public_id;
                $publishedFaqId = $faq->id;
            } else {
                $publicId = (string) Str::uuid7();
                $attributes += ['public_id' => $publicId, 'created_by' => $actor->id, 'created_at' => now('UTC'), 'deleted_at' => null];
                $publishedFaqId = $this->repository->insertFaq($attributes);
                $before = null;
            }
            $revisionUpdate = [
                'status' => 'published',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'review_note' => $reviewNote,
                'updated_at' => now('UTC'),
            ];
            if ($record->faq_id === null) {
                $revisionUpdate['faq_id'] = $publishedFaqId;
            }
            $this->repository->updateRevision($revisionId, $revisionUpdate);
            $this->audit->record(
                $actor,
                'cms.faq.revision.approved',
                'admin_cms_faq_revision',
                $revisionId,
                $before,
                ['faq_public_id' => $publicId, 'status' => (bool) $record->publish_status ? 'published' : 'inactive', 'review_note' => $reviewNote],
            );
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function reject(User $actor, string $revisionId, string $reviewNote): array
    {
        DB::transaction(function () use ($actor, $revisionId, $reviewNote): void {
            $record = $this->repository->lockRevisionById($revisionId);
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted FAQ revision can be rejected.');
            abort_if((string) $record->submitted_by === (string) $actor->id, 403, 'The submitting administrator cannot reject this FAQ revision.');
            $this->repository->updateRevision($revisionId, [
                'status' => 'rejected',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'review_note' => $reviewNote,
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record(
                $actor,
                'cms.faq.revision.rejected',
                'admin_cms_faq_revision',
                $revisionId,
                ['status' => 'pending_approval'],
                ['status' => 'rejected', 'review_note' => $reviewNote],
            );
        }, 3);

        return $this->revisionPayload($revisionId);
    }

    public function restoreAsDraft(User $actor, string $revisionId, string $reason): array
    {
        $newRevisionId = (string) Str::uuid7();

        DB::transaction(function () use ($actor, $revisionId, $reason, $newRevisionId): void {
            $historical = $this->repository->lockRevisionById($revisionId);
            abort_unless($historical, 404);
            abort_unless(
                $historical->status === 'published' && in_array($historical->operation, ['create', 'update'], true) && $historical->faq_id !== null,
                409,
                'Only a previously published FAQ version linked to a current record can be restored.'
            );

            $faq = $this->repository->lockActiveFaqById((int) $historical->faq_id);
            abort_unless($faq, 409, 'The FAQ record is no longer available.');
            $restorationReason = 'Restore from published revision '.$revisionId.'. '.$reason;
            $now = now('UTC');
            $this->repository->insertRevision([
                'id' => $newRevisionId,
                'faq_id' => $faq->id,
                'operation' => 'update',
                'question' => $historical->question,
                'question_bn' => $historical->question_bn,
                'answer' => $historical->answer,
                'answer_bn' => $historical->answer_bn,
                'publish_status' => $historical->publish_status,
                'source_hash' => $this->faqHash($faq),
                'status' => 'draft',
                'change_reason' => $restorationReason,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record(
                $actor,
                'cms.faq.revision.restored_as_draft',
                'admin_cms_faq_revision',
                $newRevisionId,
                null,
                ['faq_public_id' => $faq->public_id, 'restored_from_revision' => $revisionId, 'status' => 'draft', 'reason' => $reason],
            );
        }, 3);

        return $this->revisionPayload($newRevisionId);
    }

    private function faqHash(object $faq): string
    {
        return hash('sha256', json_encode([
            'question' => $faq->question,
            'question_bn' => $faq->question_bn,
            'answer' => $faq->answer,
            'answer_bn' => $faq->answer_bn,
            'status' => (bool) $faq->status,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, mixed> */
    private function revisionPayload(string $id): array
    {
        $record = $this->repository->findRevisionPayload($id);
        abort_unless($record, 404);

        $payload = (array) $record;
        $payload['publish_status'] = (bool) $record->publish_status;

        return $payload;
    }
}
