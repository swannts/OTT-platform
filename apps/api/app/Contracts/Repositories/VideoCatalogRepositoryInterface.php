<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Modules\Video\Models\Video;

interface VideoCatalogRepositoryInterface
{
    /**
     * @param array<string, mixed> $filters
     */
    public function paginateVideos(array $filters): LengthAwarePaginator;

    /**
     * @param list<string> $videoIds
     * @return Collection<string, mixed>
     */
    public function getLatestReviewStatuses(array $videoIds): Collection;

    public function getActivePlans(): EloquentCollection;

    public function findForUpdate(mixed $id): Video;

    public function getLatestReviewStatus(string $videoId): ?string;

    public function findReadyMediaAssetForUpdate(mixed $assetId): ?object;
}
