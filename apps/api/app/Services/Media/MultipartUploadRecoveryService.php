<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Services\Media\MediaQueueDispatcher;
use App\Support\Operations\OperationsEventLogger;
use App\Support\Rbac\AdminAuditLogger;
use Aws\S3\Exception\S3Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reconciles interrupted or expired S3/R2 multipart upload sessions against object storage.
 */
final class MultipartUploadRecoveryService
{
    public function __construct(
        private readonly MediaProviderManager $providers,
        private readonly AdminAuditLogger $audit,
        private readonly OperationsEventLogger $operationsLogger,
    ) {}

    /**
     * Recover S3/R2 sessions stuck in `completing` with an expired or missing lease.
     *
     * @return array{completed: int, released: int, failed: int, expired: int, skipped: int}
     */
    public function recoverInterrupted(int $limit = 100): array
    {
        $summary = ['completed' => 0, 'released' => 0, 'failed' => 0, 'expired' => 0, 'skipped' => 0];

        if (! Schema::hasTable('media_upload_sessions') || ! Schema::hasTable('media_assets')) {
            return $summary;
        }

        $candidates = MediaUploadSession::query()
            ->whereIn('provider', ['s3', 'r2'])
            ->where('status', 'completing')
            ->where(function ($query): void {
                $query->whereNull('completion_lease_expires_at')
                    ->orWhere('completion_lease_expires_at', '<=', now());
            })
            ->orderBy('updated_at')
            ->limit(max(1, $limit))
            ->get();

        foreach ($candidates as $candidate) {
            $outcome = $this->reconcileSession($candidate, false);
            $summary[$outcome] = ($summary[$outcome] ?? 0) + 1;
        }

        return $summary;
    }

    /**
     * Reconcile an expired S3/R2 upload session before cleaning up remote objects.
     */
    public function reconcileExpiredSession(MediaUploadSession $session): string
    {
        return $this->reconcileSession($session, true);
    }

    private function reconcileSession(MediaUploadSession $candidate, bool $requireExpired): string
    {
        $claim = $this->claimSession($candidate, $requireExpired);
        if ($claim === null) {
            return 'skipped';
        }

        /** @var MediaUploadSession $session */
        $session = $claim['session'];
        /** @var MediaAsset|null $asset */
        $asset = $claim['asset'];
        $token = $claim['token'];
        $previousStatus = $claim['previous_status'];

        if (! $asset) {
            $this->markExpiredWithoutAsset($session, $token);

            return 'expired';
        }

        try {
            $provider = $this->providers->for((string) $session->provider);
        } catch (\Throwable $exception) {
            Log::warning('Multipart recovery could not resolve media provider.', [
                'session_id' => $session->id,
                'provider' => $session->provider,
                'exception' => $exception::class,
            ]);
            $this->releaseLease($session->id, $token, $previousStatus);

            return 'skipped';
        }

        if (! $provider instanceof S3MediaProvider) {
            $this->releaseLease($session->id, $token, $previousStatus);

            return 'skipped';
        }

        try {
            $verified = $provider->verifyCompletedObject($asset);
        } catch (\Throwable $exception) {
            if ($this->isNotFoundError($exception)) {
                return $this->handleMissingObject($provider, $asset, $session, $token, $previousStatus);
            }

            Log::warning('Multipart recovery headObject probe failed transiently.', [
                'session_id' => $session->id,
                'asset_id' => $asset->id,
                'exception' => $exception::class,
            ]);
            $this->releaseLease($session->id, $token, $previousStatus);

            return 'skipped';
        }

        $actualLength = (int) ($verified['content_length'] ?? 0);
        if ($actualLength <= 0 || ((int) $session->total_size > 0 && $actualLength !== (int) $session->total_size)) {
            return $this->failInvalidSession($provider, $asset, $session, $token, 'size_mismatch', [
                'expected_size' => (int) $session->total_size,
                'actual_size' => $actualLength,
            ]);
        }

        if ($session->expected_sha256) {
            $checksumResult = $this->verifyChecksum($provider, $asset, $session, $verified);
            if ($checksumResult === 'retry') {
                $this->releaseLease($session->id, $token, $previousStatus);

                return 'skipped';
            }
            if ($checksumResult === 'mismatch') {
                return $this->failInvalidSession($provider, $asset, $session, $token, 'checksum_mismatch');
            }
        }

        return $this->completeValidSession($asset, $session, $token, $actualLength, $verified);
    }

    /**
     * @return array{session: MediaUploadSession, asset: ?MediaAsset, token: string, previous_status: string}|null
     */
    private function claimSession(MediaUploadSession $candidate, bool $requireExpired): ?array
    {
        return DB::transaction(function () use ($candidate, $requireExpired): ?array {
            $locked = MediaUploadSession::query()->whereKey($candidate->id)->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->provider, ['s3', 'r2'], true)) {
                return null;
            }

            if ($locked->completion_lease_expires_at && $locked->completion_lease_expires_at->isFuture()) {
                return null;
            }

            $eligibleStatuses = $requireExpired
                ? ['uploading', 'assembling', 'completing', 'failed', 'cleaning']
                : ['completing'];

            if (! in_array($locked->status, $eligibleStatuses, true)) {
                return null;
            }

            if ($requireExpired && (! $locked->expires_at || ! $locked->expires_at->isPast())) {
                return null;
            }

            $asset = MediaAsset::query()->whereKey($locked->media_asset_id)->lockForUpdate()->first();
            if ($asset && ($asset->purging_at !== null || $asset->deletion_state === 'deleting')) {
                return null;
            }

            $previousStatus = (string) $locked->status;
            $token = (string) Str::uuid();
            $locked->forceFill([
                'status' => 'completing',
                'completion_token' => $token,
                'completion_lease_expires_at' => now()->addMinutes(10),
            ])->save();

            return [
                'session' => $locked,
                'asset' => $asset,
                'token' => $token,
                'previous_status' => $previousStatus,
            ];
        }, 3);
    }

    /**
     * @param  array{content_length: int, etag: string, content_type: string, checksum_sha256: string, checksum_type: string}  $verified
     */
    private function verifyChecksum(S3MediaProvider $provider, MediaAsset $asset, MediaUploadSession $session, array $verified): string
    {
        $digest = (string) ($verified['checksum_sha256'] ?? '');
        $digestHex = $digest !== '' ? bin2hex(base64_decode($digest, true) ?: '') : '';

        if (strtoupper((string) ($verified['checksum_type'] ?? '')) !== 'FULL_OBJECT') {
            try {
                $digestHex = $provider->calculateObjectSha256($asset);
            } catch (\Throwable $exception) {
                Log::warning('Multipart recovery checksum calculation failed transiently.', [
                    'session_id' => $session->id,
                    'asset_id' => $asset->id,
                    'exception' => $exception::class,
                ]);

                return 'retry';
            }
        }

        if ($digestHex === '' || ! hash_equals(strtolower((string) $session->expected_sha256), strtolower($digestHex))) {
            return 'mismatch';
        }

        return 'valid';
    }

    /**
     * @param  array{content_length: int, etag: string, content_type: string, checksum_sha256: string, checksum_type: string}  $verified
     */
    private function completeValidSession(
        MediaAsset $asset,
        MediaUploadSession $session,
        string $token,
        int $actualLength,
        array $verified,
    ): string {
        $result = DB::transaction(function () use ($asset, $session, $token, $actualLength): ?array {
            $currentAsset = MediaAsset::query()->lockForUpdate()->find($asset->id);
            if (! $currentAsset || $currentAsset->purging_at !== null || $currentAsset->deletion_state === 'deleting') {
                return null;
            }

            $owned = MediaUploadSession::query()
                ->whereKey($session->id)
                ->where('completion_token', $token)
                ->where('status', 'completing')
                ->lockForUpdate()
                ->first();

            if (! $owned) {
                return null;
            }

            $currentAsset->forceFill([
                'disk' => $owned->provider,
                'processing_provider' => $owned->provider,
                'size_bytes' => $actualLength,
                'status' => 'queued',
                'upload_status' => 'uploaded',
                'failure_code' => null,
            ])->save();

            $idempotencyKey = hash('sha256', 'multipart:'.$owned->id);
            $job = MediaProcessingJob::query()
                ->where(function ($query) use ($owned, $idempotencyKey): void {
                    $query->where('multipart_session_id', $owned->id)
                        ->orWhere('idempotency_key', $idempotencyKey);
                })
                ->lockForUpdate()
                ->first();

            $shouldPublish = false;
            if (! $job) {
                $job = MediaProcessingJob::query()->create([
                    'media_asset_id' => $currentAsset->id,
                    'multipart_session_id' => $owned->id,
                    'type' => 'transcode',
                    'status' => 'queued',
                    'priority' => 100,
                    'attempts' => 0,
                    'max_attempts' => 3,
                    'idempotency_key' => $idempotencyKey,
                ]);
                $shouldPublish = true;
            } elseif ($job->status === 'queued') {
                $shouldPublish = true;
            }

            $owned->forceFill([
                'status' => 'completed',
                'completion_job_id' => $job->id,
                'completion_token' => null,
                'completion_lease_expires_at' => null,
            ])->save();

            return ['job' => $job, 'should_publish' => $shouldPublish, 'asset' => $currentAsset];
        }, 3);

        if ($result === null) {
            return 'skipped';
        }

        /** @var MediaProcessingJob $job */
        $job = $result['job'];
        /** @var MediaAsset $currentAsset */
        $currentAsset = $result['asset'];
        $published = false;

        if ($result['should_publish']) {
            $priority = max(1, min(255, (int) ($job->priority ?? 100)));
            $published = MediaQueueDispatcher::publish(
                'media.transcode.requested',
                [
                    'media_asset_id' => $currentAsset->id,
                    'job_id' => $job->id,
                    'priority' => $priority,
                ],
                'media-job-'.$job->id,
                $priority,
            );

            if (! $published) {
                DB::transaction(function () use ($job, $currentAsset): void {
                    MediaProcessingJob::query()->whereKey($job->id)->where('status', 'queued')->update([
                        'status' => 'failed',
                        'failure_code' => 'queue_unavailable',
                        'completed_at' => now(),
                    ]);
                    MediaAsset::query()->whereKey($currentAsset->id)->where('status', 'queued')->update([
                        'status' => 'failed',
                        'failure_code' => 'queue_unavailable',
                    ]);
                }, 3);
                $this->operationsLogger->record('media.job.recovery_failed');
            } else {
                $this->operationsLogger->record('media.job.recovered');
            }
        }

        $this->audit->record(null, 'media.multipart.recovered', 'media_asset', $currentAsset->id, null, [
            'provider' => $session->provider,
            'session_id' => $session->id,
            'size_bytes' => $actualLength,
            'etag' => $verified['etag'] ?? null,
            'job_id' => $job->id,
            'queued' => $published,
        ]);

        return 'completed';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function failInvalidSession(
        S3MediaProvider $provider,
        MediaAsset $asset,
        MediaUploadSession $session,
        string $token,
        string $failureCode,
        array $context = [],
    ): string {
        $hasActiveJobs = $asset->processingJobs()->whereIn('status', ['queued', 'processing'])->exists();
        if (! $hasActiveJobs) {
            try {
                $provider->deleteVideo($asset);
            } catch (\Throwable $exception) {
                Log::warning('Multipart recovery failed to delete invalid object.', [
                    'session_id' => $session->id,
                    'asset_id' => $asset->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        if ($session->provider_video_id) {
            try {
                $provider->abortMultipartUpload($asset, (string) $session->provider_video_id);
            } catch (\Throwable) {
            }
        }

        $isExpired = $session->expires_at && $session->expires_at->isPast();
        $sessionStatus = $isExpired ? 'expired' : 'failed';

        DB::transaction(function () use ($asset, $session, $token, $sessionStatus, $failureCode): void {
            $owned = MediaUploadSession::query()
                ->whereKey($session->id)
                ->where('completion_token', $token)
                ->lockForUpdate()
                ->first();
            if (! $owned) {
                return;
            }
            $owned->forceFill([
                'status' => $sessionStatus,
                'completion_token' => null,
                'completion_lease_expires_at' => null,
            ])->save();

            MediaAsset::query()->whereKey($asset->id)->update([
                'status' => 'failed',
                'upload_status' => $sessionStatus,
                'failure_code' => $failureCode,
            ]);
        }, 3);

        $this->operationsLogger->record('media.job.recovery_failed');
        $this->audit->record(null, 'media.multipart.recovery_failed', 'media_asset', $asset->id, null, array_merge([
            'provider' => $session->provider,
            'session_id' => $session->id,
            'failure_code' => $failureCode,
            'session_status' => $sessionStatus,
        ], $context), 'failure');

        return $sessionStatus;
    }

    private function handleMissingObject(
        S3MediaProvider $provider,
        MediaAsset $asset,
        MediaUploadSession $session,
        string $token,
        string $previousStatus,
    ): string {
        $isExpired = $session->expires_at && $session->expires_at->isPast();
        if (! $isExpired) {
            $restoredStatus = $previousStatus === 'completing' ? 'uploading' : $previousStatus;
            $this->releaseLease($session->id, $token, $restoredStatus);

            return 'released';
        }

        if ($session->provider_video_id) {
            try {
                $provider->abortMultipartUpload($asset, (string) $session->provider_video_id);
            } catch (\Throwable $exception) {
                Log::warning('Multipart recovery failed to abort expired multipart upload.', [
                    'session_id' => $session->id,
                    'asset_id' => $asset->id,
                    'exception' => $exception::class,
                ]);
                $this->releaseLease($session->id, $token, $previousStatus);

                return 'skipped';
            }
        }

        DB::transaction(function () use ($asset, $session, $token): void {
            $owned = MediaUploadSession::query()
                ->whereKey($session->id)
                ->where('completion_token', $token)
                ->lockForUpdate()
                ->first();
            if (! $owned) {
                return;
            }
            $owned->forceFill([
                'status' => 'expired',
                'completion_token' => null,
                'completion_lease_expires_at' => null,
            ])->save();

            $lockedAsset = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->first();
            if ($lockedAsset) {
                $lockedAsset->forceFill([
                    'status' => 'failed',
                    'upload_status' => 'expired',
                    'failure_code' => 'upload_authorization_expired',
                ])->save();
                $lockedAsset->processingJobs()->whereIn('status', ['queued', 'processing'])->update([
                    'status' => 'failed',
                    'failure_code' => 'upload_authorization_expired',
                    'completed_at' => now(),
                ]);
            }
        }, 3);

        $this->audit->record(null, 'media.multipart.expired', 'media_asset', $asset->id, null, [
            'provider' => $session->provider,
            'session_id' => $session->id,
            'failure_code' => 'upload_authorization_expired',
        ]);

        return 'expired';
    }

    private function markExpiredWithoutAsset(MediaUploadSession $session, string $token): void
    {
        DB::transaction(function () use ($session, $token): void {
            MediaUploadSession::query()
                ->whereKey($session->id)
                ->where('completion_token', $token)
                ->lockForUpdate()
                ->update([
                    'status' => 'expired',
                    'completion_token' => null,
                    'completion_lease_expires_at' => null,
                ]);
        }, 3);
    }

    private function releaseLease(string $sessionId, string $token, string $status): void
    {
        DB::transaction(function () use ($sessionId, $token, $status): void {
            MediaUploadSession::query()
                ->whereKey($sessionId)
                ->where('completion_token', $token)
                ->lockForUpdate()
                ->update([
                    'status' => $status,
                    'completion_token' => null,
                    'completion_lease_expires_at' => null,
                ]);
        }, 3);
    }

    private function isNotFoundError(\Throwable $exception): bool
    {
        if ($exception instanceof RuntimeException && $exception->getPrevious() instanceof S3Exception) {
            return true;
        }

        if ($exception instanceof S3Exception) {
            return $exception->getStatusCode() === 404
                || in_array($exception->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true);
        }

        return false;
    }
}
