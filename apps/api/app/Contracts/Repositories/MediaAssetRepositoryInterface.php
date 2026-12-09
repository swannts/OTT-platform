<?php

namespace App\Contracts\Repositories;

use App\Models\MediaAsset;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface MediaAssetRepositoryInterface
{
    public function paginateAssets(array $filters, array $contentRelations, int $perPage): LengthAwarePaginator;

    public function loadAssetDetails(MediaAsset $asset, array $relations): MediaAsset;

    public function findAssetForUpdateOrFail(int $assetId, bool $withTrashed = false): MediaAsset;

    public function storageSummary(): array;

    public function chunkPrivateAssets(int $chunkSize, callable $callback): void;

    public function chunkPrivateTracks(int $chunkSize, callable $callback): void;

    public function paginateArchived(?string $search, int $perPage): LengthAwarePaginator;

    public function searchContentOptions(string $search): Collection;

    public function hasReplacementVersion(int $assetId): bool;

    public function hasPendingReplacementRequest(int $assetId): bool;

    public function findContentForUpdateOrFail(string $contentType, string $contentId): object;

    public function getQualityReviewsForAsset(int $assetId): Collection;

    public function getAuditLogsForAsset(int $assetId, int $limit = 100): Collection;
}
