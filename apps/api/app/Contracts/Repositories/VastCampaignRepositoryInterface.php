<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface VastCampaignRepositoryInterface
{
    public const TARGET_TABLES = [
        'movie' => 'entertainments',
        'video' => 'videos',
        'tvshow' => 'episodes',
    ];

    public function paginateCampaigns(array $filters): LengthAwarePaginator;

    public function paginateRevisions(array $filters): LengthAwarePaginator;

    public function paginateTargets(string $type, ?string $search, int $perPage): LengthAwarePaginator;

    public function findActiveCampaignByPublicId(string $publicId, bool $lock = false): ?object;

    public function findActiveCampaignByIdForUpdate(int $id): ?object;

    public function insertCampaign(array $attributes): int;

    public function updateCampaign(int $id, array $attributes): void;

    public function findRevisionById(string $id, bool $lock = false): ?object;

    public function findRevisionWithCampaign(string $id): ?object;

    public function insertRevision(array $attributes): void;

    public function updateRevision(string $id, array $attributes): void;

    public function countActiveTargets(string $type, array $publicIds): int;

    public function pluckTargetIdsByPublicIds(string $table, array $publicIds): Collection;

    public function pluckPublicIdsByTargetIds(string $table, array $internalIds): Collection;
}
