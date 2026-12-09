<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\MediaStorageRepositoryInterface;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;

class MediaStorageRepository implements MediaStorageRepositoryInterface
{
    public function findAssetForUpdateOrFail(int $assetId): MediaAsset
    {
        return MediaAsset::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
    }

    public function hasReplacementVersion(int $assetId): bool
    {
        return MediaAsset::withTrashed()->where('replaces_asset_id', $assetId)->exists();
    }

    public function hasActiveMultipartReplacementSession(int $assetId): bool
    {
        return MediaUploadSession::query()
            ->where('replaces_asset_id', $assetId)
            ->whereIn('status', ['uploading', 'completing'])
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function createAsset(array $attributes): MediaAsset
    {
        return MediaAsset::query()->create($attributes);
    }

    public function createSession(array $attributes): MediaUploadSession
    {
        return MediaUploadSession::query()->create($attributes);
    }

    public function findMultipartSessionForUpdate(int $assetId, string $providerKey, ?string $uploadSessionId): ?MediaUploadSession
    {
        $query = MediaUploadSession::query()
            ->where('media_asset_id', $assetId)
            ->where('provider', $providerKey)
            ->lockForUpdate();

        if (! empty($uploadSessionId)) {
            $query->where('id', $uploadSessionId);
        } else {
            $query->latest('created_at');
        }

        return $query->first();
    }

    public function findClaimedSessionByTokenForUpdate(string $sessionId, string $token, ?string $requiredStatus = null): ?MediaUploadSession
    {
        $query = MediaUploadSession::query()
            ->whereKey($sessionId)
            ->where('completion_token', $token)
            ->lockForUpdate();

        if ($requiredStatus !== null) {
            $query->where('status', $requiredStatus);
        }

        return $query->first();
    }

    public function revertCancelledSessionToUploading(string $sessionId): void
    {
        MediaUploadSession::query()
            ->whereKey($sessionId)
            ->where('status', 'cancelled')
            ->update(['status' => 'uploading']);
    }

    public function markAssetFailed(int $assetId, string $failureCode): void
    {
        MediaAsset::query()->whereKey($assetId)->update([
            'status' => 'failed',
            'upload_status' => 'failed',
            'failure_code' => $failureCode,
        ]);
    }

    public function createProcessingJob(array $attributes): MediaProcessingJob
    {
        return MediaProcessingJob::query()->create($attributes);
    }
}
