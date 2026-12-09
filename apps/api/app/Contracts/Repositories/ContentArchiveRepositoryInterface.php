<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface ContentArchiveRepositoryInterface
{
    public function paginateActiveArchives(?string $contentType, int $perPage): LengthAwarePaginator;

    /**
     * @param array<string, class-string> $models
     * @return Collection<string, Collection<string, mixed>>
     */
    public function loadArchivedContentMap(Collection $archives, array $models): Collection;

    /**
     * @return Collection<int|string, mixed>
     */
    public function loadActorsMap(Collection $archives): Collection;
}
