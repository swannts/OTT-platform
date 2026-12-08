<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Mews\Purifier\Facades\Purifier;

final class AdminCmsFaqController extends Controller
{
    public function faqs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = DB::table('faqs')->whereNull('deleted_at')->orderByDesc('updated_at');
        if (! empty($data['search'])) {
            $term = trim($data['search']);
            $query->where(fn ($builder) => $builder->where('question', 'like', "%{$term}%")
                ->orWhere('question_bn', 'like', "%{$term}%"));
        }
        if (isset($data['status'])) $query->where('status', $data['status'] === 'active');
        $page = $query->paginate($data['per_page'] ?? 25, ['public_id', 'question', 'question_bn', 'answer', 'answer_bn', 'status', 'updated_at']);
        $page->through(fn (object $faq): array => [
            'public_id' => $faq->public_id,
            'question' => $faq->question,
            'question_bn' => $faq->question_bn,
            'answer' => $faq->answer,
            'answer_bn' => $faq->answer_bn,
            'status' => (bool) $faq->status,
            'updated_at' => $faq->updated_at,
        ]);

        return response()->json($page);
    }

    public function revisions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'published', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = DB::table('admin_cms_faq_revisions as revisions')
            ->leftJoin('faqs', 'faqs.id', '=', 'revisions.faq_id')
            ->leftJoin('users as submitters', 'submitters.id', '=', 'revisions.submitted_by')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'revisions.reviewed_by')
            ->select([
                'revisions.id', 'faqs.public_id as faq_public_id', 'revisions.operation', 'revisions.question',
                'revisions.question_bn', 'revisions.answer', 'revisions.answer_bn', 'revisions.publish_status',
                'revisions.status', 'revisions.change_reason', 'revisions.review_note', 'revisions.submitted_at',
                'revisions.reviewed_at', 'revisions.created_at', 'revisions.updated_at',
                'submitters.first_name as submitter_first_name', 'submitters.last_name as submitter_last_name',
                'reviewers.first_name as reviewer_first_name', 'reviewers.last_name as reviewer_last_name',
            ])->orderByDesc('revisions.updated_at');
        if (isset($data['status'])) $query->where('revisions.status', $data['status']);
        if (! empty($data['search'])) {
            $term = trim($data['search']);
            $query->where(fn ($builder) => $builder->where('revisions.question', 'like', "%{$term}%")
                ->orWhere('revisions.question_bn', 'like', "%{$term}%"));
        }
        $page = $query->paginate($data['per_page'] ?? 25);
        $page->through(static fn (object $revision): array => [
            'id' => $revision->id, 'faq_public_id' => $revision->faq_public_id,
            'operation' => $revision->operation, 'question' => $revision->question,
            'question_bn' => $revision->question_bn, 'answer' => $revision->answer,
            'answer_bn' => $revision->answer_bn, 'publish_status' => (bool) $revision->publish_status,
            'status' => $revision->status, 'change_reason' => $revision->change_reason,
            'review_note' => $revision->review_note, 'submitted_at' => $revision->submitted_at,
            'reviewed_at' => $revision->reviewed_at, 'created_at' => $revision->created_at,
            'updated_at' => $revision->updated_at,
            'submitter' => trim(($revision->submitter_first_name ?? '').' '.($revision->submitter_last_name ?? '')) ?: null,
            'reviewer' => trim(($revision->reviewer_first_name ?? '').' '.($revision->reviewer_last_name ?? '')) ?: null,
        ]);

        return response()->json($page);
    }

    public function createRevision(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $data = $this->validatedRevision($request, creating: true);
        $faq = isset($data['faq_public_id'])
            ? DB::table('faqs')->where('public_id', $data['faq_public_id'])->whereNull('deleted_at')->first()
            : null;
        abort_if(isset($data['faq_public_id']) && ! $faq, 404);
        abort_if(($data['operation'] === 'create') !== ($faq === null), 422, 'Create revisions cannot reference an FAQ; update revisions must reference one.');

        $id = (string) Str::uuid7();
        DB::transaction(function () use ($request, $data, $faq, $id, $audit): void {
            $now = now('UTC');
            DB::table('admin_cms_faq_revisions')->insert([
                'id' => $id, 'faq_id' => $faq?->id, 'operation' => $data['operation'],
                'question' => $data['question'], 'question_bn' => $data['question_bn'],
                'answer' => $data['answer'], 'answer_bn' => $data['answer_bn'],
                'publish_status' => $data['publish_status'], 'status' => 'draft',
                'source_hash' => $faq ? $this->faqHash($faq) : null,
                'change_reason' => $data['reason'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'cms.faq.revision.created', 'admin_cms_faq_revision', $id,
                null, ['faq_public_id' => $data['faq_public_id'] ?? null, 'operation' => $data['operation'], 'status' => 'draft', 'reason' => $data['reason']]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($id)], 201);
    }

    public function updateRevision(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        $data = $this->validatedRevision($request, creating: false);
        DB::transaction(function () use ($request, $revision, $data, $audit): void {
            $record = DB::table('admin_cms_faq_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless(in_array($record->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected FAQ revisions may be edited.');
            $faq = $record->faq_id ? DB::table('faqs')->where('id', $record->faq_id)->whereNull('deleted_at')->lockForUpdate()->first() : null;
            abort_if($record->faq_id !== null && ! $faq, 409, 'The FAQ record is no longer available.');
            DB::table('admin_cms_faq_revisions')->where('id', $revision)->update([
                'question' => $data['question'], 'question_bn' => $data['question_bn'],
                'answer' => $data['answer'], 'answer_bn' => $data['answer_bn'],
                'publish_status' => $data['publish_status'], 'status' => 'draft',
                'source_hash' => $faq ? $this->faqHash($faq) : null,
                'submitted_by' => null, 'submitted_at' => null, 'reviewed_by' => null,
                'reviewed_at' => null, 'review_note' => null, 'change_reason' => $data['reason'],
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'cms.faq.revision.updated', 'admin_cms_faq_revision', $revision,
                ['status' => $record->status], ['status' => 'draft', 'reason' => $data['reason']]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function submit(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        DB::transaction(function () use ($request, $revision, $audit): void {
            $record = DB::table('admin_cms_faq_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'draft', 409, 'Only a draft FAQ revision can be submitted.');
            DB::table('admin_cms_faq_revisions')->where('id', $revision)->update([
                'status' => 'pending_approval', 'submitted_by' => $request->user()->id,
                'submitted_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'cms.faq.revision.submitted', 'admin_cms_faq_revision', $revision,
                ['status' => 'draft'], ['status' => 'pending_approval', 'reason' => $record->change_reason]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function approve(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['review_note' => ['nullable', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $revision, $data, $audit): void {
            $record = DB::table('admin_cms_faq_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted FAQ revision can be approved.');
            abort_if((string) $record->submitted_by === (string) $request->user()->id, 403, 'The submitting administrator cannot approve this FAQ revision.');
            $faq = $record->faq_id ? DB::table('faqs')->where('id', $record->faq_id)->whereNull('deleted_at')->lockForUpdate()->first() : null;
            abort_if($record->faq_id !== null && ! $faq, 409, 'The FAQ record is no longer available.');
            abort_if($faq && (! $record->source_hash || ! hash_equals($record->source_hash, $this->faqHash($faq))), 409, 'The published FAQ changed after this revision was created. Rebase the draft and resubmit it.');
            $attributes = [
                'question' => $record->question, 'question_bn' => $record->question_bn,
                'answer' => $record->answer, 'answer_bn' => $record->answer_bn,
                'status' => (bool) $record->publish_status, 'updated_by' => $request->user()->id,
                'updated_at' => now('UTC'),
            ];
            if ($faq) {
                $before = ['question' => $faq->question, 'status' => (bool) $faq->status];
                DB::table('faqs')->where('id', $faq->id)->update($attributes);
                $publicId = $faq->public_id;
                $publishedFaqId = $faq->id;
            } else {
                $publicId = (string) Str::uuid7();
                $attributes += ['public_id' => $publicId, 'created_by' => $request->user()->id, 'created_at' => now('UTC'), 'deleted_at' => null];
                $publishedFaqId = DB::table('faqs')->insertGetId($attributes);
                $before = null;
            }
            $revisionUpdate = [
                'status' => 'published', 'reviewed_by' => $request->user()->id,
                'reviewed_at' => now('UTC'), 'review_note' => $data['review_note'] ?? null,
                'updated_at' => now('UTC'),
            ];
            if ($record->faq_id === null) $revisionUpdate['faq_id'] = $publishedFaqId;
            DB::table('admin_cms_faq_revisions')->where('id', $revision)->update($revisionUpdate);
            $audit->record($request->user(), 'cms.faq.revision.approved', 'admin_cms_faq_revision', $revision,
                $before, ['faq_public_id' => $publicId, 'status' => (bool) $record->publish_status ? 'published' : 'inactive', 'review_note' => $data['review_note'] ?? null]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function reject(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['review_note' => ['required', 'string', 'min:5', 'max:1000']]);
        $data['review_note'] = trim($data['review_note']);
        abort_if(mb_strlen($data['review_note']) < 5, 422, 'Reviewer feedback must contain at least five non-space characters.');
        DB::transaction(function () use ($request, $revision, $data, $audit): void {
            $record = DB::table('admin_cms_faq_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted FAQ revision can be rejected.');
            abort_if((string) $record->submitted_by === (string) $request->user()->id, 403, 'The submitting administrator cannot reject this FAQ revision.');
            DB::table('admin_cms_faq_revisions')->where('id', $revision)->update([
                'status' => 'rejected', 'reviewed_by' => $request->user()->id,
                'reviewed_at' => now('UTC'), 'review_note' => $data['review_note'], 'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'cms.faq.revision.rejected', 'admin_cms_faq_revision', $revision,
                ['status' => 'pending_approval'], ['status' => 'rejected', 'review_note' => $data['review_note']]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($revision)]);
    }

    public function restoreAsDraft(Request $request, string $revision, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $reason = trim($data['reason']);
        abort_if(mb_strlen($reason) < 5, 422, 'A meaningful restoration reason is required.');
        $newRevisionId = (string) Str::uuid7();

        DB::transaction(function () use ($request, $revision, $reason, $newRevisionId, $audit): void {
            $historical = DB::table('admin_cms_faq_revisions')->where('id', $revision)->lockForUpdate()->first();
            abort_unless($historical, 404);
            abort_unless($historical->status === 'published' && in_array($historical->operation, ['create', 'update'], true) && $historical->faq_id !== null,
                409, 'Only a previously published FAQ version linked to a current record can be restored.');

            $faq = DB::table('faqs')->where('id', $historical->faq_id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($faq, 409, 'The FAQ record is no longer available.');
            $restorationReason = 'Restore from published revision '.$revision.'. '.$reason;
            $now = now('UTC');
            DB::table('admin_cms_faq_revisions')->insert([
                'id' => $newRevisionId, 'faq_id' => $faq->id, 'operation' => 'update',
                'question' => $historical->question, 'question_bn' => $historical->question_bn,
                'answer' => $historical->answer, 'answer_bn' => $historical->answer_bn,
                'publish_status' => $historical->publish_status,
                'source_hash' => $this->faqHash($faq), 'status' => 'draft',
                'change_reason' => $restorationReason, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'cms.faq.revision.restored_as_draft', 'admin_cms_faq_revision', $newRevisionId,
                null, ['faq_public_id' => $faq->public_id, 'restored_from_revision' => $revision, 'status' => 'draft', 'reason' => $reason]);
        }, 3);

        return response()->json(['data' => $this->revisionPayload($newRevisionId)], 201);
    }

    private function validatedRevision(Request $request, bool $creating): array
    {
        $data = $request->validate([
            ...($creating ? [
                'operation' => ['required', Rule::in(['create', 'update'])],
                'faq_public_id' => ['nullable', 'uuid', Rule::exists('faqs', 'public_id')->whereNull('deleted_at')],
            ] : []),
            'question' => ['required', 'string', 'max:255'], 'question_bn' => ['nullable', 'string', 'max:255'],
            'answer' => ['required', 'string', 'max:100000'], 'answer_bn' => ['nullable', 'string', 'max:100000'],
            'publish_status' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        foreach (['question', 'question_bn', 'reason'] as $field) {
            if (isset($data[$field])) $data[$field] = trim($data[$field]);
        }
        abort_if(mb_strlen($data['question']) < 2 || mb_strlen($data['reason']) < 5, 422, 'Question and reason must contain meaningful text.');
        $data['answer'] = Purifier::clean($data['answer']);
        $data['answer_bn'] = isset($data['answer_bn']) ? Purifier::clean($data['answer_bn']) : null;
        $data['publish_status'] = (bool) $data['publish_status'];

        return $data;
    }

    private function faqHash(object $faq): string
    {
        return hash('sha256', json_encode([
            'question' => $faq->question, 'question_bn' => $faq->question_bn,
            'answer' => $faq->answer, 'answer_bn' => $faq->answer_bn, 'status' => (bool) $faq->status,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function revisionPayload(string $id): array
    {
        $record = DB::table('admin_cms_faq_revisions as revisions')
            ->leftJoin('faqs', 'faqs.id', '=', 'revisions.faq_id')
            ->where('revisions.id', $id)
            ->first([
                'revisions.id', 'faqs.public_id as faq_public_id', 'revisions.operation',
                'revisions.question', 'revisions.question_bn', 'revisions.answer', 'revisions.answer_bn',
                'revisions.publish_status', 'revisions.status', 'revisions.change_reason',
                'revisions.review_note', 'revisions.submitted_at', 'revisions.reviewed_at',
                'revisions.created_at', 'revisions.updated_at',
            ]);
        abort_unless($record, 404);

        $payload = (array) $record;
        $payload['publish_status'] = (bool) $record->publish_status;
        return $payload;
    }
}
