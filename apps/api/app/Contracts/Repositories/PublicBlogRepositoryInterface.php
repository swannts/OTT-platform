<?php

namespace App\Contracts\Repositories;

use App\Models\Blog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface PublicBlogRepositoryInterface
{
    public function paginatePublished(array $filters, int $perPage): LengthAwarePaginator;

    public function findPublishedBySlugOrId(string $slugOrId): ?Blog;

    public function getRelatedPublished(Blog $blog, int $limit = 3): Collection;

    public function getPublishedCategories(string $categoryExpression): Collection;
}
