<?php

namespace App\Contracts\Repositories;

use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaProcessingJob;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface MediaArtworkRepositoryInterface
{
    public function getOrderedTracks(MediaAsset $asset): Collection;

    public function findAssetForUpdateOrFail(int $assetId): MediaAsset;

    public function createTrack(array $attributes): MediaAssetTrack;

    public function findTrackOrFail(MediaAsset $asset, int $trackId): MediaAssetTrack;

    public function createTranscodeJob(array $attributes): MediaProcessingJob;

    public function findActiveTranscodeProfile(): ?object;

    public function paginateArtwork(?string $category, ?string $search, int $perPage): LengthAwarePaginator;

    public function createAsset(array $attributes): MediaAsset;
}
