<?php

namespace App\Contracts\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ContentReleaseCalendarServiceInterface
{
    /**
     * @param array<string, mixed> $filters
     */
    public function listReleases(array $filters): LengthAwarePaginator;
}
