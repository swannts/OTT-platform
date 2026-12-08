<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Models\MediaUploadBatchItem;
use App\Services\Media\AdminMediaSupport;
use App\Services\Media\MediaUploadBatchService;
use App\Services\EventPublisher;
use App\Services\Upload\FileUploadValidationService;
use App\Services\Media\MediaReadinessService;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\BunnyMediaSynchronizationService;
use App\Services\Media\MediaProviderManager;
use App\Services\Media\OrphanMediaService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminMediaProcessingController extends Controller
{
    public function __construct(
        private readonly AdminMediaSupport $support,
    ) {}

    public function processingJobs(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:queued,processing,completed,failed,cancelled'],
            'type' => ['sometimes', 'string', 'max:32'], 'asset_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $assetColumns = ['id', 'original_name', 'status'];
        if (Schema::hasColumn('media_assets', 'display_name')) $assetColumns[] = 'display_name';
        foreach (['processing_provider', 'provider_metadata', 'provider_status'] as $column) {
            if (Schema::hasColumn('media_assets', $column)) $assetColumns[] = $column;
        }
        $query = MediaProcessingJob::query()->with(['asset:'.implode(',', $assetColumns)])->orderByDesc('created_at');
        foreach (['status' => 'status', 'type' => 'type', 'media_asset_id' => 'asset_id'] as $column => $filter) {
            if (isset($filters[$filter])) $query->where($column, $filters[$filter]);
        }
        $jobs = $query->paginate($filters['per_page'] ?? 25)->withQueryString();
        return response()->json([
            'data' => $jobs->getCollection()->map(fn (MediaProcessingJob $job) => [
                'id' => $job->id, 'asset_id' => $job->media_asset_id, 'asset_name' => $job->asset?->display_name ?: $job->asset?->original_name,
                'provider' => $job->asset?->processing_provider ?: 'local', 'provider_status' => $job->asset?->provider_status,
                'provider_metadata' => $job->asset?->provider_metadata,
                'type' => $job->type, 'status' => $job->status, 'stage' => $job->stage, 'progress' => $job->progress,
                'priority' => $job->priority, 'worker_name' => $job->worker_name, 'attempts' => $job->attempts,
                'max_attempts' => $job->max_attempts, 'failure_code' => $job->failure_code,
                'failure_message' => $job->failure_message, 'created_at' => $job->created_at?->toIso8601String(),
                'started_at' => $job->started_at?->toIso8601String(), 'completed_at' => $job->completed_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $jobs->currentPage(), 'last_page' => $jobs->lastPage(), 'per_page' => $jobs->perPage(), 'total' => $jobs->total()],
        ]);
    }

    public function cancelProcessingJob(Request $request, MediaProcessingJob $job, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.processing.manage'), 403);
        abort_if($job->asset?->processing_provider === 'bunny', 501, 'Bunny Stream processing cannot be cancelled from this application. The provider continues encoding independently.');
        DB::transaction(function () use ($request, $job, $audit): void {
            $locked = MediaProcessingJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['queued', 'processing'], true), 409, 'Only active processing jobs can be cancelled.');
            $asset = MediaAsset::query()->whereKey($locked->media_asset_id)->lockForUpdate()->firstOrFail();
            $before = ['status' => $locked->status];
            $locked->update(['status' => 'cancelled', 'failure_code' => 'processing_cancelled', 'failure_message' => 'Cancelled by an authorized administrator.', 'completed_at' => now()]);
            if ($asset->status !== 'ready' && ! filled($asset->rendition_path)) {
                $asset->update(['status' => 'failed', 'failure_code' => 'processing_cancelled']);
            }
            $audit->record($request->user(), 'media.processing.cancelled', MediaProcessingJob::class, $locked->id, $before, ['status' => 'cancelled']);
        });
        return response()->json(['data' => ['id' => $job->id, 'status' => 'cancelled']]);
    }


    public function providerStatus(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $settings = config('media_providers.bunny');
        return response()->json(['data' => [
            'default_provider' => config('media_providers.default', 'local'),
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
            'keep_original' => (bool) $settings['keep_original'], 'drm_enabled' => (bool) $settings['drm_enabled'],
            'network_tier' => 'managed in Bunny dashboard; not reported by the current integration',
            'connection_status' => 'not_checked',
            'last_provider_status_check_at' => MediaAsset::query()->where('processing_provider', 'bunny')->max('provider_synced_at'),
            'last_webhook_at' => Schema::hasTable('media_provider_webhook_events')
                ? DB::table('media_provider_webhook_events')->where('provider', 'bunny')->max('created_at') : null,
            'status_source' => 'environment configuration; provider connectivity not checked',
        ]]);
    }

    public function refreshProvider(Request $request, MediaAsset $asset, BunnyMediaSynchronizationService $sync): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.processing.manage'), 403);
        abort_unless($asset->processing_provider === 'bunny', 422, 'This media asset is not managed by Bunny Stream.');
        try {
            $updated = $sync->synchronize($asset);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Manual Bunny status refresh failed.', ['media_asset_id' => $asset->id, 'exception' => $exception::class]);
            return response()->json(['message' => 'Bunny status could not be refreshed.'], 502);
        }
        return response()->json(['data' => $this->support->assetPayload($updated->load(['processingJobs', 'assetTracks']))]);
    }

    public function retry(Request $request, MediaAsset $asset, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.transcode.retry'), 403);
        if ($asset->processing_provider === 'bunny') {
            abort_unless(in_array($asset->status, ['failed', 'ready'], true), 409, 'Only idle or failed Bunny media assets can be re-encoded.');
            abort_unless(filled($asset->provider_video_id), 409, 'The media asset has no Bunny video identifier.');
            $providerResponse = app(BunnyStreamProvider::class)->reencodeVideo($asset);
            DB::transaction(function () use ($request, $asset, $audit, $providerResponse): void {
                $lockedAsset = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
                abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
                $previousStatus = $lockedAsset->status;
                $lockedAsset->forceFill([
                    'status' => 'processing',
                    'failure_code' => null,
                    'provider_status' => 'reencode_requested',
                ])->save();
                $audit->record($request->user(), 'media.transcode.retry_requested', MediaAsset::class, $lockedAsset->id,
                    ['status' => $previousStatus], ['status' => 'processing', 'provider' => 'bunny', 'provider_response' => $providerResponse]);
            });
            return response()->json(['data' => ['asset_id' => $asset->id, 'status' => 'processing', 'provider' => 'bunny', 'queue_available' => true]], 202);
        }
        $priorityData = $request->validate(['priority' => ['sometimes', 'integer', 'min:1', 'max:255']]);
        $priority = (int) ($priorityData['priority'] ?? 100);
        $job = DB::transaction(function () use ($request, $asset, $audit, $priority): MediaProcessingJob {
            $lockedAsset = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
            abort_unless(in_array($lockedAsset->status, ['failed', 'ready'], true), 409, 'Only failed processing on an idle asset can be retried.');
            $previous = $lockedAsset->processingJobs()->where('type', 'transcode')->latest()->lockForUpdate()->firstOrFail();
            abort_unless($previous->status === 'failed', 409, 'The latest processing attempt is not failed.');
            $previousAssetStatus = $lockedAsset->status;
            $attemptsUsed = (int) $lockedAsset->processingJobs()->where('type', 'transcode')->sum('attempts');
            abort_if($attemptsUsed >= $previous->max_attempts, 409, 'Media job retry limit has been reached.');
            $retryNumber = $lockedAsset->processingJobs()->where('type', 'transcode')->count();
            $job = MediaProcessingJob::query()->create([
                'media_asset_id' => $lockedAsset->id, 'type' => 'transcode', 'status' => 'queued',
                'priority' => $priority,
                'attempts' => 0, 'max_attempts' => $previous->max_attempts,
                'idempotency_key' => hash('sha256', 'transcode:'.$lockedAsset->id.':retry:'.$retryNumber),
            ]);
            $hasActiveRendition = $lockedAsset->status === 'ready' && filled($lockedAsset->rendition_path);
            if (! $hasActiveRendition) $lockedAsset->update(['status' => 'queued', 'failure_code' => null]);
            $audit->record($request->user(), 'media.transcode.retry_requested', MediaAsset::class, $asset->id,
                ['status' => $previousAssetStatus], ['status' => $lockedAsset->fresh()->status, 'job_id' => $job->id, 'preserving_active_rendition' => $hasActiveRendition]);
            return $job;
        });
        $published = EventPublisher::publish('media.transcode.requested', ['media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority], 'media-job-'.$job->id, $priority);
        if (!$published) {
            $job->update(['status' => 'failed', 'failure_code' => 'queue_unavailable', 'failure_message' => 'The processing queue did not accept the retry.', 'completed_at' => now()]);
            if (! filled($asset->rendition_path)) $asset->update(['status' => 'failed', 'failure_code' => 'queue_unavailable']);
        }
        return response()->json(['data' => ['job_id' => $job->id, 'status' => $job->fresh()->status, 'queue_available' => (bool) $published]], 202);
    }


    public function updateJobPriority(Request $request, MediaProcessingJob $job, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.processing.manage'), 403);
        $data = $request->validate(['priority' => ['required', 'integer', 'min:1', 'max:255']]);
        $priority = (int) $data['priority'];

        DB::transaction(function () use ($request, $job, $priority, $audit): void {
            $locked = MediaProcessingJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['queued', 'processing'], true), 409, 'Only active processing jobs can change priority.');
            $before = ['priority' => (int) ($locked->priority ?? 100)];
            $locked->forceFill(['priority' => $priority])->save();
            $audit->record($request->user(), 'media.processing.priority_updated', MediaProcessingJob::class, $locked->id, $before, ['priority' => $priority]);
        });

        return response()->json(['data' => ['id' => $job->id, 'priority' => $priority]]);
    }

    public function analytics(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $filters = $request->validate(['days' => ['sometimes', 'integer', 'min:1', 'max:90']]);
        $days = (int) ($filters['days'] ?? 30);
        $since = now('UTC')->subDays($days)->startOfDay();

        $dailyUploads = MediaAsset::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as date, COUNT(*) as uploads, COALESCE(SUM(size_bytes), 0) as bytes')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get()
            ->map(fn ($row): array => [
                'date' => (string) $row->date,
                'uploads' => (int) $row->uploads,
                'bytes' => (int) $row->bytes,
            ])
            ->values();

        $jobStatusCounts = MediaProcessingJob::query()
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->map(fn ($count): int => (int) $count);

        $dailyJobThroughput = MediaProcessingJob::query()
            ->where('created_at', '>=', $since)
            ->selectRaw("DATE(created_at) as date, COUNT(*) as total, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get()
            ->map(fn ($row): array => [
                'date' => (string) $row->date,
                'total' => (int) $row->total,
                'completed' => (int) $row->completed,
                'failed' => (int) $row->failed,
            ])
            ->values();

        $failureBreakdown = MediaProcessingJob::query()
            ->where('status', 'failed')
            ->whereNotNull('failure_code')
            ->selectRaw('failure_code, COUNT(*) as count')
            ->groupBy('failure_code')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row): array => [
                'failure_code' => (string) $row->failure_code,
                'count' => (int) $row->count,
            ])
            ->values();

        $durations = MediaProcessingJob::query()
            ->where('status', 'completed')
            ->whereNotNull('started_at')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $since)
            ->get(['started_at', 'completed_at'])
            ->map(fn (MediaProcessingJob $job): float => max(0.0, (float) $job->completed_at->diffInSeconds($job->started_at)))
            ->values();

        $avgDuration = $durations->isNotEmpty() ? round($durations->avg(), 2) : null;
        $maxDuration = $durations->isNotEmpty() ? round($durations->max(), 2) : null;

        return response()->json([
            'data' => [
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
                'total_source_bytes' => (int) MediaAsset::query()->sum('size_bytes'),
                'provider_statistics' => $this->fetchBunnyStatistics(),
            ],
        ]);
    }

    private function fetchBunnyStatistics(): ?array
    {
        if (! config('media_providers.bunny.enabled')) {
            return null;
        }

        try {
            return app(BunnyStreamProvider::class)->getStatistics();
        } catch (\Throwable) {
            return null;
        }
    }

    public function orphans(Request $request, OrphanMediaService $orphans): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.storage.view'), 403);

        return response()->json(['data' => $orphans->scan()]);
    }

    public function cleanOrphans(Request $request, OrphanMediaService $orphans, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.delete'), 403);
        $data = $request->validate(['dry_run' => ['sometimes', 'boolean']]);
        $dryRun = (bool) ($data['dry_run'] ?? false);

        $result = $orphans->clean($dryRun);
        if (! $dryRun) {
            $audit->record($request->user(), 'media.orphans.cleaned', MediaAsset::class, null, null, $result['deleted']);
        }

        return response()->json(['data' => $result]);
    }

}
