<?php

namespace App\Contracts\Repositories;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;

interface MediaStorageRepositoryInterface
{
    public function findAssetForUpdateOrFail(int $assetId): MediaAsset;

    public function hasReplacementVersion(int $assetId): bool;

    public function hasActiveMultipartReplacementSession(int $assetId): bool;

    public function createAsset(array $attributes): MediaAsset;

    public function createSession(array $attributes): MediaUploadSession;

    public function findMultipartSessionForUpdate(int $assetId, string $providerKey, ?string $uploadSessionId): ?MediaUploadSession;

    public function findClaimedSessionByTokenForUpdate(string $sessionId, string $token, ?string $requiredStatus = null): ?MediaUploadSession;

    public function revertCancelledSessionToUploading(string $sessionId): void;

    public function markAssetFailed(int $assetId, string $failureCode): void;

    public function createProcessingJob(array $attributes): MediaProcessingJob;
}
