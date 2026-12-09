<?php

namespace App\Repositories\Cms;

use App\Contracts\Repositories\AdminCmsPageRepositoryInterface;
use App\Models\AdminCmsPageRevision;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Page\Models\Page;

final class AdminCmsPageRepository implements AdminCmsPageRepositoryInterface
{
    public function paginatePages(array $filters): LengthAwarePaginator
    {
        $query = Page::query()->select(['id', 'slug', 'name', 'name_bn', 'status', 'updated_at'])->orderByDesc('updated_at');
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")
                ->orWhere('name_bn', 'like', "%{$term}%")->orWhere('slug', 'like', "%{$term}%"));
        }
        if (($filters['status'] ?? null) === 'published') {
            $query->where('status', 1);
        }
        if (($filters['status'] ?? null) === 'inactive') {
            $query->where('status', 0);
        }

        return $query->paginate($filters['per_page'] ?? 25);
    }

    public function findPageBySlugOrFail(string $slug): Page
    {
        return Page::query()->where('slug', $slug)->firstOrFail();
    }

    public function paginateRevisions(array $filters): LengthAwarePaginator
    {
        $query = AdminCmsPageRevision::query()->with('page:id,slug')->orderByDesc('updated_at');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")
                ->orWhere('name_bn', 'like', "%{$term}%")->orWhere('slug', 'like', "%{$term}%"));
        }

        return $query->paginate($filters['per_page'] ?? 25);
    }

    public function createRevision(array $attributes): AdminCmsPageRevision
    {
        return AdminCmsPageRevision::query()->create($attributes);
    }

    public function lockRevisionForUpdateOrFail(string $id): AdminCmsPageRevision
    {
        return AdminCmsPageRevision::query()->lockForUpdate()->findOrFail($id);
    }

    public function findPageOrFail(int $id): Page
    {
        return Page::query()->findOrFail($id);
    }

    public function lockPageForUpdateOrFail(int $id): Page
    {
        return Page::query()->lockForUpdate()->findOrFail($id);
    }

    public function createPage(array $attributes): Page
    {
        return Page::query()->create($attributes);
    }
}
