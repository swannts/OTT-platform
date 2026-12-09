<?php

namespace App\Repositories\Cms;

use App\Contracts\Repositories\AdminCmsFaqRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class AdminCmsFaqRepository implements AdminCmsFaqRepositoryInterface
{
    public function paginateFaqs(array $filters): LengthAwarePaginator
    {
        $query = DB::table('faqs')->whereNull('deleted_at')->orderByDesc('updated_at');
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(fn ($builder) => $builder->where('question', 'like', "%{$term}%")
                ->orWhere('question_bn', 'like', "%{$term}%"));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status'] === 'active');
        }

        return $query->paginate($filters['per_page'] ?? 25, ['public_id', 'question', 'question_bn', 'answer', 'answer_bn', 'status', 'updated_at']);
    }

    public function paginateRevisions(array $filters): LengthAwarePaginator
    {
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

        if (isset($filters['status'])) {
            $query->where('revisions.status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(fn ($builder) => $builder->where('revisions.question', 'like', "%{$term}%")
                ->orWhere('revisions.question_bn', 'like', "%{$term}%"));
        }

        return $query->paginate($filters['per_page'] ?? 25);
    }

    public function findActiveFaqByPublicId(string $publicId): ?object
    {
        return DB::table('faqs')->where('public_id', $publicId)->whereNull('deleted_at')->first();
    }

    public function lockActiveFaqById(int $id): ?object
    {
        return DB::table('faqs')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
    }

    public function lockRevisionById(string $id): ?object
    {
        return DB::table('admin_cms_faq_revisions')->where('id', $id)->lockForUpdate()->first();
    }

    public function insertRevision(array $attributes): void
    {
        DB::table('admin_cms_faq_revisions')->insert($attributes);
    }

    public function updateRevision(string $id, array $attributes): void
    {
        DB::table('admin_cms_faq_revisions')->where('id', $id)->update($attributes);
    }

    public function updateFaq(int $id, array $attributes): void
    {
        DB::table('faqs')->where('id', $id)->update($attributes);
    }

    public function insertFaq(array $attributes): int
    {
        return (int) DB::table('faqs')->insertGetId($attributes);
    }

    public function findRevisionPayload(string $id): ?object
    {
        return DB::table('admin_cms_faq_revisions as revisions')
            ->leftJoin('faqs', 'faqs.id', '=', 'revisions.faq_id')
            ->where('revisions.id', $id)
            ->first([
                'revisions.id', 'faqs.public_id as faq_public_id', 'revisions.operation',
                'revisions.question', 'revisions.question_bn', 'revisions.answer', 'revisions.answer_bn',
                'revisions.publish_status', 'revisions.status', 'revisions.change_reason',
                'revisions.review_note', 'revisions.submitted_at', 'revisions.reviewed_at',
                'revisions.created_at', 'revisions.updated_at',
            ]);
    }
}
