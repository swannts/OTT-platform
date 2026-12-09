<?php

namespace App\Services\Public;

use App\Contracts\Repositories\PublicBlogRepositoryInterface;
use App\Contracts\Services\PublicBlogServiceInterface;
use App\Models\Blog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class PublicBlogService implements PublicBlogServiceInterface
{
    public function __construct(
        private readonly PublicBlogRepositoryInterface $repository,
    ) {
    }

    public function index(array $filters): LengthAwarePaginator
    {
        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 9)));
        $blogs = $this->repository->paginatePublished($filters, $perPage);
        $blogs->getCollection()->transform(fn (Blog $blog): Blog => $this->localizeBlog($blog));

        return $blogs;
    }

    public function show(string $slugOrId): ?array
    {
        $blog = $this->repository->findPublishedBySlugOrId($slugOrId);
        if (! $blog) {
            return null;
        }

        try {
            $blog->increment('views_count');
        } catch (\Throwable) {
        }

        $related = $this->repository->getRelatedPublished($blog, 3);
        $blog = $this->localizeBlog($blog);
        $related->transform(fn (Blog $relatedBlog): Blog => $this->localizeBlog($relatedBlog));

        return [
            'post' => $blog,
            'related' => $related,
        ];
    }

    public function categories(): Collection
    {
        $categoryExpression = app()->getLocale() === 'bn'
            ? "COALESCE(NULLIF(category_bn, ''), category)"
            : 'category';

        return $this->repository->getPublishedCategories($categoryExpression);
    }

    private function localizeBlog(Blog $blog): Blog
    {
        if (app()->getLocale() !== 'bn') {
            return $blog;
        }

        $blog = clone $blog;
        foreach (['title', 'summary', 'content', 'category', 'tags', 'seo_title', 'seo_description'] as $field) {
            $localizedField = "{$field}_bn";
            $localizedValue = $blog->getAttribute($localizedField);

            if ($localizedValue !== null && $localizedValue !== '' && $localizedValue !== []) {
                $blog->setAttribute($field, $localizedValue);
            } elseif (in_array($field, ['seo_title', 'seo_description'], true)) {
                $blog->setAttribute($field, null);
            }
        }

        return $blog;
    }
}
