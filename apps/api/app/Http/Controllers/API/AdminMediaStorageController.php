<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Services\EventPublisher;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\MediaProviderManager;
use App\Services\Media\S3MediaProvider;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminMediaStorageController extends Controller
{
    public function beginMultipartUpload(
        Request $request,
        MediaProviderManager $providers,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'original_name' => ['required', 'string', 'max:255'],
            'mime_type' => ['sometimes', 'string', 'max:127'],
            'size_bytes' => ['required', 'integer', 'min:1'],
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'part_count' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'category' => ['sometimes', 'string', 'in:video,trailer,teaser,bonus,movie,episode'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sha256' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'replaces_asset_id' => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
        ]);

        $providerKey = $data['provider'] ?? 's3';
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart upload is only supported for S3/R2 storage providers.');

        $partCount = (int) ($data['part_count'] ?? 1);
        $name = basename((string) $data['original_name']);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $category = $data['category'] ?? 'video';
        $displayName = $data['display_name'] ?? $name;
        $replacesAssetId = $data['replaces_asset_id'] ?? null;

        if ($replacesAssetId !== null) {
            abort_unless(ExplicitPermission::allows($request->user(), 'media.update'), 403);
        }

        [$asset, $session] = DB::transaction(function () use ($request, $providerKey, $name, $extension, $data, $partCount, $category, $displayName, $replacesAssetId): array {
            $previous = $replacesAssetId !== null
                ? MediaAsset::query()->whereKey($replacesAssetId)->lockForUpdate()->firstOrFail()
                : null;
            if ($previous) {
                abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Only idle media assets can be replaced.');
                abort_if(
                    MediaAsset::withTrashed()->where('replaces_asset_id', $previous->id)->exists(),
                    409,
                    'This media asset already has a newer replacement version.'
                );
                abort_if(
                    MediaUploadSession::query()
                        ->where('replaces_asset_id', $previous->id)
                        ->whereIn('status', ['uploading', 'completing'])
                        ->where('expires_at', '>', now())
                        ->exists(),
                    409,
                    'A replacement upload is already in progress for this media asset.'
                );
            }

            $asset = MediaAsset::query()->create([
                'replaces_asset_id' => $previous?->id,
                'version' => $previous ? ((int) $previous->version + 1) : 1,
                'is_active_version' => $previous === null,
                'uploaded_by' => $request->user()->getKey(),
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

            $session = MediaUploadSession::query()->create([
                'id' => (string) Str::uuid(),
                'media_asset_id' => $asset->id,
                'replaces_asset_id' => $previous?->id,
                'user_id' => $request->user()->getKey(),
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
        } catch (\Throwable $exception) {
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

        $audit->record($request->user(), 'media.multipart.initiated', 'media_asset', $asset->id, null, [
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

    public function completeMultipartUpload(
        Request $request,
        MediaAsset $asset,
        MediaProviderManager $providers,
        EventPublisher $events,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'upload_session_id' => ['sometimes', 'string', 'max:64'],
            'upload_id' => ['required', 'string', 'max:512'],
            'parts' => ['required', 'array', 'min:1', 'max:1000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['required', 'string', 'max:255'],
            'expected_etag' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $providerKey = $data['provider'] ?? ($asset->processing_provider ?: $asset->disk);
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart completion is only supported for S3/R2 providers.');

        $claim = DB::transaction(function () use ($request, $asset, $data, $providerKey): array {
            $lockedAsset = MediaAsset::query()->lockForUpdate()->findOrFail($asset->id);
            abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This asset is being permanently deleted.');

            $sessionQuery = MediaUploadSession::query()
                ->where('media_asset_id', $lockedAsset->id)
                ->where('provider', $providerKey)
                ->lockForUpdate();

            if (! empty($data['upload_session_id'])) {
                $sessionQuery->where('id', $data['upload_session_id']);
            } else {
                $sessionQuery->latest('created_at');
            }

            $session = $sessionQuery->first();
            abort_if(! $session, 404, 'Matching multipart upload session not found.');

            $isOwner = (int) $session->user_id === (int) $request->user()->getKey()
                || (int) $lockedAsset->uploaded_by === (int) $request->user()->getKey()
                || ExplicitPermission::allows($request->user(), 'media.processing.manage');
            abort_unless($isOwner, 403, 'You do not own this upload session.');

            if ($session->provider_video_id && ! hash_equals((string) $session->provider_video_id, (string) $data['upload_id'])) {
                abort(409, 'The multipart upload ID does not match the authorized upload session.');
            }

            if ($session->status === 'completed') {
                return ['state' => 'already_completed', 'asset' => $lockedAsset, 'session' => $session];
            }

            if ($session->status === 'completing' && $session->completion_lease_expires_at
                && $session->completion_lease_expires_at->isFuture()) {
                abort(409, 'Upload completion is already in progress.');
            }

            if ($session->expires_at && $session->expires_at->isPast()) {
                return ['state' => 'expired', 'asset' => $lockedAsset, 'session' => $session];
            }

            abort_unless(in_array($session->status, ['uploading', 'completing'], true), 409, 'Upload session is no longer active.');
            abort_unless(count($data['parts']) === (int) $session->chunk_count, 422, 'Uploaded part count does not match the initialized session.');

            $token = (string) Str::uuid();
            $session->forceFill(['status' => 'completing', 'completion_token' => $token,
                'completion_lease_expires_at' => now()->addMinutes(15)])->save();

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

        // Phase 2: External S3/R2 completion & verification outside any DB lock.
        try {
            $completed = $provider->completeMultipartUpload($lockedAsset, $data['upload_id'], $data['parts']);
            $verified = $provider->verifyCompletedObject($lockedAsset);
        } catch (\Throwable $exception) {
            // Recover interrupted completion if S3 already closed the multipart upload on a prior attempt.
            try {
                $verified = $provider->verifyCompletedObject($lockedAsset);
                $completed = ['etag' => $verified['etag'] ?? ''];
            } catch (\Throwable) {
                DB::transaction(function () use ($lockedAsset, $session, $claim): void {
                    $owned = MediaUploadSession::query()->whereKey($session->id)->where('completion_token', $claim['token'])->lockForUpdate()->first();
                    if (! $owned) return;
                    // Remote completion may have succeeded while HEAD is temporarily
                    // unavailable. Release the lease so the same session can recover.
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

        // Multipart ETags are not content SHA-256 digests. Only a provider-reported
        // full-object checksum may satisfy a caller-supplied SHA-256 expectation.
        if ($session->expected_sha256) {
            $digest = (string) ($verified['checksum_sha256'] ?? '');
            $digestHex = $digest !== '' ? bin2hex(base64_decode($digest, true) ?: '') : '';
            if (strtoupper((string) ($verified['checksum_type'] ?? '')) !== 'FULL_OBJECT') {
                try {
                    $digestHex = $provider->calculateObjectSha256($lockedAsset);
                } catch (\Throwable) {
                    DB::transaction(function () use ($session, $claim): void {
                        $owned = MediaUploadSession::query()->whereKey($session->id)
                            ->where('completion_token', $claim['token'])
                            ->lockForUpdate()->first();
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

        // Phase 3: Commit completion & queue transcode job.
        $job = DB::transaction(function () use ($lockedAsset, $session, $claim, $providerKey, $actualLength): MediaProcessingJob {
            $currentAsset = MediaAsset::query()->lockForUpdate()->findOrFail($lockedAsset->id);
            abort_if($currentAsset->purging_at !== null || $currentAsset->deletion_state === 'deleting', 409);
            $owned = MediaUploadSession::query()->whereKey($session->id)->where('completion_token', $claim['token'])
                ->where('status', 'completing')->lockForUpdate()->first();
            abort_unless($owned && (int) $owned->media_asset_id === (int) $lockedAsset->id
                && $owned->provider === $providerKey && $owned->provider_video_id === $session->provider_video_id,
                409, 'Upload completion ownership has changed.');
            $currentAsset->forceFill([
                'disk' => $providerKey,
                'processing_provider' => $providerKey,
                'size_bytes' => $actualLength,
                'status' => 'queued',
                'upload_status' => 'uploaded',
                'failure_code' => null,
            ])->save();

            $job = MediaProcessingJob::query()->create([
                'media_asset_id' => $lockedAsset->id,
                'multipart_session_id' => $owned->id,
                'type' => 'transcode',
                'status' => 'queued',
                'priority' => 100,
                'attempts' => 0,
                'max_attempts' => 3,
                'idempotency_key' => hash('sha256', 'multipart:'.$owned->id),
            ]);
            $owned->forceFill(['status' => 'completed', 'completion_job_id' => $job->id,
                'completion_token' => null, 'completion_lease_expires_at' => null])->save();
            return $job;
        }, 3);

        $published = $events->publish('media.transcode.requested', [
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

        $audit->record($request->user(), 'media.multipart.completed', 'media_asset', $lockedAsset->id, null, [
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

    public function abortMultipartUpload(
        Request $request,
        MediaAsset $asset,
        MediaProviderManager $providers,
        AdminAuditLogger $audit
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);

        $data = $request->validate([
            'provider' => ['sometimes', 'string', 'in:s3,r2'],
            'upload_session_id' => ['sometimes', 'string', 'max:64'],
            'upload_id' => ['required', 'string', 'max:512'],
        ]);

        $providerKey = $data['provider'] ?? ($asset->processing_provider ?: $asset->disk);
        $provider = $providers->for($providerKey);
        abort_unless($provider instanceof S3MediaProvider, 422, 'Multipart abort is only supported for S3/R2 providers.');

        $claim = DB::transaction(function () use ($request, $asset, $data, $providerKey): array {
            $lockedAsset = MediaAsset::query()->lockForUpdate()->findOrFail($asset->id);
            $query = MediaUploadSession::query()
                ->where('media_asset_id', $lockedAsset->id)
                ->where('provider', $providerKey)
                ->lockForUpdate();
            if (! empty($data['upload_session_id'])) {
                $query->where('id', $data['upload_session_id']);
            } else {
                $query->latest('created_at');
            }

            $session = $query->first();
            abort_if(! $session, 404, 'Matching multipart upload session not found.');

            $isOwner = (int) $session->user_id === (int) $request->user()->getKey()
                || (int) $lockedAsset->uploaded_by === (int) $request->user()->getKey()
                || ExplicitPermission::allows($request->user(), 'media.processing.manage');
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
                MediaUploadSession::query()->whereKey($session->id)->where('status', 'cancelled')
                    ->update(['status' => 'uploading']);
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

        $audit->record($request->user(), 'media.multipart.aborted', 'media_asset', $asset->id, null, [
            'provider' => $providerKey,
            'session_id' => $session->id,
        ]);

        return response()->json(['data' => ['asset_id' => $asset->id, 'aborted' => true]]);
    }

    public function probeProvider(
        Request $request,
        BunnyStreamProvider $bunny
    ): JsonResponse {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);

        $data = $request->validate([
            'provider' => ['sometimes', 'string', 'in:bunny,local,s3,r2'],
        ]);
        $provider = $data['provider'] ?? 'bunny';

        if ($provider === 'bunny') {
            return response()->json(['data' => $bunny->probeConnection()]);
        }

        return response()->json([
            'data' => [
                'provider' => $provider,
                'configured' => $provider === 'local' ? true : filled(config("filesystems.disks.{$provider}.bucket")),
                'checked_at' => now('UTC')->toIso8601String(),
            ],
        ]);
    }

    private function failCompletedObject(S3MediaProvider $provider, MediaAsset $asset, MediaUploadSession $session, string $token, string $code): void
    {
        DB::transaction(function () use ($asset, $session, $token, $code): void {
            MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            $owned = MediaUploadSession::query()->whereKey($session->id)->where('completion_token', $token)
                ->where('status', 'completing')->lockForUpdate()->first();
            abort_unless($owned, 409, 'Upload completion ownership has changed.');
            $owned->forceFill(['status' => 'failed', 'completion_token' => null, 'completion_lease_expires_at' => null])->save();
            MediaAsset::query()->whereKey($asset->id)->update([
                'status' => 'failed', 'upload_status' => 'failed', 'failure_code' => $code,
            ]);
        }, 3);

        // A failed delete remains discoverable by the expired-upload cleanup command.
        try {
            $provider->deleteVideo($asset);
        } catch (\Throwable) {
        }
    }
}
