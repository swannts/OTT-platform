<?php

namespace App\Contracts\Repositories;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;

interface MediaUploadRepositoryInterface
{
    public function findAssetOrFail(int $assetId): MediaAsset;

    public function findAssetForUpdateOrFail(int $assetId): MediaAsset;

    public function findAssetBySha256(string $sha256): ?MediaAsset;

    public function hasReplacementVersion(int $replacesAssetId): bool;

    public function hasActiveReplacementSession(int $replacesAssetId): bool;

    public function findBatchItemUploadSessionId(string $batchItemId, int $userId): mixed;

    public function findOwnedSessionOrFail(string $sessionId, int $userId, bool $withAsset = false): MediaUploadSession;

    public function findOwnedSessionProvider(string $sessionId, int $userId): ?string;

    public function findOwnedActiveSessionOrFail(string $sessionId, int $userId, bool $lockForUpdate = false): MediaUploadSession;

    public function findOwnedBunnySessionOrFail(string $sessionId, int $userId): MediaUploadSession;

    public function findReusableBunnySession(int $userId, string $name, int $size, string $displayName, ?int $replacesAssetId): ?MediaUploadSession;

    public function findSessionForUpdateOrFail(string $sessionId): MediaUploadSession;

    public function createSession(array $attributes): MediaUploadSession;

    public function createAsset(array $attributes): MediaAsset;

    public function createProcessingJob(array $attributes): MediaProcessingJob;

    public function markAssemblingSessionDuplicate(string $sessionId): void;

    public function revertAssemblingSessionToUploading(string $sessionId): void;

    public function cancelUploadingBunnySessionsByGuid(string $guid): void;

    public function findActiveTranscodeProfile(): ?object;
}
