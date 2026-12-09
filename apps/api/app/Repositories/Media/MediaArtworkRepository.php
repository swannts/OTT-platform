<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaArtworkRepositoryInterface;
use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaProcessingJob;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MediaArtworkRepository implements MediaArtworkRepositoryInterface
{
    public function getOrderedTracks(MediaAsset $asset): Collection
    {
        return $asset->assetTracks()->orderBy('sort_order')->get();
    }

    public function findAssetForUpdateOrFail(int $assetId): MediaAsset
    {
        return MediaAsset::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
    }

    public function createTrack(array $attributes): MediaAssetTrack
    {
        return MediaAssetTrack::query()->create($attributes);
    }

    public function findTrackOrFail(MediaAsset $asset, int $trackId): MediaAssetTrack
    {
        return $asset->assetTracks()->whereKey($trackId)->firstOrFail();
    }

    public function createTranscodeJob(array $attributes): MediaProcessingJob
    {
        return MediaProcessingJob::query()->create($attributes);
    }

    public function findActiveTranscodeProfile(): ?object
    {
        return DB::table('media_transcode_profiles')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();
    }

    public function paginateArtwork(?string $category, ?string $search, int $perPage): LengthAwarePaginator
    {
        $query = MediaAsset::query()
            ->whereIn('category', ['poster', 'backdrop', 'thumbnail', 'artwork'])
            ->with('uploader:id,username,first_name,last_name')
            ->orderByDesc('created_at');

        if ($category !== null && $category !== '') {
            $query->where('category', $category);
        }
        if (! empty($search)) {
            $term = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $builder) => $builder->where('original_name', 'like', $term)->orWhere('display_name', 'like', $term));
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function createAsset(array $attributes): MediaAsset
    {
        return MediaAsset::query()->create($attributes);
    }
}
