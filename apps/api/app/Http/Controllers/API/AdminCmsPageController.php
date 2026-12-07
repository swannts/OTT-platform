<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AdminCmsPageRevision;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mews\Purifier\Facades\Purifier;
use Modules\Page\Models\Page;

final class AdminCmsPageController extends Controller
{
    public function pages(Request $request)
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::in(['published', 'inactive'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Page::query()->select(['id', 'slug', 'name', 'name_bn', 'status', 'updated_at'])->orderByDesc('updated_at');
        if (! empty($data['search'])) {
            $term = trim($data['search']);
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")
                ->orWhere('name_bn', 'like', "%{$term}%")->orWhere('slug', 'like', "%{$term}%"));
        }
        if (($data['status'] ?? null) === 'published') $query->where('status', 1);
        if (($data['status'] ?? null) === 'inactive') $query->where('status', 0);

        $pages = $query->paginate($data['per_page'] ?? 25);
        $pages->through(static fn (Page $page): array => [
            'slug' => $page->slug,
            'name' => $page->name,
            'name_bn' => $page->name_bn,
            'status' => (bool) $page->status,
            'updated_at' => $page->updated_at,
        ]);
        return response()->json($pages);
    }

    public function showPage(string $slug)
    {
        $page = Page::query()->where('slug', $slug)->firstOrFail();
        return response()->json(['data' => [
            'slug' => $page->slug,
            'name' => $page->name,
            'name_bn' => $page->name_bn,
            'description' => $page->description,
            'description_bn' => $page->description_bn,
            'status' => (bool) $page->status,
        ]]);
    }

    public function revisions(Request $request)
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'approved', 'rejected'])],
            'search' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AdminCmsPageRevision::query()->with('page:id,slug')->orderByDesc('updated_at');
        if (isset($data['status'])) $query->where('status', $data['status']);
        if (! empty($data['search'])) {
            $term = trim($data['search']);
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")
                ->orWhere('name_bn', 'like', "%{$term}%")->orWhere('slug', 'like', "%{$term}%"));
        }

        return response()->json($query->paginate($data['per_page'] ?? 25));
    }

    public function createRevision(Request $request, AdminAuditLogger $audit)
    {
        $data = $this->validatedRevision($request, creating: true);
        $pageSlug = $data['page_slug'] ?? null;
        $page = $pageSlug !== null ? Page::query()->where('slug', $pageSlug)->firstOrFail() : null;
        abort_if(($data['operation'] === 'create') !== ($page === null), 422, 'Create revisions must not reference a page; update revisions must reference one.');
        abort_if($page && ! $page->status, 409, 'Inactive pages require a separate restoration workflow.');
        abort_if($page && $data['slug'] !== $page->slug, 422, 'Page URL slugs cannot change until redirect management is available.');
        $pageId = $page?->getKey();

        $slugRule = Rule::unique('pages', 'slug');
        if ($pageId !== null) $slugRule->ignore($pageId);
        validator($data, ['slug' => [$slugRule]])->validate();

        $revision = DB::transaction(function () use ($request, $data, $audit, $pageId, $pageSlug): AdminCmsPageRevision {
            $revision = AdminCmsPageRevision::query()->create([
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
            $audit->record($request->user(), 'cms.page.revision.created', AdminCmsPageRevision::class, $revision->id,
                null, ['page_slug' => $pageSlug, 'operation' => $revision->operation, 'slug' => $revision->slug, 'status' => 'draft', 'reason' => trim($data['reason'])]);

            return $revision;
        }, 3);

        return response()->json(['data' => $revision], 201);
    }

    public function updateRevision(Request $request, string $revision, AdminAuditLogger $audit)
    {
        $data = $this->validatedRevision($request, creating: false);
        $record = DB::transaction(function () use ($request, $revision, $data, $audit): AdminCmsPageRevision {
            $record = AdminCmsPageRevision::query()->lockForUpdate()->findOrFail($revision);
            abort_unless(in_array($record->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected revisions may be edited.');
            if ($record->page_id !== null) {
                $page = Page::query()->findOrFail($record->page_id);
                abort_if($data['slug'] !== $page->slug, 422, 'Page URL slugs cannot change until redirect management is available.');
            }
            $slugRule = Rule::unique('pages', 'slug');
            if ($record->page_id !== null) $slugRule->ignore($record->page_id);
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
            $audit->record($request->user(), 'cms.page.revision.updated', AdminCmsPageRevision::class, $record->id,
                $before, ['status' => 'draft', 'slug' => $record->slug, 'reason' => trim($data['reason'])]);

            return $record->refresh();
        }, 3);

        return response()->json(['data' => $record]);
    }

    public function submit(Request $request, string $revision, AdminAuditLogger $audit)
    {
        $record = DB::transaction(function () use ($request, $revision, $audit): AdminCmsPageRevision {
            $record = AdminCmsPageRevision::query()->lockForUpdate()->findOrFail($revision);
            abort_unless($record->status === 'draft', 409, 'Only a draft revision can be submitted.');
            $record->forceFill(['status' => 'pending_approval', 'submitted_by' => $request->user()->getKey(), 'submitted_at' => now()])->save();
            $audit->record($request->user(), 'cms.page.revision.submitted', AdminCmsPageRevision::class, $record->id,
                ['status' => 'draft'], ['status' => 'pending_approval', 'reason' => $record->change_reason]);

            return $record->refresh();
        }, 3);

        return response()->json(['data' => $record]);
    }

    public function approve(Request $request, string $revision, AdminAuditLogger $audit)
    {
        $data = $request->validate(['review_note' => ['nullable', 'string', 'max:1000']]);
        $record = DB::transaction(function () use ($request, $revision, $data, $audit): AdminCmsPageRevision {
            $record = AdminCmsPageRevision::query()->lockForUpdate()->findOrFail($revision);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted page revision can be approved.');
            abort_if((string) $record->submitted_by === (string) $request->user()->getKey(), 403, 'The submitting administrator cannot approve this revision.');

            $page = $record->page_id ? Page::query()->lockForUpdate()->findOrFail($record->page_id) : null;
            abort_if($page && ! $page->status, 409, 'Inactive pages require a separate restoration workflow.');
            $slugRule = Rule::unique('pages', 'slug');
            if ($page) $slugRule->ignore($page->getKey());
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
                $page = Page::query()->create($attributes);
                $before = null;
            }

            $record->forceFill([
                'page_id' => $page->getKey(),
                'status' => 'approved',
                'reviewed_by' => $request->user()->getKey(),
                'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null,
            ])->save();
            $audit->record($request->user(), 'cms.page.revision.approved', AdminCmsPageRevision::class, $record->id,
                $before, ['page_slug' => $page->slug, 'status' => 'published', 'review_note' => $data['review_note'] ?? null]);
            DB::afterCommit(static fn () => Cache::forget('footer_data'));

            return $record->refresh();
        }, 3);

        return response()->json(['data' => $record->load('page:id,name,name_bn,slug')]);
    }

    public function reject(Request $request, string $revision, AdminAuditLogger $audit)
    {
        $data = $request->validate(['review_note' => ['required', 'string', 'min:5', 'max:1000']]);
        $data['review_note'] = trim($data['review_note']);
        abort_if(mb_strlen($data['review_note']) < 5, 422, 'Reviewer feedback must contain at least five non-space characters.');
        $record = DB::transaction(function () use ($request, $revision, $data, $audit): AdminCmsPageRevision {
            $record = AdminCmsPageRevision::query()->lockForUpdate()->findOrFail($revision);
            abort_unless($record->status === 'pending_approval', 409, 'Only a submitted page revision can be rejected.');
            abort_if((string) $record->submitted_by === (string) $request->user()->getKey(), 403, 'The submitting administrator cannot reject this revision.');
            $record->forceFill(['status' => 'rejected', 'reviewed_by' => $request->user()->getKey(), 'reviewed_at' => now(), 'review_note' => trim($data['review_note'])])->save();
            $audit->record($request->user(), 'cms.page.revision.rejected', AdminCmsPageRevision::class, $record->id,
                ['status' => 'pending_approval'], ['status' => 'rejected', 'review_note' => trim($data['review_note'])]);

            return $record->refresh();
        }, 3);

        return response()->json(['data' => $record]);
    }

    private function validatedRevision(Request $request, bool $creating): array
    {
        $data = $request->validate([
            ...($creating ? [
                'page_slug' => ['nullable', 'string', 'max:191', 'exists:pages,slug'],
                'operation' => ['required', Rule::in(['create', 'update'])],
            ] : []),
            'slug' => ['required', 'string', 'max:191', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'name' => ['required', 'string', 'max:255'],
            'name_bn' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:200000'],
            'description_bn' => ['nullable', 'string', 'max:200000'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $data['name'] = trim($data['name']);
        $data['name_bn'] = isset($data['name_bn']) ? trim($data['name_bn']) : null;
        $data['reason'] = trim($data['reason']);
        $data['description'] = Purifier::clean($data['description']);
        $data['description_bn'] = isset($data['description_bn']) ? Purifier::clean($data['description_bn']) : null;

        $errors = [];
        if (mb_strlen($data['name']) < 2) $errors['name'] = 'The English page title must contain at least two non-space characters.';
        if ($data['name_bn'] === '') $data['name_bn'] = null;
        if (mb_strlen($data['reason']) < 5) $errors['reason'] = 'The change reason must contain at least five non-space characters.';
        if (trim($data['description']) === '') $errors['description'] = 'The English page content is empty after sanitization.';
        if ($data['description_bn'] !== null && trim($data['description_bn']) === '') $data['description_bn'] = null;
        if ($errors !== []) throw ValidationException::withMessages($errors);

        return $data;
    }
}
