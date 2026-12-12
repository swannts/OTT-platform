<?php

namespace App\Services\Media;

use App\Contracts\Repositories\MediaAssetRepositoryInterface;
use App\Contracts\Services\AdminMediaAssetServiceInterface;
use App\Models\AdminAuditLog;
use App\Models\MediaAsset;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class AdminMediaAssetService implements AdminMediaAssetServiceInterface
{
    public function __construct(
        private readonly MediaAssetRepositoryInterface $repository,
        private readonly AdminMediaSupport $support,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(User $actor, array $filters): array
    {
        $assets = $this->repository->paginateAssets(
            $filters,
            $this->support->availableContentRelations(),
            (int) ($filters['per_page'] ?? 25)
        );
        $canPreview = ExplicitPermission::allows($actor, Permissions::MEDIA_PREVIEW);

        return [
            'data' => $assets->getCollection()->map(fn (MediaAsset $asset): array => $this->support->assetPayload($asset, $canPreview)),
            'meta' => [
                'current_page' => $assets->currentPage(),
                'last_page' => $assets->lastPage(),
                'per_page' => $assets->perPage(),
                'total' => $assets->total(),
                'from' => $assets->firstItem(),
                'to' => $assets->lastItem(),
                'links' => $assets->linkCollection()->values(),
            ],
        ];
    }

    public function show(User $actor, MediaAsset $asset): array
    {
        $canView = ExplicitPermission::allows($actor, Permissions::MEDIA_VIEW);
        $canPreview = ExplicitPermission::allows($actor, Permissions::MEDIA_PREVIEW);
        $relations = array_merge(
            ['processingJobs', 'assetTracks', 'uploader:id,username,first_name,last_name'],
            $this->support->availableVersionRelations(),
            $this->support->availableContentRelations()
        );
        $payload = $this->support->assetPayload($this->repository->loadAssetDetails($asset, $relations), $canPreview);

        if (! $canView) {
            $payload = array_intersect_key($payload, array_flip([
                'id', 'display_name', 'original_name', 'category', 'mime_type', 'extension', 'size_bytes',
                'status', 'thumbnail_url', 'version', 'duration_seconds', 'resolution', 'aspect_ratio',
                'frame_rate', 'codec', 'audio_codec', 'bitrate', 'quality_status', 'is_active_version', 'created_at',
            ]));
        }

        return $payload;
    }

    public function update(User $actor, MediaAsset $asset, array $data): array
    {
        abort_if($data === [], 422, 'Provide at least one asset field to update.');

        DB::transaction(function () use ($actor, $asset, $data): void {
            $locked = $this->repository->findAssetForUpdateOrFail($asset->id);
            $before = $locked->only(array_keys($data));
            $locked->fill($data)->save();
            $this->audit->record($actor, 'media.asset.updated', MediaAsset::class, $locked->id, $before, $locked->only(array_keys($data)));
        });

        return $this->support->assetPayload($asset->fresh());
    }

    public function storage(): array
    {
        $summary = $this->repository->storageSummary();
        $totals = $summary['totals'];
        $estimatedSourceBytes = $summary['estimated_source_bytes'];
        $localBreakdown = $this->scanLocalPrivateDiskBreakdown();
        $bunnyStats = $this->fetchBunnyStatistics();

        return [
            'source_bytes_estimated' => $estimatedSourceBytes,
            'estimated_source_bytes' => $estimatedSourceBytes,
            'local_disk_bytes' => $localBreakdown['total'],
            'local_source_bytes' => $localBreakdown['source_bytes'],
            'local_rendition_bytes' => $localBreakdown['rendition_bytes'],
            'local_track_bytes' => $localBreakdown['track_bytes'],
            'by_category' => $totals->groupBy('category')->map(fn ($rows) => [
                'bytes_estimated' => (int) $rows->sum('bytes'),
                'assets' => (int) $rows->sum('asset_count'),
            ]),
            'by_provider' => $totals->groupBy('disk')->map(fn ($rows) => [
                'bytes_estimated' => (int) $rows->sum('bytes'),
                'assets' => (int) $rows->sum('asset_count'),
            ]),
            'largest_assets' => $summary['largest_assets'],
            'unattached_assets' => $summary['unattached_assets'],
            'incomplete_uploads' => $summary['incomplete_uploads'],
            'provider_statistics' => $bunnyStats,
            'storage_source' => $bunnyStats !== null
                ? 'application metadata, local private disk scan, and Bunny Stream library statistics'
                : 'application metadata and local private disk scan; external provider usage is unavailable',
        ];
    }

    public function archived(array $filters): array
    {
        $items = $this->repository->paginateArchived(
            $filters['search'] ?? null,
            (int) ($filters['per_page'] ?? 25)
        );

        return [
            'data' => $items->getCollection()->map(fn (MediaAsset $asset) => $this->support->assetPayload($asset)),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ];
    }

    public function contentOptions(string $search): Collection
    {
        return $this->repository->searchContentOptions($search);
    }

    public function restore(User $actor, int $assetId): array
    {
        DB::transaction(function () use ($actor, $assetId): void {
            $locked = $this->repository->findAssetForUpdateOrFail($assetId, true);
            abort_unless($locked->trashed(), 409, 'This asset is not archived.');
            abort_if($locked->purging_at !== null, 409, 'Permanent deletion is already in progress for this asset.');
            if ($locked->processing_provider !== 'bunny' && $locked->disk !== 'bunny-stream') {
                $disk = Storage::disk($locked->disk ?: 'private');
                abort_unless(filled($locked->source_path) && $disk->exists($locked->source_path), 409, 'The retained source is missing; this asset cannot be restored.');
                if ($locked->status === 'ready') {
                    abort_unless(filled($locked->rendition_path) && $disk->exists(trim($locked->rendition_path, '/').'/master.m3u8'), 409, 'The active rendition is missing; restore is unavailable.');
                }
            }
            $locked->forceFill([
                'archived_at' => null,
                'archived_by' => null,
                'archive_reason' => null,
                'deleted_at' => null,
            ])->save();
            $this->audit->record($actor, 'media.asset.restored', MediaAsset::class, $locked->id, ['archived' => true], ['archived' => false]);
        });

        return ['id' => $assetId, 'restored' => true, 'published' => false];
    }

    public function destroy(User $actor, MediaAsset $asset, ?string $reason): array
    {
        DB::transaction(function () use ($actor, $asset, $reason): void {
            $locked = $this->repository->findAssetForUpdateOrFail($asset->id);
            abort_if($locked->purging_at !== null || $locked->deletion_state === 'deleting', 409, 'This media asset is already undergoing permanent deletion.');
            abort_unless(in_array($locked->status, ['ready', 'failed', 'uploaded'], true), 409, 'Processing media cannot be removed.');
            abort_if($locked->processingJobs()->whereIn('status', ['queued', 'processing'])->exists(), 409, 'Media with active processing jobs cannot be archived.');
            abort_if($this->support->hasPublishedUsage($locked), 409, 'This asset is required by published content. Detach it through the content review workflow before archiving.');
            abort_if(
                $locked->entertainments()->exists() || $locked->episodes()->exists() || $locked->videos()->exists(),
                409,
                'This asset is attached to catalog content. Detach it before archiving.'
            );
            abort_if(
                $this->repository->hasReplacementVersion($locked->id) || (bool) $locked->is_active_version,
                409,
                'Active or version-referenced media assets cannot be archived directly.'
            );
            abort_if(
                Schema::hasTable('media_replacement_requests') && $this->repository->hasPendingReplacementRequest($locked->id),
                409,
                'This asset is referenced by a pending content replacement request.'
            );
            $locked->forceFill([
                'archived_at' => now(),
                'archived_by' => $actor->id,
                'archive_reason' => $reason,
            ]);
            $locked->save();
            $locked->delete();
            $this->audit->record($actor, 'media.asset.archived', MediaAsset::class, $locked->id, ['status' => $locked->status], ['archived' => true, 'reason' => $reason]);
        });

        return ['archived' => true];
    }

    public function drmConfiguration(): array
    {
        return [
            'provider' => config('media.drm_provider', 'none'),
            'license_server_configured' => filled(config('media.drm_license_url')),
            'key_material_configured' => filled(config('media.drm_secret')),
        ];
    }

    public function attachToContent(User $actor, MediaAsset $asset, array $data): array
    {
        $contentType = $data['content_type'] ?? 'entertainment';
        $content = DB::transaction(function () use ($actor, $asset, $data, $contentType): object {
            $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id, true);
            abort_if($lockedAsset->purging_at !== null, 409, 'Permanent deletion is already in progress for this asset.');
            abort_if($lockedAsset->trashed(), 409, 'Archived assets must be restored before attaching to content.');
            abort_unless(in_array($lockedAsset->status, ['queued', 'processing', 'ready', 'failed'], true), 409, 'Asset cannot be attached in its current state.');
            $lockedContent = $this->repository->findContentForUpdateOrFail($contentType, $data['content_id']);
            abort_if((bool) $lockedContent->status, 409, 'Published content must use the reviewed replacement workflow.');
            $before = $lockedContent->media_asset_id;
            $lockedContent->forceFill(['media_asset_id' => $lockedAsset->id])->save();
            $this->audit->record(
                $actor,
                'media.asset.attached',
                MediaAsset::class,
                $lockedAsset->id,
                ['content_type' => $contentType, 'content_id' => (string) $lockedContent->getKey(), 'media_asset_id' => $before],
                ['content_type' => $contentType, 'content_id' => (string) $lockedContent->getKey(), 'media_asset_id' => $lockedAsset->id]
            );

            return $lockedContent;
        });

        return [
            'media_asset_id' => $asset->id,
            'content_type' => $contentType,
            'content_id' => (string) $content->getKey(),
        ];
    }

    public function history(MediaAsset $asset): array
    {
        $qualityReviews = Schema::hasTable('media_quality_reviews')
            ? $this->repository->getQualityReviewsForAsset($asset->id)->map(function ($row): array {
                return [
                    'id' => $row->id,
                    'media_asset_id' => $row->media_asset_id,
                    'reviewed_by' => $row->reviewed_by,
                    'decision' => $row->decision,
                    'notes' => $row->notes,
                    'technical_snapshot' => is_string($row->technical_snapshot)
                        ? json_decode($row->technical_snapshot, true)
                        : $row->technical_snapshot,
                    'created_at' => $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : null,
                ];
            })->values()
            : collect();

        $auditLogs = Schema::hasTable('admin_audit_logs')
            ? $this->repository->getAuditLogsForAsset($asset->id, 100)->map(fn (AdminAuditLog $log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'actor_id' => $log->actor_id,
                'actor_name' => $log->actor ? (trim((string) $log->actor->full_name) ?: $log->actor->username) : null,
                'resource_type' => $log->resource_type,
                'resource_id' => $log->resource_id,
                'before_values' => $log->before_values,
                'after_values' => $log->after_values,
                'outcome' => $log->outcome,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->values()
            : collect();

        return [
            'asset_id' => $asset->id,
            'quality_reviews' => $qualityReviews,
            'audit_logs' => $auditLogs,
        ];
    }

    public function renditions(MediaAsset $asset): array
    {
        if ($asset->processing_provider === 'bunny') {
            $meta = $asset->provider_metadata ?? [];

            return [
                'asset_id' => $asset->id,
                'provider' => 'bunny',
                'available_resolutions' => $meta['available_resolutions'] ?? [],
                'width' => $meta['width'] ?? null,
                'height' => $meta['height'] ?? null,
                'duration' => $meta['duration'] ?? null,
                'storage_size' => $meta['storage_size'] ?? null,
                'provider_metadata' => $meta,
            ];
        }

        $disk = Storage::disk('private');
        $sourcePath = $asset->getRawOriginal('source_path');
        $sourceBytes = ($asset->disk === 'private' && is_string($sourcePath) && $sourcePath !== '' && $disk->exists($sourcePath))
            ? (int) $disk->size($sourcePath)
            : 0;

        $trackBytes = 0;
        foreach ($asset->assetTracks()->get() as $track) {
            $trackPath = $track->getRawOriginal('path');
            if ($track->disk === 'private' && is_string($trackPath) && $trackPath !== '' && $disk->exists($trackPath)) {
                $trackBytes += (int) $disk->size($trackPath);
            }
        }

        $rawRendition = $asset->getRawOriginal('rendition_path');
        $trimmed = is_string($rawRendition) ? trim($rawRendition, '/') : '';
        $renditionDir = ($trimmed !== '' && preg_match('/\.(m3u8|mpd)$/i', $trimmed) === 1)
            ? trim(dirname($trimmed), '.')
            : $trimmed;

        $renditionBytes = 0;
        $variants = [];
        $hasMasterHls = false;
        $hasDashManifest = false;
        $hasPoster = false;

        if ($asset->disk === 'private' && $renditionDir !== '' && $disk->directoryExists($renditionDir)) {
            $allFiles = $disk->allFiles($renditionDir);
            $segmentCountsByDir = [];
            foreach ($allFiles as $file) {
                $renditionBytes += (int) $disk->size($file);
                $rel = ltrim(substr($file, strlen($renditionDir)), '/');
                if ($rel === 'master.m3u8') {
                    $hasMasterHls = true;
                } elseif ($rel === 'manifest.mpd') {
                    $hasDashManifest = true;
                } elseif ($rel === 'poster.jpg') {
                    $hasPoster = true;
                } elseif (preg_match('/\.(ts|m4s)$/i', $rel) === 1) {
                    $dirKey = dirname($rel);
                    $segmentCountsByDir[$dirKey] = ($segmentCountsByDir[$dirKey] ?? 0) + 1;
                }
            }

            foreach ($allFiles as $file) {
                $rel = ltrim(substr($file, strlen($renditionDir)), '/');
                if (str_ends_with(strtolower($rel), '.m3u8') && $rel !== 'master.m3u8') {
                    $dirKey = dirname($rel);
                    $variants[] = [
                        'name' => pathinfo($rel, PATHINFO_FILENAME),
                        'playlist' => $rel,
                        'segment_count' => $segmentCountsByDir[$dirKey] ?? 0,
                        'playlist_bytes' => (int) $disk->size($file),
                    ];
                }
            }
        }

        return [
            'asset_id' => $asset->id,
            'provider' => 'local',
            'hls_master' => $hasMasterHls,
            'dash_manifest' => $hasDashManifest,
            'poster' => $hasPoster,
            'variants' => $variants,
            'source_bytes' => $sourceBytes,
            'rendition_bytes' => $renditionBytes,
            'track_bytes' => $trackBytes,
            'total_local_bytes' => $sourceBytes + $renditionBytes + $trackBytes,
        ];
    }

    /** @return array{total: int, source_bytes: int, rendition_bytes: int, track_bytes: int} */
    private function scanLocalPrivateDiskBreakdown(): array
    {
        $disk = Storage::disk('private');
        $sourceBytes = 0;
        $renditionBytes = 0;
        $trackBytes = 0;

        $this->repository->chunkPrivateAssets(200, function ($rows) use ($disk, &$sourceBytes, &$renditionBytes): void {
            foreach ($rows as $asset) {
                $sourcePath = $asset->getRawOriginal('source_path');
                if (is_string($sourcePath) && $sourcePath !== '' && $disk->exists($sourcePath)) {
                    $sourceBytes += (int) $disk->size($sourcePath);
                }
                $renditionPath = $asset->getRawOriginal('rendition_path');
                if (is_string($renditionPath) && $renditionPath !== '') {
                    if ($disk->exists($renditionPath)) {
                        $renditionBytes += (int) $disk->size($renditionPath);
                    } else {
                        foreach ($disk->allFiles(trim($renditionPath, '/')) as $file) {
                            $renditionBytes += (int) $disk->size($file);
                        }
                    }
                }
            }
        });

        $this->repository->chunkPrivateTracks(200, function ($rows) use ($disk, &$trackBytes): void {
            foreach ($rows as $track) {
                $trackPath = $track->getRawOriginal('path');
                if (is_string($trackPath) && $trackPath !== '' && $disk->exists($trackPath)) {
                    $trackBytes += (int) $disk->size($trackPath);
                }
            }
        });

        return [
            'total' => $sourceBytes + $renditionBytes + $trackBytes,
            'source_bytes' => $sourceBytes,
            'rendition_bytes' => $renditionBytes,
            'track_bytes' => $trackBytes,
        ];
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
