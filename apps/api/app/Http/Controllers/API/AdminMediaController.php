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

class AdminMediaController extends Controller
{
    public function __construct(
        private readonly AdminMediaSupport $support,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:uploaded,queued,processing,ready,failed'],
            'category' => ['sometimes', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,audio,subtitle,poster,backdrop,thumbnail,artwork,other,video'],
            'quality_status' => ['sometimes', 'string', 'in:pending_inspection,technical_failed,awaiting_manual_review,approved,rejected,reprocessing_required'],
            'search' => ['sometimes', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', 'string', 'in:created_at,original_name,size_bytes,status,duration'],
            'sort_dir' => ['sometimes', 'string', 'in:asc,desc'],
            'language' => ['sometimes', 'string', 'max:12'],
            'content_type' => ['sometimes', 'string', 'in:entertainment,episode,video'],
            'provider' => ['sometimes', 'string', 'in:local,bunny'],
            'resolution' => ['sometimes', 'string', 'regex:/^(sd|hd|fhd|4k|uhd|\d{2,5}x\d{2,5})$/i'],
            'content_id' => ['sometimes', 'string', 'max:64'],
            'uploaded_from' => ['sometimes', 'date'],
            'uploaded_to' => ['sometimes', 'date', 'after_or_equal:uploaded_from'],
            'attached' => ['sometimes', 'boolean'],
            'has_tracks' => ['sometimes', 'boolean'],
            'track_kind' => ['sometimes', 'string', 'in:audio,subtitle'],
        ]);

        $query = MediaAsset::query()->with(array_merge([
            'assetTracks', 'latestProcessingJob',
        ], $this->support->availableContentRelations()))
            ->withCount('processingJobs');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['provider'])) $query->where('processing_provider', $filters['provider']);
        if (isset($filters['category'])) $query->where('category', $filters['category']);
        if (isset($filters['resolution'])) {
            $resolution = strtolower($filters['resolution']);
            $heightExpr = "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(provider_metadata, '$.height')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[0].height')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[1].height')) AS UNSIGNED))";
            $widthExpr = "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(provider_metadata, '$.width')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[0].width')) AS UNSIGNED), CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Streams[1].width')) AS UNSIGNED))";
            if (preg_match('/^(\d+)x(\d+)$/', $resolution, $matches) === 1) {
                $query->whereRaw("{$widthExpr} = ? AND {$heightExpr} = ?", [(int) $matches[1], (int) $matches[2]]);
            } else {
                match ($resolution) {
                    'sd' => $query->whereRaw("{$heightExpr} > 0 AND {$heightExpr} < 720"),
                    'hd' => $query->whereRaw("{$heightExpr} >= 720 AND {$heightExpr} < 1080"),
                    'fhd' => $query->whereRaw("{$heightExpr} >= 1080 AND {$heightExpr} < 2160"),
                    '4k', 'uhd' => $query->whereRaw("{$heightExpr} >= 2160"),
                    default => null,
                };
            }
        }
        if (isset($filters['quality_status'])) $query->where('quality_status', $filters['quality_status']);
        if (!empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('original_name', 'like', $term)
                    ->orWhere('display_name', 'like', $term)
                    ->orWhereHas('entertainments', fn (Builder $content) => $content->where('name', 'like', $term)->orWhere('name_bn', 'like', $term))
                    ->orWhereHas('episodes', fn (Builder $content) => $content->where('name', 'like', $term))
                    ->orWhereHas('videos', fn (Builder $content) => $content->where('name', 'like', $term));
            });
        }
        if (isset($filters['language'])) $query->whereHas('assetTracks', fn (Builder $tracks) => $tracks->where('language', $filters['language']));
        if (array_key_exists('has_tracks', $filters)) {
            $filter_var = filter_var($filters['has_tracks'], FILTER_VALIDATE_BOOLEAN);
            if ($filter_var) $query->whereHas('assetTracks');
            else $query->whereDoesntHave('assetTracks');
        }
        if (isset($filters['track_kind'])) $query->whereHas('assetTracks', fn (Builder $tracks) => $tracks->where('kind', $filters['track_kind']));
        if (isset($filters['content_type'], $filters['content_id'])) {
            $relation = match ($filters['content_type']) {
                'episode' => 'episodes', 'video' => 'videos', default => 'entertainments',
            };
            $query->whereHas($relation, fn (Builder $content) => $content->whereKey($filters['content_id']));
        }
        if (isset($filters['attached'])) {
            if ($filters['attached']) {
                $query->where(fn (Builder $builder) => $builder->whereHas('entertainments')->orWhereHas('episodes')->orWhereHas('videos'));
            } else {
                $query->whereDoesntHave('entertainments')->whereDoesntHave('episodes')->whereDoesntHave('videos');
            }
        }
        if (isset($filters['uploaded_from'])) $query->whereDate('created_at', '>=', $filters['uploaded_from']);
        if (isset($filters['uploaded_to'])) $query->whereDate('created_at', '<=', $filters['uploaded_to']);

        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['sort_dir'] ?? 'desc';
        if ($sort === 'duration') {
            $query->orderByRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.Format.duration')) AS DECIMAL(14,3)) {$direction}");
        } else {
            $query->orderBy($sort, $direction);
        }
        $assets = $query->paginate($filters['per_page'] ?? 25)->withQueryString();
        $canPreview = ExplicitPermission::allows($request->user(), 'media.preview');
        return response()->json([
            'data' => $assets->getCollection()->map(fn (MediaAsset $asset): array => $this->support->assetPayload($asset, $canPreview)),
            'meta' => [
                'current_page' => $assets->currentPage(), 'last_page' => $assets->lastPage(),
                'per_page' => $assets->perPage(), 'total' => $assets->total(),
                'from' => $assets->firstItem(), 'to' => $assets->lastItem(),
                'links' => $assets->linkCollection()->values(),
            ],
        ]);
    }

    public function show(Request $request, MediaAsset $asset): JsonResponse
    {
        $canView = ExplicitPermission::allows($request->user(), 'media.view');
        $canPreview = ExplicitPermission::allows($request->user(), 'media.preview');
        abort_unless($canView || $canPreview, 403);
        $payload = $this->support->assetPayload($asset->load(array_merge([
            'processingJobs', 'assetTracks', 'uploader:id,username,first_name,last_name',
        ], $this->support->availableVersionRelations(), $this->support->availableContentRelations())), $canPreview);
        if (! $canView) {
            $payload = array_intersect_key($payload, array_flip([
                'id', 'display_name', 'original_name', 'category', 'mime_type', 'extension', 'size_bytes',
                'status', 'thumbnail_url', 'version', 'duration_seconds', 'resolution', 'aspect_ratio',
                'frame_rate', 'codec', 'audio_codec', 'bitrate', 'quality_status', 'is_active_version', 'created_at',
            ]));
        }

        return response()->json(['data' => $payload]);
    }

    public function update(Request $request, MediaAsset $asset, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.update'), 403);
        $data = $request->validate([
            'display_name' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'category' => ['sometimes', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,video,audio,subtitle,poster,backdrop,thumbnail,artwork,other'],
        ]);
        abort_if($data === [], 422, 'Provide at least one asset field to update.');
        DB::transaction(function () use ($request, $asset, $data, $audit): void {
            $locked = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            $before = $locked->only(array_keys($data));
            $locked->fill($data)->save();
            $audit->record($request->user(), 'media.asset.updated', MediaAsset::class, $locked->id, $before, $locked->only(array_keys($data)));
        });
        return response()->json(['data' => $this->support->assetPayload($asset->fresh())]);
    }


    public function storage(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.storage.view'), 403);
        $assets = MediaAsset::query();
        $totals = (clone $assets)->selectRaw('category, disk, SUM(size_bytes) AS bytes, COUNT(*) AS asset_count')
            ->groupBy('category', 'disk')->get();
        $estimatedSourceBytes = (int) (clone $assets)->sum('size_bytes');
        $localBreakdown = $this->scanLocalPrivateDiskBreakdown();
        $bunnyStats = $this->fetchBunnyStatistics();

        return response()->json(['data' => [
            'source_bytes_estimated' => $estimatedSourceBytes,
            'estimated_source_bytes' => $estimatedSourceBytes,
            'local_disk_bytes' => $localBreakdown['total'],
            'local_source_bytes' => $localBreakdown['source_bytes'],
            'local_rendition_bytes' => $localBreakdown['rendition_bytes'],
            'local_track_bytes' => $localBreakdown['track_bytes'],
            'by_category' => $totals->groupBy('category')->map(fn ($rows) => [
                'bytes_estimated' => (int) $rows->sum('bytes'), 'assets' => (int) $rows->sum('asset_count'),
            ]),
            'by_provider' => $totals->groupBy('disk')->map(fn ($rows) => [
                'bytes_estimated' => (int) $rows->sum('bytes'), 'assets' => (int) $rows->sum('asset_count'),
            ]),
            'largest_assets' => (clone $assets)->orderByDesc('size_bytes')->limit(10)
                ->get(['id', 'display_name', 'original_name', 'category', 'disk', 'size_bytes', 'status']),
            'unattached_assets' => (clone $assets)->whereDoesntHave('entertainments')->whereDoesntHave('episodes')->whereDoesntHave('videos')->count(),
            'incomplete_uploads' => MediaUploadSession::query()->where('status', 'uploading')->where('expires_at', '>', now())->count(),
            'provider_statistics' => $bunnyStats,
            'storage_source' => $bunnyStats !== null
                ? 'application metadata, local private disk scan, and Bunny Stream library statistics'
                : 'application metadata and local private disk scan; external provider usage is unavailable',
        ]]);
    }

    /** @return array{total: int, source_bytes: int, rendition_bytes: int, track_bytes: int} */
    private function scanLocalPrivateDiskBreakdown(): array
    {
        $disk = Storage::disk('private');
        $sourceBytes = 0;
        $renditionBytes = 0;
        $trackBytes = 0;

        MediaAsset::query()
            ->where('disk', 'private')
            ->select(['id', 'source_path', 'rendition_path'])
            ->chunkById(200, function ($rows) use ($disk, &$sourceBytes, &$renditionBytes): void {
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

        MediaAssetTrack::query()
            ->where('disk', 'private')
            ->whereNotNull('path')
            ->select(['id', 'path'])
            ->chunkById(200, function ($rows) use ($disk, &$trackBytes): void {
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

    public function archived(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = MediaAsset::onlyTrashed()->with(['uploader:id,name,email', 'archiver:id,name,email'])->orderByDesc('archived_at')->orderByDesc('deleted_at');
        if (isset($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn (Builder $builder) => $builder->where('original_name', 'like', $term)->orWhere('display_name', 'like', $term));
        }
        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();
        return response()->json([
            'data' => $items->getCollection()->map(fn (MediaAsset $asset) => $this->support->assetPayload($asset)),
            'meta' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(), 'total' => $items->total()],
        ]);
    }

    public function contentOptions(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'content.view'), 403);
        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:120']]);
        $term = '%'.addcslashes($data['search'], '%_\\').'%';
        $results = collect();
        foreach ([
            ['entertainment', Entertainment::query()], ['episode', Episode::query()], ['video', Video::query()],
        ] as [$type, $query]) {
            $results = $results->concat($query->where(function (Builder $builder) use ($term): void {
                $builder->where('name', 'like', $term);
                if (\Illuminate\Support\Facades\Schema::hasColumn($builder->getModel()->getTable(), 'name_bn')) {
                    $builder->orWhere('name_bn', 'like', $term);
                }
            })->orderBy('name')->limit(20)->get(['id', 'name', 'status'])->map(fn ($content) => [
                'id' => (string) $content->id, 'title' => (string) $content->name,
                'type' => $type, 'status' => (bool) $content->status ? 'published' : 'draft',
            ]));
        }
        return response()->json(['data' => $results->values()]);
    }


    public function restore(Request $request, int $assetId, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.archive.restore'), 403);
        DB::transaction(function () use ($request, $assetId, $audit): void {
            $locked = MediaAsset::withTrashed()->whereKey($assetId)->lockForUpdate()->firstOrFail();
            abort_unless($locked->trashed(), 409, 'This asset is not archived.');
            abort_if($locked->purging_at !== null, 409, 'Permanent deletion is already in progress for this asset.');
            if ($locked->processing_provider !== 'bunny' && $locked->disk !== 'bunny-stream') {
                $disk = Storage::disk($locked->disk ?: 'private');
                abort_unless(filled($locked->source_path) && $disk->exists($locked->source_path), 409, 'The retained source is missing; this asset cannot be restored.');
                if ($locked->status === 'ready') {
                    abort_unless(filled($locked->rendition_path) && $disk->exists(trim($locked->rendition_path, '/').'/master.m3u8'), 409, 'The active rendition is missing; restore is unavailable.');
                }
            }
            $locked->forceFill(['archived_at' => null, 'archived_by' => null, 'archive_reason' => null, 'deleted_at' => null])->save();
            $audit->record($request->user(), 'media.asset.restored', MediaAsset::class, $locked->id, ['archived' => true], ['archived' => false]);
        });
        return response()->json(['data' => ['id' => $assetId, 'restored' => true, 'published' => false]]);
    }


    public function destroy(Request $request, MediaAsset $asset, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.delete'), 403);
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $asset, $audit, $data): void {
            $locked = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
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
                MediaAsset::withTrashed()->where('replaces_asset_id', $locked->id)->exists() || (bool) $locked->is_active_version,
                409,
                'Active or version-referenced media assets cannot be archived directly.'
            );
            abort_if(
                Schema::hasTable('media_replacement_requests') && DB::table('media_replacement_requests')
                    ->where('status', 'pending')
                    ->where(function ($ref) use ($locked): void {
                        $ref->where('proposed_media_asset_id', $locked->id)->orWhere('current_media_asset_id', $locked->id);
                    })
                    ->exists(),
                409,
                'This asset is referenced by a pending content replacement request.'
            );
            $locked->forceFill(['archived_at' => now(), 'archived_by' => $request->user()->id, 'archive_reason' => $data['reason'] ?? null]);
            $locked->save();
            $locked->delete(); // Soft-delete the registry record; retain source and rendition files for recovery/audit.
            $audit->record($request->user(), 'media.asset.archived', MediaAsset::class, $locked->id, ['status' => $locked->status], ['archived' => true, 'reason' => $data['reason'] ?? null]);
        });
        return response()->json(['data' => ['archived' => true]]);
    }

    public function drmConfiguration(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.drm.configure'), 403);
        return response()->json(['data' => [
            'provider' => config('media.drm_provider', 'none'),
            'license_server_configured' => filled(config('media.drm_license_url')),
            'key_material_configured' => filled(config('media.drm_secret')),
        ]]);
    }

    public function attachToContent(Request $request, MediaAsset $asset, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.update')
            && ExplicitPermission::allows($request->user(), 'content.update'), 403);
        $data = $request->validate([
            'content_type' => ['sometimes', 'string', 'in:entertainment,episode,video'],
            'content_id' => ['required', 'string', 'max:64'],
        ]);
        $contentType = $data['content_type'] ?? 'entertainment';
        $contentModel = match ($contentType) { 'episode' => Episode::class, 'video' => Video::class, default => Entertainment::class };
        $content = $contentModel::query()->findOrFail($data['content_id']);
        abort_if((bool) $content->status, 409, 'Published content must use the reviewed replacement workflow.');
        abort_unless(in_array($asset->status, ['queued', 'processing', 'ready', 'failed'], true), 409, 'Asset cannot be attached in its current state.');
        DB::transaction(function () use ($request, $asset, $content, $contentModel, $contentType, $audit): void {
            $lockedAsset = MediaAsset::withTrashed()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedAsset->purging_at !== null, 409, 'Permanent deletion is already in progress for this asset.');
            abort_if($lockedAsset->trashed(), 409, 'Archived assets must be restored before attaching to content.');
            abort_unless(in_array($lockedAsset->status, ['queued', 'processing', 'ready', 'failed'], true), 409);
            $lockedContent = $contentModel::query()->whereKey($content->getKey())->lockForUpdate()->firstOrFail();
            abort_if((bool) $lockedContent->status, 409, 'Published content must use the reviewed replacement workflow.');
            $before = $lockedContent->media_asset_id;
            $lockedContent->forceFill(['media_asset_id' => $lockedAsset->id])->save();
            $audit->record($request->user(), 'media.asset.attached', MediaAsset::class, $lockedAsset->id,
                ['content_type' => $contentType, 'content_id' => (string) $lockedContent->getKey(), 'media_asset_id' => $before],
                ['content_type' => $contentType, 'content_id' => (string) $lockedContent->getKey(), 'media_asset_id' => $lockedAsset->id]);
        });
        return response()->json(['data' => ['media_asset_id' => $asset->id, 'content_type' => $contentType, 'content_id' => (string) $content->getKey()]]);
    }

    public function history(Request $request, MediaAsset $asset): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);

        $qualityReviews = Schema::hasTable('media_quality_reviews')
            ? DB::table('media_quality_reviews')
                ->where('media_asset_id', $asset->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->map(function ($row): array {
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
                })
                ->values()
            : collect();

        $auditLogs = Schema::hasTable('admin_audit_logs')
            ? AdminAuditLog::query()
                ->with('actor:id,username,first_name,last_name')
                ->whereIn('resource_type', ['media_asset', MediaAsset::class])
                ->where('resource_id', (string) $asset->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(fn (AdminAuditLog $log): array => [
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
                ])
                ->values()
            : collect();

        return response()->json([
            'data' => [
                'asset_id' => $asset->id,
                'quality_reviews' => $qualityReviews,
                'audit_logs' => $auditLogs,
            ],
        ]);
    }


    public function renditions(Request $request, MediaAsset $asset): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);

        if ($asset->processing_provider === 'bunny') {
            $meta = $asset->provider_metadata ?? [];
            return response()->json([
                'data' => [
                    'asset_id' => $asset->id,
                    'provider' => 'bunny',
                    'available_resolutions' => $meta['available_resolutions'] ?? [],
                    'width' => $meta['width'] ?? null,
                    'height' => $meta['height'] ?? null,
                    'duration' => $meta['duration'] ?? null,
                    'storage_size' => $meta['storage_size'] ?? null,
                    'provider_metadata' => $meta,
                ],
            ]);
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

        return response()->json([
            'data' => [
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
            ],
        ]);
    }

}
