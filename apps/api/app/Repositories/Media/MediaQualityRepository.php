<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaQualityRepositoryInterface;
use App\Models\MediaAsset;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

class MediaQualityRepository implements MediaQualityRepositoryInterface
{
    public function findAssetForUpdateOrFail(int $assetId): MediaAsset
    {
        return MediaAsset::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
    }

    public function insertQualityReview(array $attributes): void
    {
        DB::table('media_quality_reviews')->insert($attributes);
    }

    public function findContentOrFail(string $contentType, string $contentId, bool $lockForUpdate = false): object
    {
        $contentModel = match ($contentType) {
            'episode' => Episode::class,
            'video' => Video::class,
            default => Entertainment::class,
        };

        $query = $contentModel::query()->whereKey($contentId);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    public function hasPendingReplacement(string $contentType, string $contentId, int $proposedAssetId): bool
    {
        return DB::table('media_replacement_requests')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->where('proposed_media_asset_id', $proposedAssetId)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->exists();
    }

    public function createReplacementRequest(array $attributes): int
    {
        return DB::table('media_replacement_requests')->insertGetId($attributes);
    }

    public function findReplacementRequest(int $id, bool $lockForUpdate = false): ?object
    {
        $query = DB::table('media_replacement_requests')->where('id', $id);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function paginateReplacementRequests(?string $status, ?string $contentType, int $perPage): LengthAwarePaginator
    {
        $query = DB::table('media_replacement_requests')->orderByDesc('created_at')->orderByDesc('id');
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($contentType !== null) {
            $query->where('content_type', $contentType);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function deactivateVersionChain(array $chainIds): void
    {
        if ($chainIds !== []) {
            MediaAsset::query()->whereIn('id', $chainIds)->update(['is_active_version' => false]);
        }
    }

    public function activateVersion(int $assetId): void
    {
        MediaAsset::query()->whereKey($assetId)->update(['is_active_version' => true]);
    }

    public function updateReplacementRequest(int $id, array $attributes): void
    {
        DB::table('media_replacement_requests')->where('id', $id)->update($attributes);
    }
}
