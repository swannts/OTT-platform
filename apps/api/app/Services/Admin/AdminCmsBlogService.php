<?php

namespace App\Services\Admin;

use App\Contracts\Services\AdminCmsBlogServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AdminCmsBlogService implements AdminCmsBlogServiceInterface
{
    public function __construct(private readonly AdminAuditLogger $audit) {}

    public function blogs(array $filters): array
    {
        $query = DB::table('blogs')->whereNull('deleted_at')->orderByDesc('updated_at');
        if (isset($filters['status'])) $query->where('status', $filters['status'] === 'published' ? 1 : 0);
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('title', 'like', $term)->orWhere('title_bn', 'like', $term)->orWhere('slug', 'like', $term));
        }
        return $query->paginate($filters['per_page'] ?? 20, [
            'title', 'title_bn', 'slug', 'category', 'category_bn', 'author_name',
            'status', 'is_featured', 'reading_time', 'published_at', 'updated_at',
        ])->toArray();
    }

    public function blogBySlug(string $slug): object
    {
        $blog = DB::table('blogs')->where('slug', $slug)->whereNull('deleted_at')->first([
            'title', 'title_bn', 'slug', 'summary', 'summary_bn', 'content', 'content_bn', 'image_url',
            'seo_title', 'seo_title_bn', 'seo_description', 'seo_description_bn',
            'category', 'category_bn', 'tags', 'tags_bn', 'author_name', 'author_avatar', 'reading_time',
            'views_count', 'is_featured', 'status', 'published_at', 'updated_at',
        ]);
        abort_unless($blog, 404);
        $blog->tags = $blog->tags === null ? [] : json_decode($blog->tags, true, flags: JSON_THROW_ON_ERROR);
        $blog->tags_bn = $blog->tags_bn === null ? [] : json_decode($blog->tags_bn, true, flags: JSON_THROW_ON_ERROR);
        $blog->is_featured = (bool) $blog->is_featured;
        $blog->status = (int) $blog->status;
        return $blog;
    }

    public function revisionById(string $id): object
    {
        return $this->revisionPayload($id);
    }

    public function revisions(array $filters): array
    {
        $query = DB::table('admin_cms_blog_revisions as revisions')
            ->leftJoin('blogs', 'blogs.id', '=', 'revisions.blog_id')
            ->leftJoin('users as submitters', 'submitters.id', '=', 'revisions.submitted_by')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'revisions.reviewed_by')
            ->select([
                'revisions.id', 'blogs.slug as blog_slug', 'revisions.operation', 'revisions.title', 'revisions.title_bn',
                'revisions.status', 'revisions.publish_status', 'revisions.category', 'revisions.is_featured',
                'revisions.change_reason', 'revisions.review_note', 'revisions.submitted_at', 'revisions.reviewed_at',
                'revisions.created_at', 'revisions.updated_at', 'submitters.first_name as submitter_first_name',
                'submitters.last_name as submitter_last_name', 'reviewers.first_name as reviewer_first_name',
                'reviewers.last_name as reviewer_last_name',
            ])->orderByDesc('revisions.updated_at');
        if (isset($filters['status'])) $query->where('revisions.status', $filters['status']);
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('revisions.title', 'like', $term)->orWhere('revisions.title_bn', 'like', $term)->orWhere('revisions.slug', 'like', $term));
        }
        $page = $query->paginate($filters['per_page'] ?? 20);
        $page->through(static fn (object $row): array => [
            'id' => $row->id, 'blog_slug' => $row->blog_slug, 'operation' => $row->operation,
            'title' => $row->title, 'title_bn' => $row->title_bn, 'category' => $row->category,
            'status' => $row->status, 'publish_status' => (bool) $row->publish_status,
            'is_featured' => (bool) $row->is_featured, 'change_reason' => $row->change_reason,
            'review_note' => $row->review_note, 'submitted_at' => $row->submitted_at,
            'reviewed_at' => $row->reviewed_at, 'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
            'submitter' => trim(($row->submitter_first_name ?? '').' '.($row->submitter_last_name ?? '')) ?: null,
            'reviewer' => trim(($row->reviewer_first_name ?? '').' '.($row->reviewer_last_name ?? '')) ?: null,
        ]);
        return $page->toArray();
    }

    public function createDraft(User $actor, array $data): object
    {
        $blog = isset($data['blog_slug']) ? DB::table('blogs')->where('slug', $data['blog_slug'])->whereNull('deleted_at')->first() : null;
        abort_if(isset($data['blog_slug']) && ! $blog, 404);
        abort_if(($data['operation'] === 'create') !== ($blog === null), 422, 'Create drafts cannot reference a blog; update drafts must reference one.');
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $data, $blog, $id): void {
            $now = now('UTC');
            $values = $this->contentValues($data);
            DB::table('admin_cms_blog_revisions')->insert([
                'id' => $id, 'blog_id' => $blog?->id, 'operation' => $data['operation'], ...$values,
                'source_hash' => $blog ? $this->blogHash($blog) : null, 'status' => 'draft',
                'change_reason' => $data['reason'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'cms.blog.revision.created', 'admin_cms_blog_revision', $id, null,
                ['blog_slug' => $blog?->slug, 'operation' => $data['operation'], 'status' => 'draft', 'reason' => $data['reason']]);
        }, 3);
        return $this->revisionPayload($id);
    }

    public function updateDraft(User $actor, string $id, array $data): object
    {
        DB::transaction(function () use ($actor, $id, $data): void {
            $revision = DB::table('admin_cms_blog_revisions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($revision, 404);
            abort_unless(in_array($revision->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected blog revisions may be edited.');
            $blog = $revision->blog_id ? DB::table('blogs')->where('id', $revision->blog_id)->whereNull('deleted_at')->lockForUpdate()->first() : null;
            abort_if($revision->blog_id !== null && ! $blog, 409, 'The blog record is no longer available.');
            $values = $this->contentValues($data);
            DB::table('admin_cms_blog_revisions')->where('id', $id)->update([
                ...$values, 'source_hash' => $blog ? $this->blogHash($blog) : null,
                'status' => 'draft', 'submitted_by' => null, 'submitted_at' => null,
                'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null,
                'change_reason' => $data['reason'], 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'cms.blog.revision.updated', 'admin_cms_blog_revision', $id,
                ['status' => $revision->status], ['status' => 'draft', 'reason' => $data['reason']]);
        }, 3);
        return $this->revisionPayload($id);
    }

    public function submit(User $actor, string $id): object
    {
        DB::transaction(function () use ($actor, $id): void {
            $revision = DB::table('admin_cms_blog_revisions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($revision, 404);
            abort_unless($revision->status === 'draft', 409, 'Only a draft blog revision can be submitted.');
            DB::table('admin_cms_blog_revisions')->where('id', $id)->update([
                'status' => 'pending_approval', 'submitted_by' => $actor->id,
                'submitted_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'cms.blog.revision.submitted', 'admin_cms_blog_revision', $id,
                ['status' => 'draft'], ['status' => 'pending_approval', 'reason' => $revision->change_reason]);
        }, 3);
        return $this->revisionPayload($id);
    }

    public function decide(User $actor, string $id, string $decision, ?string $note): object
    {
        try {
            DB::transaction(function () use ($actor, $id, $decision, $note): void {
                $revision = DB::table('admin_cms_blog_revisions')->where('id', $id)->lockForUpdate()->first();
                abort_unless($revision, 404);
                abort_unless($revision->status === 'pending_approval', 409, 'Only a submitted blog revision can be reviewed.');
                abort_if((string) $revision->submitted_by === (string) $actor->id, 403, 'The submitting administrator cannot review this blog revision.');
                if ($decision === 'reject') {
                    DB::table('admin_cms_blog_revisions')->where('id', $id)->update([
                        'status' => 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now('UTC'),
                        'review_note' => $note, 'updated_at' => now('UTC'),
                    ]);
                    $this->audit->record($actor, 'cms.blog.revision.rejected', 'admin_cms_blog_revision', $id,
                        ['status' => 'pending_approval'], ['status' => 'rejected', 'review_note' => $note]);
                    return;
                }

                $blog = $revision->blog_id ? DB::table('blogs')->where('id', $revision->blog_id)->whereNull('deleted_at')->lockForUpdate()->first() : null;
                abort_if($revision->blog_id !== null && ! $blog, 409, 'The blog record is no longer available.');
                abort_if($blog && (! $revision->source_hash || ! hash_equals($revision->source_hash, $this->blogHash($blog))), 409,
                    'The blog changed after this revision was created. Rebase the draft and resubmit it.');
                if (! $blog && DB::table('blogs')->where('slug', $revision->slug)->exists()) {
                    throw new HttpException(409, 'This blog slug is already in use. Edit the draft and submit it again.');
                }
                $values = $this->publishedValues($revision, $blog);
                if ($blog) {
                    DB::table('blogs')->where('id', $blog->id)->update($values);
                    $blogId = $blog->id;
                    $before = $this->blogSnapshot($blog);
                } else {
                    $blogId = DB::table('blogs')->insertGetId($values + ['created_at' => now('UTC'), 'deleted_at' => null]);
                    $before = null;
                }
                DB::table('admin_cms_blog_revisions')->where('id', $id)->update([
                    'blog_id' => $blogId, 'status' => 'published', 'reviewed_by' => $actor->id,
                    'reviewed_at' => now('UTC'), 'review_note' => $note, 'updated_at' => now('UTC'),
                ]);
                $this->audit->record($actor, 'cms.blog.revision.approved', 'admin_cms_blog_revision', $id,
                    $before, $this->revisionSnapshot($revision, $values) + ['blog_id' => $blogId, 'review_note' => $note]);
            }, 3);
        } catch (QueryException $exception) {
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'blogs_slug_unique') || str_contains($message, 'blogs.slug')) {
                throw new HttpException(409, 'This blog slug is already in use. Edit the draft and submit it again.', $exception);
            }
            throw $exception;
        }
        return $this->revisionPayload($id);
    }

    private function contentValues(array $data): array
    {
        return [
            'title' => $data['title'], 'title_bn' => $data['title_bn'] ?? null, 'slug' => $data['slug'],
            'summary' => $data['summary'] ?? null, 'summary_bn' => $data['summary_bn'] ?? null,
            'content' => $data['content'], 'content_bn' => $data['content_bn'] ?? null,
            'seo_title' => $data['seo_title'] ?? null, 'seo_title_bn' => $data['seo_title_bn'] ?? null,
            'seo_description' => $data['seo_description'] ?? null, 'seo_description_bn' => $data['seo_description_bn'] ?? null,
            'image_url' => $data['image_url'] ?? null, 'category' => $data['category'] ?? 'General',
            'category_bn' => $data['category_bn'] ?? null,
            'tags' => isset($data['tags']) ? json_encode($data['tags'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'tags_bn' => isset($data['tags_bn']) ? json_encode($data['tags_bn'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'author_name' => $data['author_name'], 'author_avatar' => $data['author_avatar'] ?? null,
            'reading_time' => $data['reading_time'], 'is_featured' => (bool) ($data['is_featured'] ?? false),
            'publish_status' => (bool) $data['publish_status'],
        ];
    }

    private function publishedValues(object $revision, ?object $blog): array
    {
        return [
            'title' => $revision->title, 'title_bn' => $revision->title_bn, 'slug' => $revision->slug,
            'summary' => $revision->summary, 'summary_bn' => $revision->summary_bn,
            'content' => $revision->content, 'content_bn' => $revision->content_bn,
            'seo_title' => $revision->seo_title, 'seo_title_bn' => $revision->seo_title_bn,
            'seo_description' => $revision->seo_description, 'seo_description_bn' => $revision->seo_description_bn,
            'image_url' => $revision->image_url, 'category' => $revision->category, 'category_bn' => $revision->category_bn,
            'tags' => $revision->tags, 'tags_bn' => $revision->tags_bn,
            'author_name' => $revision->author_name, 'author_avatar' => $revision->author_avatar,
            'reading_time' => $revision->reading_time, 'is_featured' => $revision->is_featured,
            'status' => (bool) $revision->publish_status ? 1 : 0,
            'published_at' => $blog?->published_at ?: ((bool) $revision->publish_status ? now('UTC') : null),
            'updated_at' => now('UTC'),
        ];
    }

    private function blogHash(object $blog): string
    {
        $fields = ['title', 'title_bn', 'slug', 'summary', 'summary_bn', 'content', 'content_bn', 'seo_title', 'seo_title_bn', 'seo_description', 'seo_description_bn', 'image_url', 'category', 'category_bn', 'tags', 'tags_bn', 'author_name', 'author_avatar', 'reading_time', 'is_featured', 'status', 'published_at'];
        $values = [];
        foreach ($fields as $field) $values[$field] = $blog->{$field} ?? null;
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function blogSnapshot(object $blog): array
    {
        return [
            'title' => $blog->title, 'title_bn' => $blog->title_bn, 'slug' => $blog->slug,
            'category' => $blog->category, 'category_bn' => $blog->category_bn,
            'seo_title' => $blog->seo_title, 'seo_title_bn' => $blog->seo_title_bn,
            'seo_description' => $blog->seo_description, 'seo_description_bn' => $blog->seo_description_bn,
            'status' => (int) $blog->status, 'is_featured' => (bool) $blog->is_featured,
            'reading_time' => (int) $blog->reading_time, 'image_url' => $blog->image_url,
            'content_sha256' => hash('sha256', (string) $blog->content."\n".(string) $blog->content_bn),
            'published_at' => $blog->published_at,
        ];
    }

    private function revisionSnapshot(object $revision, array $values): array
    {
        return [
            'title' => $revision->title, 'title_bn' => $revision->title_bn, 'slug' => $revision->slug,
            'category' => $revision->category, 'category_bn' => $revision->category_bn,
            'seo_title' => $revision->seo_title, 'seo_title_bn' => $revision->seo_title_bn,
            'seo_description' => $revision->seo_description, 'seo_description_bn' => $revision->seo_description_bn,
            'status' => $values['status'], 'is_featured' => (bool) $revision->is_featured,
            'reading_time' => (int) $revision->reading_time, 'image_url' => $revision->image_url,
            'content_sha256' => hash('sha256', (string) $revision->content."\n".(string) $revision->content_bn),
            'published_at' => $values['published_at'],
        ];
    }

    private function revisionPayload(string $id): object
    {
        $row = DB::table('admin_cms_blog_revisions as revisions')->leftJoin('blogs', 'blogs.id', '=', 'revisions.blog_id')
            ->where('revisions.id', $id)->first([
                'revisions.id', 'blogs.slug as blog_slug', 'revisions.operation',
                'revisions.title', 'revisions.title_bn', 'revisions.slug', 'revisions.summary', 'revisions.summary_bn',
                'revisions.seo_title', 'revisions.seo_title_bn', 'revisions.seo_description', 'revisions.seo_description_bn',
                'revisions.content', 'revisions.content_bn', 'revisions.image_url', 'revisions.category',
                'revisions.category_bn', 'revisions.tags', 'revisions.tags_bn', 'revisions.author_name',
                'revisions.author_avatar', 'revisions.reading_time', 'revisions.is_featured',
                'revisions.publish_status', 'revisions.status', 'revisions.change_reason', 'revisions.review_note',
                'revisions.submitted_at', 'revisions.reviewed_at', 'revisions.created_at', 'revisions.updated_at',
            ]);
        abort_unless($row, 404);
        $row->publish_status = (bool) $row->publish_status;
        $row->is_featured = (bool) $row->is_featured;
        $row->tags = $row->tags === null ? [] : json_decode($row->tags, true, flags: JSON_THROW_ON_ERROR);
        $row->tags_bn = $row->tags_bn === null ? [] : json_decode($row->tags_bn, true, flags: JSON_THROW_ON_ERROR);
        return $row;
    }
}
