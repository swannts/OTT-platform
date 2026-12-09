<?php

namespace App\Services\Content;

use App\Contracts\Repositories\ContentReleaseCalendarRepositoryInterface;
use App\Contracts\Services\ContentReleaseCalendarServiceInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ContentReleaseCalendarService implements ContentReleaseCalendarServiceInterface
{
    public function __construct(
        private readonly ContentReleaseCalendarRepositoryInterface $releases,
    ) {}

    public function listReleases(array $filters): LengthAwarePaginator
    {
        return $this->releases->paginateReleases($filters);
    }
}
