<?php

namespace App\Services\Ppv;

use App\Contracts\Repositories\PayPerViewOperationsRepositoryInterface;
use App\Contracts\Services\AdminPayPerViewOperationsServiceInterface;

final class AdminPayPerViewOperationsService implements AdminPayPerViewOperationsServiceInterface
{
    public function __construct(
        private readonly PayPerViewOperationsRepositoryInterface $repository,
    ) {}

    public function listOffers(array $filters): array
    {
        $page = $this->repository->paginateOffers($filters);
        $counts = [];
        foreach (collect($page->items())->groupBy('entitlement_type') as $entitlementType => $items) {
            $counts[$entitlementType] = $this->repository->getAccessCountsForType(
                (string) $entitlementType,
                $items->pluck('id')->all()
            );
        }

        return [
            'page' => $page,
            'counts' => $counts,
        ];
    }
}
