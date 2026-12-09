<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaUploadRepositoryInterface;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadBatchItem;
use App\Models\MediaUploadSession;
use Illuminate\Support\Facades\DB;

class MediaUploadRepository implements MediaUploadRepositoryInterface
{
    public function findAssetOrFail(int $assetId): MediaAsset
    {
        return MediaAsset::query()->findOrFail($assetId);
    }

    public function findAssetForUpdateOrFail(int $assetId): MediaAsset
    {
        return MediaAsset::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
    }

    public function findAssetBySha256(string $sha256): ?MediaAsset
    {
        return MediaAsset::query()->where('sha256', $sha256)->first();
    }

    public function hasReplacementVersion(int $replacesAssetId): bool
    {
        return MediaAsset::withTrashed()->where('replaces_asset_id', $replacesAssetId)->exists();
    }

    public function hasActiveReplacementSession(int $replacesAssetId): bool
    {
        return MediaUploadSession::query()
            ->where('replaces_asset_id', $replacesAssetId)
            ->whereIn('status', ['uploading', 'assembling'])
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function findBatchItemUploadSessionId(string $batchItemId, int $userId): mixed
    {
        return MediaUploadBatchItem::query()
            ->whereKey($batchItemId)
            ->where('user_id', $userId)
            ->value('upload_session_id');
    }

    public function findOwnedSessionOrFail(string $sessionId, int $userId, bool $withAsset = false): MediaUploadSession
    {
        $query = MediaUploadSession::query()->whereKey($sessionId)->where('user_id', $userId);
        if ($withAsset) {
            $query->with('asset');
        }

        return $query->firstOrFail();
    }

    public function findOwnedSessionProvider(string $sessionId, int $userId): ?string
    {
        return MediaUploadSession::query()
            ->whereKey($sessionId)
            ->where('user_id', $userId)
            ->value('provider');
    }

    public function findOwnedActiveSessionOrFail(string $sessionId, int $userId, bool $lockForUpdate = false): MediaUploadSession
    {
        $query = MediaUploadSession::query()
            ->whereKey($sessionId)
            ->where('user_id', $userId)
            ->where('status', 'uploading')
            ->where('expires_at', '>', now());

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    public function findOwnedBunnySessionOrFail(string $sessionId, int $userId): MediaUploadSession
    {
        return MediaUploadSession::query()
            ->whereKey($sessionId)
            ->where('user_id', $userId)
            ->where('provider', 'bunny')
            ->with('asset')
            ->firstOrFail();
    }

    public function findReusableBunnySession(int $userId, string $name, int $size, string $displayName, ?int $replacesAssetId): ?MediaUploadSession
    {
        return MediaUploadSession::query()
            ->where('user_id', $userId)
            ->where('provider', 'bunny')
            ->where('original_name', $name)
            ->where('total_size', $size)
            ->where('display_name', $displayName)
            ->where('replaces_asset_id', $replacesAssetId)
            ->where('status', 'uploading')
            ->where('expires_at', '>', now())
            ->with('asset')
            ->latest('created_at')
            ->first();
    }

    public function findSessionForUpdateOrFail(string $sessionId): MediaUploadSession
    {
        return MediaUploadSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
    }

    public function createSession(array $attributes): MediaUploadSession
    {
        return MediaUploadSession::query()->create($attributes);
    }

    public function createAsset(array $attributes): MediaAsset
    {
        return MediaAsset::query()->create($attributes);
    }

    public function createProcessingJob(array $attributes): MediaProcessingJob
    {
        return MediaProcessingJob::query()->create($attributes);
    }

    public function markAssemblingSessionDuplicate(string $sessionId): void
    {
        MediaUploadSession::query()->whereKey($sessionId)->where('status', 'assembling')->update(['status' => 'duplicate']);
    }

    public function revertAssemblingSessionToUploading(string $sessionId): void
    {
        MediaUploadSession::query()->whereKey($sessionId)->where('status', 'assembling')->update(['status' => 'uploading']);
    }

    public function cancelUploadingBunnySessionsByGuid(string $guid): void
    {
        MediaUploadSession::query()
            ->where('provider', 'bunny')
            ->where('provider_video_id', $guid)
            ->where('status', 'uploading')
            ->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    public function findActiveTranscodeProfile(): ?object
    {
        return DB::table('media_transcode_profiles')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();
    }
}
