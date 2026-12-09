<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface PayPerViewOperationsRepositoryInterface
{
    public function paginateOffers(array $filters): LengthAwarePaginator;

    /**
     * @param list<int|string> $ids
     */
    public function getAccessCountsForType(string $entitlementType, array $ids): Collection;
}
