<?php

namespace App\Services\Media;

use App\Contracts\Repositories\MediaStorageRepositoryInterface;
use App\Contracts\Services\AdminMediaStorageServiceInterface;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Models\User;
use App\Services\Media\MediaQueueDispatcher;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminMediaStorageService implements AdminMediaStorageServiceInterface
{
    public function __construct(
        private readonly MediaStorageRepositoryInterface $repository,
        private readonly MediaProviderManager $providers,
        private readonly MediaQueueDispatcher $events,
        private readonly BunnyStreamProvider $bunny,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function beginMultipartUpload(User $actor, array $data): JsonResponse
    {
        $providerKey = $data['provider'] ?? 's3';
        $provider = $this->providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart upload is only supported for S3/R2 storage providers.');

        $partCount = (int) ($data['part_count'] ?? 1);
        $name = basename((string) $data['original_name']);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $category = $data['category'] ?? 'video';
        $displayName = $data['display_name'] ?? $name;
        $replacesAssetId = $data['replaces_asset_id'] ?? null;

        if ($replacesAssetId !== null) {
            abort_unless(ExplicitPermission::allows($actor, Permissions::MEDIA_UPDATE), 403);
        }

        [$asset, $session] = DB::transaction(function () use ($actor, $providerKey, $name, $extension, $data, $partCount, $category, $displayName, $replacesAssetId): array {
            $previous = $replacesAssetId !== null
                ? $this->repository->findAssetForUpdateOrFail((int) $replacesAssetId)
                : null;
            if ($previous) {
                abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Only idle media assets can be replaced.');
                abort_if(
                    $this->repository->hasReplacementVersion($previous->id),
                    409,
                    'This media asset already has a newer replacement version.'
                );
                abort_if(
                    $this->repository->hasActiveMultipartReplacementSession($previous->id),
                    409,
                    'A replacement upload is already in progress for this media asset.'
                );
            }

            $asset = $this->repository->createAsset([
                'replaces_asset_id' => $previous?->id,
                'version' => $previous ? ((int) $previous->version + 1) : 1,
                'is_active_version' => $previous === null,
                'uploaded_by' => $actor->getKey(),
                'category' => $category,
                'disk' => $providerKey,
                'processing_provider' => $providerKey,
                'original_name' => $name,
                'display_name' => $displayName,
                'mime_type' => $data['mime_type'] ?? 'application/octet-stream',
                'extension' => $extension,
                'size_bytes' => (int) $data['size_bytes'],
                'sha256' => isset($data['sha256']) ? strtolower((string) $data['sha256']) : null,
                'status' => 'uploading',
                'upload_status' => 'uploading',
                'quality_status' => 'pending_inspection',
            ]);

            $session = $this->repository->createSession([
                'id' => (string) Str::uuid(),
                'media_asset_id' => $asset->id,
                'replaces_asset_id' => $previous?->id,
                'user_id' => $actor->getKey(),
                'provider' => $providerKey,
                'category' => $category,
                'original_name' => $name,
                'display_name' => $displayName,
                'mime_type' => $data['mime_type'] ?? 'application/octet-stream',
                'extension' => $extension,
                'total_size' => (int) $data['size_bytes'],
                'chunk_size' => max(1, (int) ceil(((int) $data['size_bytes']) / $partCount)),
                'chunk_count' => $partCount,
                'uploaded_chunks' => [],
                'expected_sha256' => isset($data['sha256']) ? strtolower((string) $data['sha256']) : null,
                'status' => 'uploading',
                'expires_at' => now()->addHours(4),
            ]);

            return [$asset, $session];
        }, 3);

        try {
            $authorization = $provider->authorizeUpload($asset, $partCount);
        } catch (\Throwable) {
            DB::transaction(function () use ($asset, $session): void {
                $session->forceFill(['status' => 'failed'])->save();
                $asset->forceFill([
                    'status' => 'failed',
                    'upload_status' => 'failed',
                    'failure_code' => 'multipart_init_failed',
                ])->save();
            }, 3);

            return response()->json(['message' => 'Failed to initialize multipart upload with storage provider.'], 502);
        }

        $uploadId = (string) ($authorization['upload_id'] ?? '');
        try {
            DB::transaction(function () use ($asset, $session, $authorization, $uploadId): void {
                $asset->forceFill([
                    'source_path' => $authorization['key'] ?? null,
                    'provider_video_id' => $uploadId !== '' ? $uploadId : null,
                ])->save();
                $session->forceFill([
                    'provider_video_id' => $uploadId !== '' ? $uploadId : null,
                ])->save();
            }, 3);
        } catch (\Throwable $exception) {
            if ($uploadId !== '') {
                try {
                    $provider->abortMultipartUpload($asset, $uploadId);
                } catch (\Throwable) {
                }
            }
            throw $exception;
        }

        $this->audit->record($actor, 'media.multipart.initiated', 'media_asset', $asset->id, null, [
            'provider' => $providerKey,
            'session_id' => $session->id,
            'part_count' => $partCount,
        ]);

        return response()->json([
            'data' => [
                'asset_id' => $asset->id,
                'session_id' => $session->id,
                'provider' => $providerKey,
                'expires_at' => $session->expires_at?->toIso8601String(),
                ...$authorization,
            ],
        ], 201);
    }

    public function completeMultipartUpload(User $actor, MediaAsset $asset, array $data): JsonResponse
    {
        $providerKey = $data['provider'] ?? ($asset->processing_provider ?: $asset->disk);
        $provider = $this->providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart completion is only supported for S3/R2 providers.');

        $claim = DB::transaction(function () use ($actor, $asset, $data, $providerKey): array {
            $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
            abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This asset is being permanently deleted.');

            $session = $this->repository->findMultipartSessionForUpdate(
                $lockedAsset->id,
                $providerKey,
                $data['upload_session_id'] ?? null
            );
            abort_if(! $session, 404, 'Matching multipart upload session not found.');

            $isOwner = (int) $session->user_id === (int) $actor->getKey()
                || (int) $lockedAsset->uploaded_by === (int) $actor->getKey()
                || ExplicitPermission::allows($actor, Permissions::MEDIA_PROCESSING_MANAGE);
            abort_unless($isOwner, 403, 'You do not own this upload session.');

            if ($session->provider_video_id && ! hash_equals((string) $session->provider_video_id, (string) $data['upload_id'])) {
                abort(409, 'The multipart upload ID does not match the authorized upload session.');
            }

            if ($session->status === 'completed') {
                return ['state' => 'already_completed', 'asset' => $lockedAsset, 'session' => $session];
            }

            if ($session->status === 'completing' && $session->completion_lease_expires_at && $session->completion_lease_expires_at->isFuture()) {
                abort(409, 'Upload completion is already in progress.');
            }

            if ($session->expires_at && $session->expires_at->isPast()) {
                return ['state' => 'expired', 'asset' => $lockedAsset, 'session' => $session];
            }

            abort_unless(in_array($session->status, ['uploading', 'completing'], true), 409, 'Upload session is no longer active.');
            abort_unless(count($data['parts']) === (int) $session->chunk_count, 422, 'Uploaded part count does not match the initialized session.');

            $token = (string) Str::uuid();
            $session->forceFill([
                'status' => 'completing',
                'completion_token' => $token,
                'completion_lease_expires_at' => now()->addMinutes(15),
            ])->save();

            return ['state' => 'claimed', 'asset' => $lockedAsset, 'session' => $session, 'token' => $token];
        }, 3);

        /** @var MediaAsset $lockedAsset */
        $lockedAsset = $claim['asset'];
        /** @var MediaUploadSession $session */
        $session = $claim['session'];

        if ($claim['state'] === 'already_completed') {
            return response()->json([
                'data' => [
                    'asset_id' => $lockedAsset->id,
                    'status' => $lockedAsset->status,
                    'processing_job_id' => $session->completion_job_id,
                    'idempotent' => true,
                ],
            ]);
        }

        if ($claim['state'] === 'expired') {
            try {
                $provider->abortMultipartUpload($lockedAsset, (string) $data['upload_id']);
            } catch (\Throwable) {
            }
            DB::transaction(function () use ($lockedAsset, $session): void {
                $session->forceFill(['status' => 'expired'])->save();
                $lockedAsset->forceFill([
                    'status' => 'failed',
                    'upload_status' => 'expired',
                    'failure_code' => 'upload_authorization_expired',
                ])->save();
            }, 3);

            return response()->json(['message' => 'Upload session has expired.'], 410);
        }

        try {
            $completed = $provider->completeMultipartUpload($lockedAsset, $data['upload_id'], $data['parts']);
            $verified = $provider->verifyCompletedObject($lockedAsset);
        } catch (\Throwable) {
            try {
                $verified = $provider->verifyCompletedObject($lockedAsset);
                $completed = ['etag' => $verified['etag'] ?? ''];
            } catch (\Throwable) {
                DB::transaction(function () use ($session, $claim): void {
                    $owned = $this->repository->findClaimedSessionByTokenForUpdate($session->id, $claim['token']);
                    if (! $owned) {
                        return;
                    }
                    $owned->forceFill(['completion_token' => null, 'completion_lease_expires_at' => now()])->save();
                }, 3);

                return response()->json(['message' => 'Multipart upload completion failed at object storage.'], 502);
            }
        }

        $actualLength = (int) ($verified['content_length'] ?? 0);
        if ($actualLength <= 0 || ($session->total_size > 0 && $actualLength !== (int) $session->total_size)) {
            $this->failCompletedObject($provider, $lockedAsset, $session, $claim['token'], 'size_mismatch');

            return response()->json(['message' => 'Uploaded object size does not match the initialized upload session.'], 422);
        }

        if ($session->expected_sha256) {
            $digest = (string) ($verified['checksum_sha256'] ?? '');
            $digestHex = $digest !== '' ? bin2hex(base64_decode($digest, true) ?: '') : '';
            if (strtoupper((string) ($verified['checksum_type'] ?? '')) !== 'FULL_OBJECT') {
                try {
                    $digestHex = $provider->calculateObjectSha256($lockedAsset);
                } catch (\Throwable) {
                    DB::transaction(function () use ($session, $claim): void {
                        $owned = $this->repository->findClaimedSessionByTokenForUpdate($session->id, $claim['token']);
                        if (! $owned) {
                            return;
                        }
                        $owned->forceFill([
                            'completion_token' => null,
                            'completion_lease_expires_at' => now(),
                        ])->save();
                    }, 3);

                    return response()->json(['message' => 'Unable to verify the stored object checksum; retry completion.'], 503);
                }
            }
            if (! hash_equals(strtolower((string) $session->expected_sha256), $digestHex)) {
                $this->failCompletedObject($provider, $lockedAsset, $session, $claim['token'], 'checksum_mismatch');

                return response()->json(['message' => 'Stored object SHA-256 does not match the expected checksum.'], 422);
            }
        }

        if (! empty($data['expected_etag'])) {
            $normExpected = trim((string) $data['expected_etag'], '"');
            $normActual = trim((string) ($verified['etag'] ?? ''), '"');
            if ($normActual === '' || ! hash_equals($normExpected, $normActual)) {
                $this->failCompletedObject($provider, $lockedAsset, $session, $claim['token'], 'etag_mismatch');

                return response()->json(['message' => 'Uploaded object checksum/ETag verification failed.'], 422);
            }
        }

        $job = DB::transaction(function () use ($lockedAsset, $session, $claim, $providerKey, $actualLength): MediaProcessingJob {
            $currentAsset = $this->repository->findAssetForUpdateOrFail($lockedAsset->id);
            abort_if($currentAsset->purging_at !== null || $currentAsset->deletion_state === 'deleting', 409);
            $owned = $this->repository->findClaimedSessionByTokenForUpdate($session->id, $claim['token'], 'completing');
            abort_unless(
                $owned && (int) $owned->media_asset_id === (int) $lockedAsset->id
                && $owned->provider === $providerKey && $owned->provider_video_id === $session->provider_video_id,
                409,
                'Upload completion ownership has changed.'
            );
            $currentAsset->forceFill([
                'disk' => $providerKey,
                'processing_provider' => $providerKey,
                'size_bytes' => $actualLength,
                'status' => 'queued',
                'upload_status' => 'uploaded',
                'failure_code' => null,
            ])->save();

            $job = $this->repository->createProcessingJob([
                'media_asset_id' => $lockedAsset->id,
                'multipart_session_id' => $owned->id,
                'type' => 'transcode',
                'status' => 'queued',
                'priority' => 100,
                'attempts' => 0,
                'max_attempts' => 3,
                'idempotency_key' => hash('sha256', 'multipart:'.$owned->id),
            ]);
            $owned->forceFill([
                'status' => 'completed',
                'completion_job_id' => $job->id,
                'completion_token' => null,
                'completion_lease_expires_at' => null,
            ])->save();

            return $job;
        }, 3);

        $published = $this->events->publish('media.transcode.requested', [
            'media_asset_id' => $lockedAsset->id,
            'job_id' => $job->id,
            'priority' => 100,
        ], 'media-job-'.$job->id, 100);

        if (! $published) {
            $job->forceFill([
                'status' => 'failed',
                'failure_code' => 'queue_unavailable',
                'completed_at' => now(),
            ])->save();
            $lockedAsset->forceFill([
                'status' => 'failed',
                'failure_code' => 'queue_unavailable',
            ])->save();
        }

        $this->audit->record($actor, 'media.multipart.completed', 'media_asset', $lockedAsset->id, null, [
            'provider' => $providerKey,
            'session_id' => $session->id,
            'size_bytes' => $actualLength,
            'etag' => $verified['etag'] ?? null,
            'job_id' => $job->id,
            'queued' => $published,
        ]);

        return response()->json([
            'data' => [
                'asset_id' => $lockedAsset->id,
                'status' => $lockedAsset->status,
                'processing_job_id' => $job->id,
                'queued' => $published,
                'completion' => $completed,
                'verified' => $verified,
            ],
        ]);
    }

    public function abortMultipartUpload(User $actor, MediaAsset $asset, array $data): JsonResponse
    {
        $providerKey = $data['provider'] ?? ($asset->processing_provider ?: $asset->disk);
        $provider = $this->providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart abort is only supported for S3/R2 providers.');

        $claim = DB::transaction(function () use ($actor, $asset, $data, $providerKey): array {
            $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
            $session = $this->repository->findMultipartSessionForUpdate(
                $lockedAsset->id,
                $providerKey,
                $data['upload_session_id'] ?? null
            );
            abort_if(! $session, 404, 'Matching multipart upload session not found.');

            $isOwner = (int) $session->user_id === (int) $actor->getKey()
                || (int) $lockedAsset->uploaded_by === (int) $actor->getKey()
                || ExplicitPermission::allows($actor, Permissions::MEDIA_PROCESSING_MANAGE);
            abort_unless($isOwner, 403, 'You do not own this upload session.');

            if ($session->provider_video_id && ! hash_equals((string) $session->provider_video_id, (string) $data['upload_id'])) {
                abort(409, 'The multipart upload ID does not match the authorized upload session.');
            }

            abort_unless(in_array($session->status, ['uploading', 'cancelled'], true), 409, 'Upload completion is in progress or already completed.');

            $wasUploading = $session->status === 'uploading';
            if ($wasUploading) {
                $session->forceFill(['status' => 'cancelled'])->save();
            }

            return [$session, $wasUploading];
        }, 3);
        [$session, $wasUploading] = $claim;

        if ($wasUploading) {
            try {
                $provider->abortMultipartUpload($asset, $data['upload_id']);
            } catch (\Throwable $exception) {
                $this->repository->revertCancelledSessionToUploading($session->id);
                throw $exception;
            }
            DB::transaction(function () use ($asset, $session): void {
                $session->forceFill(['status' => 'cancelled'])->save();
                $asset->forceFill([
                    'status' => 'failed',
                    'upload_status' => 'cancelled',
                    'failure_code' => 'upload_cancelled',
                ])->save();
            }, 3);
        }

        $this->audit->record($actor, 'media.multipart.aborted', 'media_asset', $asset->id, null, [
            'provider' => $providerKey,
            'session_id' => $session->id,
        ]);

        return response()->json(['data' => ['asset_id' => $asset->id, 'aborted' => true]]);
    }

    public function probeProvider(string $provider): array
    {
        if ($provider === 'bunny') {
            return $this->bunny->probeConnection();
        }

        return [
            'provider' => $provider,
            'configured' => $provider === 'local' ? true : filled(config("filesystems.disks.{$provider}.bucket")),
            'checked_at' => now('UTC')->toIso8601String(),
        ];
    }

    private function failCompletedObject(S3MediaProvider $provider, MediaAsset $asset, MediaUploadSession $session, string $token, string $code): void
    {
        DB::transaction(function () use ($asset, $session, $token, $code): void {
            $this->repository->findAssetForUpdateOrFail($asset->id);
            $owned = $this->repository->findClaimedSessionByTokenForUpdate($session->id, $token, 'completing');
            abort_unless($owned, 409, 'Upload completion ownership has changed.');
            $owned->forceFill(['status' => 'failed', 'completion_token' => null, 'completion_lease_expires_at' => null])->save();
            $this->repository->markAssetFailed($asset->id, $code);
        }, 3);

        try {
            $provider->deleteVideo($asset);
        } catch (\Throwable) {
        }
    }
}
