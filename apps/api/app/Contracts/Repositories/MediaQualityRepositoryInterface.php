<?php

namespace App\Contracts\Repositories;

use App\Models\MediaAsset;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface MediaQualityRepositoryInterface
{
    public function findAssetForUpdateOrFail(int $assetId): MediaAsset;

    public function insertQualityReview(array $attributes): void;

    public function findContentOrFail(string $contentType, string $contentId, bool $lockForUpdate = false): object;

    public function hasPendingReplacement(string $contentType, string $contentId, int $proposedAssetId): bool;

    public function createReplacementRequest(array $attributes): int;

    public function findReplacementRequest(int $id, bool $lockForUpdate = false): ?object;

    public function paginateReplacementRequests(?string $status, ?string $contentType, int $perPage): LengthAwarePaginator;

    public function deactivateVersionChain(array $chainIds): void;

    public function activateVersion(int $assetId): void;

    public function updateReplacementRequest(int $id, array $attributes): void;
}
