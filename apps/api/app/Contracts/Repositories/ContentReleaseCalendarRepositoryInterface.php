<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ContentReleaseCalendarRepositoryInterface
{
    /**
     * @param array<string, mixed> $filters
     */
    public function paginateReleases(array $filters): LengthAwarePaginator;
}
