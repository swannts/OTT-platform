<?php

namespace App\Repositories\Public;

use App\Contracts\Repositories\PublicBlogRepositoryInterface;
use App\Models\Blog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublicBlogRepository implements PublicBlogRepositoryInterface
{
    public function paginatePublished(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = Blog::published();

        if (! empty($filters['category']) && strtolower((string) $filters['category']) !== 'all') {
            $category = trim((string) $filters['category']);
            $query->where(function ($builder) use ($category): void {
                $builder->where('category', $category)->orWhere('category_bn', $category);
            });
        }

        if (! empty($filters['featured'])) {
            $query->featured();
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'LIKE', "%{$search}%")
                    ->orWhere('summary', 'LIKE', "%{$search}%")
                    ->orWhere('title_bn', 'LIKE', "%{$search}%")
                    ->orWhere('summary_bn', 'LIKE', "%{$search}%")
                    ->orWhere('author_name', 'LIKE', "%{$search}%");
            });
        }

        if (! empty($filters['tag'])) {
            $tag = trim((string) $filters['tag']);
            $query->where(function ($q) use ($tag): void {
                $q->whereJsonContains('tags', $tag)
                    ->orWhereJsonContains('tags_bn', $tag)
                    ->orWhere('tags', 'LIKE', "%{$tag}%");
            });
        }

        return $query->orderByDesc('published_at')->orderByDesc('id')->paginate($perPage);
    }

    public function findPublishedBySlugOrId(string $slugOrId): ?Blog
    {
        return Blog::published()
            ->where(function ($q) use ($slugOrId): void {
                $q->where('slug', $slugOrId)->orWhere('id', $slugOrId);
            })
            ->first();
    }

    public function getRelatedPublished(Blog $blog, int $limit = 3): Collection
    {
        $related = Blog::published()
            ->where('id', '!=', $blog->id)
            ->where('category', $blog->category)
            ->orderByDesc('published_at')
            ->take($limit)
            ->get();

        if ($related->isEmpty()) {
            $related = Blog::published()
                ->where('id', '!=', $blog->id)
                ->orderByDesc('published_at')
                ->take($limit)
                ->get();
        }

        return $related;
    }

    public function getPublishedCategories(string $categoryExpression): Collection
    {
        return Blog::published()
            ->select(DB::raw("{$categoryExpression} as category"), DB::raw('count(*) as count'))
            ->groupBy(DB::raw($categoryExpression))
            ->orderByDesc('count')
            ->get();
    }
}
