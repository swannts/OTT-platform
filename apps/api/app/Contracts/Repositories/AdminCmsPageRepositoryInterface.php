<?php

namespace App\Contracts\Repositories;

use App\Models\AdminCmsPageRevision;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Page\Models\Page;

interface AdminCmsPageRepositoryInterface
{
    /** @param array<string, mixed> $filters */
    public function paginatePages(array $filters): LengthAwarePaginator;

    public function findPageBySlugOrFail(string $slug): Page;

    /** @param array<string, mixed> $filters */
    public function paginateRevisions(array $filters): LengthAwarePaginator;

    /** @param array<string, mixed> $attributes */
    public function createRevision(array $attributes): AdminCmsPageRevision;

    public function lockRevisionForUpdateOrFail(string $id): AdminCmsPageRevision;

    public function findPageOrFail(int $id): Page;

    public function lockPageForUpdateOrFail(int $id): Page;

    /** @param array<string, mixed> $attributes */
    public function createPage(array $attributes): Page;
}
