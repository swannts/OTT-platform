<?php

namespace App\Services\Admin;

use App\Contracts\Repositories\AdminCmsPageRepositoryInterface;
use App\Contracts\Services\AdminCmsPageServiceInterface;
use App\Models\AdminCmsPageRevision;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Page\Models\Page;

final class AdminCmsPageService implements AdminCmsPageServiceInterface
{
    public function __construct(
        private readonly AdminCmsPageRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function pages(array $filters): array
    {
        $pages = $this->repository->paginatePages($filters);
        $pages->through(static fn (Page $page): array => [
            'slug' => $page->slug,
            'name' => $page->name,
            'name_bn' => $page->name_bn,
            'status' => (bool) $page->status,
            'updated_at' => $page->updated_at,
        ]);

        return $pages->toArray();
    }

    public function showPage(string $slug): array
    {
        $page = $this->repository->findPageBySlugOrFail($slug);

        return [
            'slug' => $page->slug,
            'name' => $page->name,
            'name_bn' => $page->name_bn,
            'description' => $page->description,
            'description_bn' => $page->description_bn,
            'status' => (bool) $page->status,
        ];
    }

    public function revisions(array $filters): array
    {
        return $this->repository->paginateRevisions($filters)->toArray();
    }

    public function createRevision(User $actor, array $data): AdminCmsPageRevision
    {
        $pageSlug = $data['page_slug'] ?? null;
        $page = $pageSlug !== null ? $this->repository->findPageBySlugOrFail($pageSlug) : null;
        abort_if(($data['operation'] === 'create') !== ($page === null), 422, 'Create revisions must not reference a page; update revisions must reference one.');
        abort_if($page && ! $page->status, 409, 'Inactive pages require a separate restoration workflow.');
        abort_if($page && $data['slug'] !== $page->slug, 422, 'Page URL slugs cannot change until redirect management is available.');
        $pageId = $page?->getKey();

        $slugRule = Rule::unique('pages', 'slug');
        if ($pageId !== null) {
            $slugRule->ignore($pageId);
        }
        validator($data, ['slug' => [$slugRule]])->validate();

        return DB::transaction(function () use ($actor, $data, $pageId, $pageSlug): AdminCmsPageRevision {
            $revision = $this->repository->createRevision([
                'page_id' => $pageId,
                'operation' => $data['operation'],
                'slug' => $data['slug'],
                'name' => $data['name'],
                'name_bn' => $data['name_bn'] ?? null,
                'description' => $data['description'],
                'description_bn' => $data['description_bn'] ?? null,
                'status' => 'draft',
                'change_reason' => trim($data['reason']),
            ]);
            $this->audit->record(
                $actor,
                'cms.page.revision.created',
                AdminCmsPageRevision::class,
                $revision->id,
                null,
                ['page_slug' => $pageSlug, 'operation' => $revision->operation, 'slug' => $revision->slug, 'status' => 'draft', 'reason' => trim($data['reason'])],
            );

            return $revision;
        }, 3);
    }

    public function updateRevision(User $actor, string $revisionId, array $data): AdminCmsPageRevision
    {
        return DB::transaction(function () use ($actor, $revisionId, $data): AdminCmsPageRevision {
            $record = $this->repository->lockRevisionForUpdateOrFail($revisionId);
            abort_unless(in_array($record->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected revisions may be edited.');
            if ($record->page_id !== null) {
                $page = $this->repository->findPageOrFail((int) $record->page_id);
                abort_if($data['slug'] !== $page->slug, 422, 'Page URL slugs cannot change until redirect management is available.');
            }
            $slugRule = Rule::unique('pages', 'slug');
            if ($record->page_id !== null) {
                $slugRule->ignore($record->page_id);
            }
            validator($data, ['slug' => [$slugRule]])->validate();
            $before = ['status' => $record->status, 'slug' => $record->slug];
            $record->fill([
                'slug' => $data['slug'],
                'name' => $data['name'],
                'name_bn' => $data['name_bn'] ?? null,
                'description' => $data['description'],
                'description_bn' => $data['description_bn'] ?? null,
                'status' => 'draft',
                'submitted_by' => null,
                'submitted_at' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_note' => null,
                'change_reason' => trim($data['reason']),
            ])->save();
            $this->audit->record(
                $actor,
                'cms.page.revision.updated',
                AdminCmsPageRevision::class,
                $record->id,
                $before,
                ['status' => 'draft', 'slug' => $record->slug, 'reason' => trim($data['reason'])],
            );

            return $record->refresh();
        }, 3);
    }

    public function submit(User $actor, string $revisionId): AdminCmsPageRevision
    {
        return DB::transaction(function () use ($actor, $revisionId): AdminCmsPageRevision {
            $record = $this->repository->lockRevisionForUpdateOrFail($revisionId);
            abort_unless($record->status === 'draft', 409, 'Only a draft revision can be submitted.');
            $record->forceFill(['status' => 'pending_approval', 'submitted_by' => $actor->getKey(), 'submitted_at' => now()])->save();
            $this->audit->record(
                $actor,
                'cms.page.revision.submitted',
                AdminCmsPageRevision::class,
                $record->id,
                ['status' => 'draft'],
                ['status' => 'pending_approval', 'reason' => $record->change_reason],
            );

            return $record->refresh();
        }, 3);
    }

    public function approve(User $actor, string $revisionId, ?string $reviewNote): AdminCmsPageRevision
    {
        return DB::transaction(function () use ($actor, $revisionId, $reviewNote): AdminCmsPageRevision {
            $record = $this->repository->lockRevisionForUpdateOrFail($revisionId);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted page revision can be approved.');
            abort_if((string) $record->submitted_by === (string) $actor->getKey(), 403, 'The submitting administrator cannot approve this revision.');

            $page = $record->page_id ? $this->repository->lockPageForUpdateOrFail((int) $record->page_id) : null;
            abort_if($page && ! $page->status, 409, 'Inactive pages require a separate restoration workflow.');
            $slugRule = Rule::unique('pages', 'slug');
            if ($page) {
                $slugRule->ignore($page->getKey());
            }
            validator(['slug' => $record->slug], ['slug' => [$slugRule]])->validate();

            $attributes = [
                'slug' => $record->slug,
                'name' => $record->name,
                'name_bn' => $record->name_bn,
                'description' => $record->description,
                'description_bn' => $record->description_bn,
                'status' => 1,
            ];
            if ($page) {
                $before = ['status' => (bool) $page->status, 'slug' => $page->slug];
                $page->fill($attributes)->save();
            } else {
                $page = $this->repository->createPage($attributes);
                $before = null;
            }

            $record->forceFill([
                'page_id' => $page->getKey(),
                'status' => 'approved',
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_note' => $reviewNote,
            ])->save();
            $this->audit->record(
                $actor,
                'cms.page.revision.approved',
                AdminCmsPageRevision::class,
                $record->id,
                $before,
                ['page_slug' => $page->slug, 'status' => 'published', 'review_note' => $reviewNote],
            );
            DB::afterCommit(static fn () => Cache::forget('footer_data'));

            return $record->refresh()->load('page:id,name,name_bn,slug');
        }, 3);
    }

    public function reject(User $actor, string $revisionId, string $reviewNote): AdminCmsPageRevision
    {
        return DB::transaction(function () use ($actor, $revisionId, $reviewNote): AdminCmsPageRevision {
            $record = $this->repository->lockRevisionForUpdateOrFail($revisionId);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted page revision can be rejected.');
            abort_if((string) $record->submitted_by === (string) $actor->getKey(), 403, 'The submitting administrator cannot reject this revision.');
            $record->forceFill([
                'status' => 'rejected',
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_note' => $reviewNote,
            ])->save();
            $this->audit->record(
                $actor,
                'cms.page.revision.rejected',
                AdminCmsPageRevision::class,
                $record->id,
                ['status' => 'pending_approval'],
                ['status' => 'rejected', 'review_note' => $reviewNote],
            );

            return $record->refresh();
        }, 3);
    }
}
