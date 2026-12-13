<?php

namespace App\Services\Media;

use App\Contracts\Repositories\MediaProcessingRepositoryInterface;
use App\Contracts\Services\AdminMediaProcessingServiceInterface;
use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use App\Models\User;
use App\Services\Media\MediaQueueDispatcher;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AdminMediaProcessingService implements AdminMediaProcessingServiceInterface
{
    private const MAX_SIZE = 10 * 1024 * 1024 * 1024;

    public function __construct(
        private readonly MediaProcessingRepositoryInterface $repository,
        private readonly AdminMediaSupport $support,
        private readonly BunnyMediaSynchronizationService $bunnySync,
        private readonly OrphanMediaService $orphans,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function processingJobs(array $filters): array
    {
        $assetColumns = ['id', 'original_name', 'status'];
        if (Schema::hasColumn('media_assets', 'display_name')) {
            $assetColumns[] = 'display_name';
        }
        foreach (['processing_provider', 'provider_metadata', 'provider_status'] as $column) {
            if (Schema::hasColumn('media_assets', $column)) {
                $assetColumns[] = $column;
            }
        }

        $jobs = $this->repository->paginateProcessingJobs($filters, $assetColumns, (int) ($filters['per_page'] ?? 25));

        return [
            'data' => $jobs->getCollection()->map(fn (MediaProcessingJob $job) => [
                'id' => $job->id,
                'asset_id' => $job->media_asset_id,
                'asset_name' => $job->asset?->display_name ?: $job->asset?->original_name,
                'provider' => $job->asset?->processing_provider ?: 'local',
                'provider_status' => $job->asset?->provider_status,
                'provider_metadata' => $job->asset?->provider_metadata,
                'type' => $job->type,
                'status' => $job->status,
                'stage' => $job->stage,
                'progress' => $job->progress,
                'priority' => $job->priority,
                'worker_name' => $job->worker_name,
                'attempts' => $job->attempts,
                'max_attempts' => $job->max_attempts,
                'failure_code' => $job->failure_code,
                'failure_message' => $job->failure_message,
                'created_at' => $job->created_at?->toIso8601String(),
                'started_at' => $job->started_at?->toIso8601String(),
                'completed_at' => $job->completed_at?->toIso8601String(),
            ]),
            'meta' => [
                'current_page' => $jobs->currentPage(),
                'last_page' => $jobs->lastPage(),
                'per_page' => $jobs->perPage(),
                'total' => $jobs->total(),
            ],
        ];
    }

    public function cancelProcessingJob(User $actor, MediaProcessingJob $job): array
    {
        abort_if($job->asset?->processing_provider === 'bunny', 501, 'Bunny Stream processing cannot be cancelled from this application. The provider continues encoding independently.');

        DB::transaction(function () use ($actor, $job): void {
            $locked = $this->repository->findProcessingJobForUpdateOrFail($job->id);
            abort_unless(in_array($locked->status, ['queued', 'processing'], true), 409, 'Only active processing jobs can be cancelled.');
            $asset = $this->repository->findAssetForUpdateOrFail($locked->media_asset_id);
            $before = ['status' => $locked->status];
            $locked->update([
                'status' => 'cancelled',
                'failure_code' => 'processing_cancelled',
                'failure_message' => 'Cancelled by an authorized administrator.',
                'completed_at' => now(),
            ]);
            if ($asset->status !== 'ready' && ! filled($asset->rendition_path)) {
                $asset->update(['status' => 'failed', 'failure_code' => 'processing_cancelled']);
            }
            $this->audit->record($actor, 'media.processing.cancelled', MediaProcessingJob::class, $locked->id, $before, ['status' => 'cancelled']);
        });

        return ['id' => $job->id, 'status' => 'cancelled'];
    }

    public function providerStatus(): array
    {
        $integrationSettings = app(\App\Services\Integrations\IntegrationSettingsService::class);
        $settings = [
            'enabled' => $integrationSettings->bunny('enabled'),
            'library_id' => $integrationSettings->bunny('library_id'),
            'cdn_hostname' => $integrationSettings->bunny('cdn_hostname'),
            'api_key' => $integrationSettings->bunny('api_key'),
            'read_only_api_key' => $integrationSettings->bunny('read_only_api_key'),
            'webhook_secret' => $integrationSettings->bunny('webhook_secret'),
            'token_auth_key' => $integrationSettings->bunny('token_auth_key'),
            'resolutions' => $integrationSettings->bunny('resolutions'),
            'upload_expiry_seconds' => $integrationSettings->bunny('upload_expiry_seconds'),
            'playback_token_ttl' => $integrationSettings->bunny('playback_token_ttl'),
            'preview_token_ttl' => $integrationSettings->bunny('preview_token_ttl'),
            'keep_original' => $integrationSettings->bunny('keep_original'),
            'drm_enabled' => config('media_providers.bunny.drm_enabled', false),
        ];

        return [
            'default_provider' => $integrationSettings->defaultProvider(),
            'bunny_enabled' => (bool) $settings['enabled'],
            'configured' => (bool) ($settings['enabled'] && $settings['library_id'] && $settings['api_key'] && $settings['cdn_hostname'] && $settings['token_auth_key'] && ($settings['webhook_secret'] || $settings['read_only_api_key'])),
            'library_id' => filled($settings['library_id']) ? (string) $settings['library_id'] : null,
            'cdn_hostname' => filled($settings['cdn_hostname']) ? (string) $settings['cdn_hostname'] : null,
            'api_credential_configured' => filled($settings['api_key']),
            'webhook_signing_configured' => filled($settings['webhook_secret']) || filled($settings['read_only_api_key']),
            'cdn_token_auth_configured' => filled($settings['token_auth_key']),
            'resolutions' => array_values(array_filter(array_map('trim', explode(',', (string) $settings['resolutions'])))),
            'upload_limit_bytes' => self::MAX_SIZE,
            'upload_expiry_seconds' => (int) $settings['upload_expiry_seconds'],
            'playback_token_ttl' => (int) $settings['playback_token_ttl'],
            'preview_token_ttl' => (int) $settings['preview_token_ttl'],
            'keep_original' => (bool) $settings['keep_original'],
            'drm_enabled' => (bool) $settings['drm_enabled'],
            'network_tier' => 'managed in Bunny dashboard; not reported by the current integration',
            'connection_status' => 'not_checked',
            'last_provider_status_check_at' => $this->repository->lastBunnySyncedAt(),
            'last_webhook_at' => Schema::hasTable('media_provider_webhook_events')
                ? $this->repository->lastWebhookAt('bunny')
                : null,
            'status_source' => 'admin or environment configuration; provider connectivity not checked',
        ];
    }

    public function refreshProvider(MediaAsset $asset): array
    {
        abort_unless($asset->processing_provider === 'bunny', 422, 'This media asset is not managed by Bunny Stream.');

        try {
            $updated = $this->bunnySync->synchronize($asset);
        } catch (\Throwable $exception) {
            Log::warning('Manual Bunny status refresh failed.', ['media_asset_id' => $asset->id, 'exception' => $exception::class]);

            return ['error' => true];
        }

        return ['data' => $this->support->assetPayload($updated->load(['processingJobs', 'assetTracks']))];
    }

    public function retry(User $actor, MediaAsset $asset, int $priority): array
    {
        if ($asset->processing_provider === 'bunny') {
            abort_unless(in_array($asset->status, ['failed', 'ready'], true), 409, 'Only idle or failed Bunny media assets can be re-encoded.');
            abort_unless(filled($asset->provider_video_id), 409, 'The media asset has no Bunny video identifier.');
            $providerResponse = app(BunnyStreamProvider::class)->reencodeVideo($asset);
            DB::transaction(function () use ($actor, $asset, $providerResponse): void {
                $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
                abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
                $previousStatus = $lockedAsset->status;
                $lockedAsset->forceFill([
                    'status' => 'processing',
                    'failure_code' => null,
                    'provider_status' => 'reencode_requested',
                ])->save();
                $this->audit->record(
                    $actor,
                    'media.transcode.retry_requested',
                    MediaAsset::class,
                    $lockedAsset->id,
                    ['status' => $previousStatus],
                    ['status' => 'processing', 'provider' => 'bunny', 'provider_response' => $providerResponse]
                );
            });

            return ['asset_id' => $asset->id, 'status' => 'processing', 'provider' => 'bunny', 'queue_available' => true];
        }

        $job = DB::transaction(function () use ($actor, $asset, $priority): MediaProcessingJob {
            $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
            abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
            $previous = $lockedAsset->processingJobs()->where('type', 'transcode')->latest()->lockForUpdate()->firstOrFail();
            abort_unless($previous->status === 'failed', 409, 'The latest processing attempt is not failed.');
            $hasActiveJob = $lockedAsset->processingJobs()
                ->where('type', 'transcode')
                ->whereIn('status', ['queued', 'processing'])
                ->exists();
            abort_if($hasActiveJob, 409, 'This media asset already has an active processing job.');
            $retryableAssetStatus = in_array($lockedAsset->status, ['failed', 'ready'], true)
                || $lockedAsset->status === 'queued';
            abort_unless($retryableAssetStatus, 409, 'Only failed processing on an idle asset can be retried.');
            $previousAssetStatus = $lockedAsset->status;
            $attemptsUsed = (int) $lockedAsset->processingJobs()->where('type', 'transcode')->sum('attempts');
            abort_if($attemptsUsed >= $previous->max_attempts, 409, 'Media job retry limit has been reached.');
            $retryNumber = $lockedAsset->processingJobs()->where('type', 'transcode')->count();
            $job = $this->repository->createProcessingJob([
                'media_asset_id' => $lockedAsset->id,
                'type' => 'transcode',
                'status' => 'queued',
                'priority' => $priority,
                'attempts' => 0,
                'max_attempts' => $previous->max_attempts,
                'idempotency_key' => hash('sha256', 'transcode:'.$lockedAsset->id.':retry:'.$retryNumber),
            ]);
            $hasActiveRendition = $lockedAsset->status === 'ready' && filled($lockedAsset->rendition_path);
            if (! $hasActiveRendition) {
                $lockedAsset->update(['status' => 'queued', 'failure_code' => null]);
            }
            $this->audit->record(
                $actor,
                'media.transcode.retry_requested',
                MediaAsset::class,
                $asset->id,
                ['status' => $previousAssetStatus],
                ['status' => $lockedAsset->fresh()->status, 'job_id' => $job->id, 'preserving_active_rendition' => $hasActiveRendition]
            );

            return $job;
        });

        $published = MediaQueueDispatcher::publish(
            'media.transcode.requested',
            ['media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority],
            'media-job-'.$job->id,
            $priority
        );
        if (! $published) {
            DB::transaction(function () use ($asset, $job): void {
                $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
                $lockedJob = $lockedAsset->processingJobs()
                    ->whereKey($job->id)
                    ->lockForUpdate()
                    ->first();

                // A broker response can be uncertain. Do not overwrite a job
                // that a worker has already claimed after publication.
                if ($lockedJob === null || $lockedJob->status !== 'queued') {
                    return;
                }

                $lockedJob->update([
                    'status' => 'failed',
                    'failure_code' => 'queue_unavailable',
                    'failure_message' => 'The processing queue did not accept the retry.',
                    'completed_at' => now(),
                ]);

                $hasOtherActiveJob = $lockedAsset->processingJobs()
                    ->where('id', '!=', $lockedJob->id)
                    ->whereIn('status', ['queued', 'processing'])
                    ->exists();
                if (! $hasOtherActiveJob && $lockedAsset->status === 'queued' && ! filled($lockedAsset->rendition_path)) {
                    $lockedAsset->update(['status' => 'failed', 'failure_code' => 'queue_unavailable']);
                }
            });
        }

        return ['job_id' => $job->id, 'status' => $job->fresh()->status, 'queue_available' => (bool) $published];
    }

    public function updateJobPriority(User $actor, MediaProcessingJob $job, int $priority): array
    {
        DB::transaction(function () use ($actor, $job, $priority): void {
            $locked = $this->repository->findProcessingJobForUpdateOrFail($job->id);
            abort_unless(in_array($locked->status, ['queued', 'processing'], true), 409, 'Only active processing jobs can change priority.');
            $before = ['priority' => (int) ($locked->priority ?? 100)];
            $locked->forceFill(['priority' => $priority])->save();
            $this->audit->record($actor, 'media.processing.priority_updated', MediaProcessingJob::class, $locked->id, $before, ['priority' => $priority]);
        });

        return ['id' => $job->id, 'priority' => $priority];
    }

    public function analytics(int $days): array
    {
        $since = now('UTC')->subDays($days)->startOfDay();

        $dailyUploads = $this->repository->dailyUploadsSince($since)
            ->map(fn ($row): array => [
                'date' => (string) $row->date,
                'uploads' => (int) $row->uploads,
                'bytes' => (int) $row->bytes,
            ])
            ->values();

        $jobStatusCounts = $this->repository->jobStatusCounts()
            ->map(fn ($count): int => (int) $count);

        $dailyJobThroughput = $this->repository->dailyJobThroughputSince($since)
            ->map(fn ($row): array => [
                'date' => (string) $row->date,
                'total' => (int) $row->total,
                'completed' => (int) $row->completed,
                'failed' => (int) $row->failed,
            ])
            ->values();

        $failureBreakdown = $this->repository->failureBreakdown()
            ->map(fn ($row): array => [
                'failure_code' => (string) $row->failure_code,
                'count' => (int) $row->count,
            ])
            ->values();

        $durations = $this->repository->completedJobDurationsSince($since)
            ->map(fn (MediaProcessingJob $job): float => max(0.0, (float) $job->completed_at->diffInSeconds($job->started_at)))
            ->values();

        $avgDuration = $durations->isNotEmpty() ? round($durations->avg(), 2) : null;
        $maxDuration = $durations->isNotEmpty() ? round($durations->max(), 2) : null;

        return [
            'window_days' => $days,
            'daily_uploads' => $dailyUploads,
            'job_status_counts' => $jobStatusCounts,
            'daily_job_throughput' => $dailyJobThroughput,
            'failure_breakdown' => $failureBreakdown,
            'transcode_duration_seconds' => [
                'average' => $avgDuration,
                'max' => $maxDuration,
                'sample_count' => $durations->count(),
            ],
            'storage_by_day' => $dailyUploads->map(fn (array $row): array => [
                'date' => $row['date'],
                'bytes' => $row['bytes'],
            ])->values(),
            'total_source_bytes' => $this->repository->totalSourceBytes(),
            'provider_statistics' => $this->fetchBunnyStatistics(),
        ];
    }

    public function orphans(): array
    {
        return $this->orphans->scan();
    }

    public function cleanOrphans(User $actor, bool $dryRun): array
    {
        $result = $this->orphans->clean($dryRun);
        if (! $dryRun) {
            $this->audit->record($actor, 'media.orphans.cleaned', MediaAsset::class, null, null, $result['deleted']);
        }

        return $result;
    }

    private function fetchBunnyStatistics(): ?array
    {
        if (! app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('enabled')) {
            return null;
        }

        try {
            return app(BunnyStreamProvider::class)->getStatistics();
        } catch (\Throwable) {
            return null;
        }
    }
}
