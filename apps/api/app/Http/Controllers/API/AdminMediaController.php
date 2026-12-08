<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Models\MediaUploadBatchItem;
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
    private const MAX_SIZE = 10 * 1024 * 1024 * 1024;
    private const CHUNK_SIZE = 8 * 1024 * 1024;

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
        ], $this->availableContentRelations()))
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
            'data' => $assets->getCollection()->map(fn (MediaAsset $asset): array => $this->assetPayload($asset, $canPreview)),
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
        $payload = $this->assetPayload($asset->load(array_merge([
            'processingJobs', 'assetTracks', 'uploader:id,username,first_name,last_name',
        ], $this->availableVersionRelations(), $this->availableContentRelations())), $canPreview);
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
        return response()->json(['data' => $this->assetPayload($asset->fresh())]);
    }

    public function quality(Request $request, MediaAsset $asset, MediaReadinessService $readiness): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        return response()->json(['data' => [
            'asset_id' => $asset->id, 'status' => $asset->status,
            ...$readiness->inspect($asset),
        ]]);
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
            'data' => $items->getCollection()->map(fn (MediaAsset $asset) => $this->assetPayload($asset)),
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

    public function preview(Request $request, MediaAsset $asset): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.preview'), 403);
        if ($asset->processing_provider === 'bunny') {
            abort_unless(in_array($asset->status, ['processing', 'ready'], true), 409, 'No provider preview is available.');
            try {
                $authorization = app(BunnyStreamProvider::class)->authorizePlayback($asset, (int) config('media_providers.bunny.preview_token_ttl', 300));
                $thumbnail = app(BunnyStreamProvider::class)->authorizeFile($asset, 'thumbnail.jpg', (int) config('media_providers.bunny.preview_token_ttl', 300));
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('Bunny administrator preview authorization failed.', ['media_asset_id' => $asset->id, 'exception' => $exception::class]);
                return response()->json(['message' => 'A protected preview could not be authorized.'], 503);
            }
            return response()->json([
                'data' => [
                    'manifest_url' => $authorization['manifest_url'],
                    'dash_url' => null,
                    'poster_url' => $thumbnail['url'],
                    'tracks' => [],
                    'renditions' => $asset->provider_metadata['available_resolutions'] ?? [],
                ],
                'expires_in_seconds' => $authorization['expires_in_seconds'],
            ]);
        }
        abort_unless($asset->disk === 'private' && in_array($asset->status, ['ready', 'processing', 'failed'], true) && filled($asset->rendition_path), 409, 'No processed preview is available.');
        $disk = Storage::disk($asset->disk);
        $base = trim((string) $asset->rendition_path, '/');
        $urls = [];
        foreach (['master.m3u8' => 'manifest_url', 'manifest.mpd' => 'dash_url', 'poster.jpg' => 'poster_url'] as $file => $key) {
            if ($disk->exists($base.'/'.$file)) {
                $urls[$key] = $this->previewUrl($asset, $file);
            }
        }
        $renditions = [];
        if ($disk->directoryExists($base)) {
            foreach ($disk->allFiles($base) as $filePath) {
                $relative = ltrim(substr($filePath, strlen($base)), '/');
                if (str_ends_with(strtolower($relative), '.m3u8') && $relative !== 'master.m3u8') {
                    $renditions[] = [
                        'name' => pathinfo($relative, PATHINFO_FILENAME),
                        'path' => $relative,
                        'url' => $this->previewUrl($asset, $relative),
                    ];
                }
            }
        }
        $tracks = $asset->assetTracks()->orderBy('sort_order')->get()->map(fn (MediaAssetTrack $track): array => [
            'id' => $track->id,
            'kind' => $track->kind,
            'language' => $track->language,
            'display_name' => $track->display_name ?: $track->original_name,
            'role' => $track->role,
            'is_default' => (bool) $track->is_default,
            'is_forced' => (bool) $track->is_forced,
            'processing_status' => $track->processing_status,
        ])->values()->all();

        return response()->json([
            'data' => [
                ...$urls,
                'tracks' => $tracks,
                'renditions' => $renditions,
            ],
            'expires_in_seconds' => 120,
        ]);
    }

    public function previewFile(Request $request, MediaAsset $asset, string $file): BinaryFileResponse|\Illuminate\Http\Response
    {
        $relativeFile = $this->normalizePreviewPath($file);
        abort_unless($asset->disk === 'private' && in_array($asset->status, ['ready', 'processing', 'failed'], true) && filled($asset->rendition_path), 404);
        $disk = Storage::disk($asset->disk);
        $root = realpath($disk->path(trim((string) $asset->rendition_path, '/')));
        $fullPath = realpath($disk->path(trim((string) $asset->rendition_path, '/').'/'.$relativeFile));
        abort_unless($root && $fullPath && str_starts_with($fullPath, $root.DIRECTORY_SEPARATOR) && is_file($fullPath), 404);
        $extension = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        if ($extension === 'm3u8') {
            $manifest = file_get_contents($fullPath);
            abort_unless(is_string($manifest), 404);
            $base = trim(dirname($relativeFile), '.');
            $manifest = preg_replace_callback('/URI="([^"]+)"/', function (array $match) use ($asset, $base): string {
                return 'URI="'.$this->previewUrl($asset, $this->normalizePreviewPath(($base ? $base.'/' : '').$match[1])).'"';
            }, $manifest);
            $lines = preg_split('/\r\n|\n|\r/', (string) $manifest);
            foreach ($lines as &$line) {
                $trimmed = trim($line);
                if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
                    $line = $this->previewUrl($asset, $this->normalizePreviewPath(($base ? $base.'/' : '').$trimmed));
                }
            }
            unset($line);
            return response(implode("\n", $lines), 200, ['Content-Type' => 'application/vnd.apple.mpegurl', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        if ($extension === 'mpd') {
            return response()->file($fullPath, [
                'Content-Type' => 'application/dash+xml',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        return response()->file($fullPath, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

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

    public function versions(Request $request, MediaAsset $asset): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        return response()->json(['data' => $this->versionChain($asset)->map(fn (MediaAsset $version) => [
            'id' => $version->id, 'version' => $version->version, 'status' => $version->status,
            'quality_status' => $version->quality_status, 'is_active' => (bool) $version->is_active_version,
            'archived' => $version->trashed(),
            'original_name' => $version->original_name, 'size_bytes' => $version->size_bytes,
            'created_at' => $version->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function activateVersion(Request $request, MediaAsset $asset, MediaReadinessService $readiness, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.version.activate'), 403);
        return $this->setActiveVersion($request, $asset, $asset, $readiness, $audit, 'media.version.activated');
    }

    public function rollbackVersion(Request $request, MediaAsset $asset, MediaAsset $version, MediaReadinessService $readiness, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.version.rollback'), 403);
        abort_unless($this->versionChain($asset)->contains('id', $version->id), 404);
        return $this->setActiveVersion($request, $asset, $version, $readiness, $audit, 'media.version.rolled_back');
    }

    public function reviewQuality(Request $request, MediaAsset $asset, MediaReadinessService $readiness, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        $data = $request->validate(['decision' => ['required', 'string', 'in:approve,reject,reprocess'], 'notes' => ['required', 'string', 'min:3', 'max:2000']]);
        $decision = match ($data['decision']) { 'approve' => 'approved', 'reject' => 'rejected', default => 'reprocessing_required' };
        DB::transaction(function () use ($request, $asset, $data, $decision, $readiness, $audit): void {
            $locked = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'ready', 409, 'Quality decisions require a ready asset.');
            abort_unless((int) $locked->uploaded_by !== (int) $request->user()->id, 409, 'A different administrator must perform the quality review.');
            $snapshot = $readiness->inspect($locked);
            if ($data['decision'] === 'approve') abort_unless($snapshot['ready'], 409, 'Technical validation must pass before manual approval.');
            $before = ['quality_status' => $locked->quality_status];
            $locked->forceFill(['quality_status' => $decision, 'quality_notes' => $data['notes'], 'quality_reviewed_by' => $request->user()->id, 'quality_reviewed_at' => now()])->save();
            if (Schema::hasTable('media_quality_reviews')) {
                DB::table('media_quality_reviews')->insert([
                    'media_asset_id' => $locked->id,
                    'reviewed_by' => $request->user()->id,
                    'decision' => $decision,
                    'notes' => $data['notes'],
                    'technical_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => now('UTC'),
                ]);
            }
            $audit->record($request->user(), 'media.quality.reviewed', MediaAsset::class, $locked->id, $before, ['quality_status' => $decision]);
        });
        return response()->json(['data' => ['asset_id' => $asset->id, 'quality_status' => $decision]]);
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

    public function beginUpload(Request $request, FileUploadValidationService $uploads): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $data = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.self::MAX_SIZE],
            'sha256' => ['sometimes', 'nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
            'session_id' => ['sometimes', 'uuid'],
            'replaces_asset_id' => ['sometimes', 'integer', 'min:1'],
            'category' => ['sometimes', 'string', 'in:movie,episode,trailer,teaser,standalone_video,promotional_video,video'],
            'display_name' => ['sometimes', 'string', 'max:255'],
            'batch_item_id' => ['sometimes', 'uuid'],
        ]);
        $replacesAssetId = isset($data['replaces_asset_id']) ? (int) $data['replaces_asset_id'] : null;
        $previous = null;
        if ($replacesAssetId !== null) {
            abort_unless(ExplicitPermission::allows($request->user(), 'media.update'), 403);
            $previous = MediaAsset::query()->findOrFail($replacesAssetId);
            abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Only idle media assets can be replaced.');
        }
        $name = basename(str_replace('\\', '/', trim($data['file_name'])));
        abort_if($name !== $data['file_name'] || $uploads->hasDangerousExtension($name), 422, 'Invalid media filename.');
        $profile = config('upload_profiles.profiles.video');
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        abort_unless(in_array($extension, $profile['extensions'] ?? [], true), 422, 'Unsupported video extension.');
        abort_if((int) $data['size_bytes'] > ((int) $profile['max_kb'] * 1024), 422, 'Media file exceeds the configured upload limit.');
        $category = $data['category'] ?? $previous?->category ?? 'video';
        $displayName = trim($data['display_name'] ?? pathinfo($name, PATHINFO_FILENAME));
        abort_if($displayName === '', 422, 'Enter a display name for the media asset.');
        $batchService = app(MediaUploadBatchService::class);
        if (! empty($data['batch_item_id'])) {
            $batchService->assertItemMatches($data['batch_item_id'], (int) $request->user()->id, $name, (int) $data['size_bytes'], $category, $displayName, $replacesAssetId);
            if (empty($data['session_id'])) {
                $boundSession = MediaUploadBatchItem::query()->whereKey($data['batch_item_id'])
                    ->where('user_id', $request->user()->id)->value('upload_session_id');
                if ($boundSession) $data['session_id'] = $boundSession;
            }
        }

        $selectedProvider = app(MediaProviderManager::class)->defaultKey();
        if (! empty($data['session_id'])) {
            $selectedProvider = MediaUploadSession::query()->whereKey($data['session_id'])
                ->where('user_id', $request->user()->id)->value('provider') ?: 'local';
            abort_unless(in_array($selectedProvider, ['local', 'bunny'], true), 409, 'The upload session provider is not supported.');
        }
        abort_unless(in_array($selectedProvider, ['local', 'bunny'], true), 503, 'The configured media provider is not supported.');
        if ($selectedProvider === 'bunny') {
            $response = $this->beginBunnyUpload($request, $name, (int) $data['size_bytes'], $category, $displayName, $replacesAssetId, $data['session_id'] ?? null, app(BunnyStreamProvider::class));
            if (! empty($data['batch_item_id']) && isset($response->getData(true)['data']['id'])) {
                $batchService->bindSession($data['batch_item_id'], (int) $request->user()->id, $response->getData(true)['data']['id']);
            }
            return $response;
        }

        $chunkCount = (int) ceil($data['size_bytes'] / self::CHUNK_SIZE);
        abort_if($chunkCount > 2048, 422, 'Media file has too many upload parts.');
        if (!empty($data['session_id'])) {
            $session = MediaUploadSession::query()->whereKey($data['session_id'])
                ->where('user_id', $request->user()->id)->firstOrFail();
            abort_unless($session->status === 'uploading' && !$session->expires_at->isPast()
                && $session->original_name === $name && (int) $session->total_size === (int) $data['size_bytes']
                && $session->replaces_asset_id === $replacesAssetId && $session->category === $category
                && $session->display_name === $displayName, 409, 'Upload session cannot be resumed for this file.');
            if (! empty($data['batch_item_id'])) $batchService->bindSession($data['batch_item_id'], (int) $request->user()->id, $session->id);
            return response()->json(['data' => $this->uploadPayload($session)], 200);
        }
        $session = DB::transaction(function () use ($request, $name, $data, $replacesAssetId, $chunkCount, $category, $displayName): MediaUploadSession {
            if ($replacesAssetId !== null) {
                $previous = MediaAsset::query()->whereKey($replacesAssetId)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Only idle media assets can be replaced.');
                abort_if(MediaAsset::withTrashed()->where('replaces_asset_id', $replacesAssetId)->exists(), 409, 'Start a replacement from the latest source version to keep the version history linear.');
                $activeReplacement = MediaUploadSession::query()->where('replaces_asset_id', $replacesAssetId)
                    ->whereIn('status', ['uploading', 'assembling'])->where('expires_at', '>', now())->exists();
                abort_if($activeReplacement, 409, 'A replacement upload is already active for this asset.');
            }
            return MediaUploadSession::query()->create([
                'id' => (string) Str::uuid(), 'user_id' => $request->user()->id,
                'original_name' => $name, 'display_name' => $displayName, 'category' => $category,
                'total_size' => $data['size_bytes'], 'chunk_size' => self::CHUNK_SIZE, 'chunk_count' => $chunkCount,
                'expected_sha256' => isset($data['sha256']) ? strtolower($data['sha256']) : null,
                'replaces_asset_id' => $replacesAssetId, 'expires_at' => now()->addHours(24),
            ]);
        });
        if (! empty($data['batch_item_id'])) $batchService->bindSession($data['batch_item_id'], (int) $request->user()->id, $session->id);
        return response()->json(['data' => $this->uploadPayload($session)], 201);
    }

    public function uploadChunk(Request $request, string $sessionId, int $index): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $session = $this->ownedActiveSession($request, $sessionId);
        abort_if($index < 0 || $index >= $session->chunk_count, 422, 'Chunk index is out of range.');
        $request->validate(['chunk' => ['required', 'file', 'max:8192'], 'chunk_sha256' => ['sometimes', 'regex:/^[a-fA-F0-9]{64}$/']]);
        /** @var UploadedFile $chunk */
        $chunk = $request->file('chunk');
        $expectedBytes = $index === $session->chunk_count - 1
            ? $session->total_size - ($index * $session->chunk_size)
            : $session->chunk_size;
        abort_unless($chunk->getSize() === $expectedBytes, 422, 'Chunk size does not match the upload session.');

        $chunkHash = hash_file('sha256', $chunk->getRealPath());
        abort_unless(is_string($chunkHash), 500, 'Unable to verify uploaded chunk.');
        if ($request->filled('chunk_sha256')) {
            abort_unless(hash_equals(strtolower($request->string('chunk_sha256')->toString()), $chunkHash), 422, 'Chunk checksum verification failed.');
        }
        $created = DB::transaction(function () use ($request, $sessionId, $index, $chunk, $chunkHash): bool {
            $locked = MediaUploadSession::query()->whereKey($sessionId)->where('user_id', $request->user()->id)
                ->where('status', 'uploading')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            abort_if($index >= $locked->chunk_count, 422, 'Chunk index is out of range.');
            $disk = Storage::disk('private');
            $path = "media/uploads/{$locked->id}/{$index}.part";
            if ($disk->exists($path)) {
                $existingHash = hash_file('sha256', $disk->path($path));
                abort_unless(is_string($existingHash) && hash_equals($existingHash, $chunkHash), 409, 'Chunk index already contains different data.');
                $created = false;
            } else {
                abort_unless($disk->putFileAs("media/uploads/{$locked->id}", $chunk, "{$index}.part"), 500, 'Unable to store uploaded chunk.');
                $created = true;
            }
            $checksums = $locked->chunk_checksums ?? [];
            $existingChecksum = $checksums[(string) $index] ?? null;
            abort_if($existingChecksum && ! hash_equals($existingChecksum, $chunkHash), 409, 'Upload session chunk identity changed.');
            $checksums[(string) $index] = $chunkHash;
            $locked->update(['chunk_checksums' => $checksums]);
            return $created;
        });
        return response()->json(['data' => ['index' => $index, 'sha256' => $chunkHash, 'received' => true]], $created ? 201 : 200);
    }

    public function cancelUpload(Request $request, string $session, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $providerSession = MediaUploadSession::query()->whereKey($session)->where('user_id', $request->user()->id)->with('asset')->firstOrFail();
        if (in_array($providerSession->provider, ['s3', 'r2'], true)) {
            abort_unless(in_array($providerSession->status, ['uploading', 'completing', 'expired'], true), 409, 'Completed uploads cannot be cancelled.');
            if ($providerSession->asset && $providerSession->provider_video_id) {
                $s3Provider = app(\App\Services\Media\MediaProviderManager::class)->for($providerSession->provider);
                if ($s3Provider instanceof \App\Services\Media\S3MediaProvider) {
                    $s3Provider->abortMultipartUpload($providerSession->asset, (string) $providerSession->provider_video_id);
                }
            }
            DB::transaction(function () use ($request, $providerSession, $audit): void {
                $locked = MediaUploadSession::query()->whereKey($providerSession->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $locked->user_id === (int) $request->user()->id, 404);
                if ($locked->status !== 'cancelled') {
                    $locked->update(['status' => 'cancelled']);
                }
                if ($locked->asset) {
                    $locked->asset->forceFill(['upload_status' => 'cancelled', 'status' => 'failed', 'failure_code' => 'upload_cancelled'])->save();
                }
                $audit->record($request->user(), 'media.upload.cancelled', MediaUploadSession::class, $locked->id, ['provider' => $locked->provider], ['status' => 'cancelled']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'cancelled');
            });

            return response()->json(['data' => ['id' => $session, 'cancelled' => true]]);
        }
        if ($providerSession->provider === 'bunny') {
            abort_unless(in_array($providerSession->status, ['uploading', 'assembling', 'expired'], true), 409, 'Completed uploads cannot be cancelled.');
            abort_if($providerSession->asset && (($providerSession->asset->is_active_version && $providerSession->asset->status === 'ready') || $providerSession->asset->replacements()->exists() || $this->hasPublishedUsage($providerSession->asset)), 409, 'This Bunny video is retained by the media version lifecycle and cannot be deleted by cancelling the upload.');
            if ($providerSession->asset && ! $providerSession->asset->provider_deleted_at) {
                app(BunnyStreamProvider::class)->deleteVideo($providerSession->asset);
            }
            DB::transaction(function () use ($request, $providerSession, $audit): void {
                $locked = MediaUploadSession::query()->whereKey($providerSession->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $locked->user_id === (int) $request->user()->id, 404);
                if ($locked->status !== 'cancelled') $locked->update(['status' => 'cancelled']);
                if ($locked->asset) {
                    $locked->asset->forceFill(['upload_status' => 'cancelled', 'status' => 'failed', 'failure_code' => 'upload_cancelled', 'provider_deleted_at' => now()])->save();
                }
                $audit->record($request->user(), 'media.upload.cancelled', MediaUploadSession::class, $locked->id, ['provider' => 'bunny'], ['status' => 'cancelled']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'cancelled');
            });
            return response()->json(['data' => ['id' => $session, 'cancelled' => true]]);
        }
        $cancelled = DB::transaction(function () use ($request, $session, $audit): bool {
            $locked = MediaUploadSession::query()->whereKey($session)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->user_id === (int) $request->user()->id, 404);
            if (in_array($locked->status, ['cancelled', 'expired'], true)) return false;
            abort_unless(in_array($locked->status, ['uploading', 'assembling'], true), 409, 'Completed uploads cannot be cancelled.');
            $before = ['status' => $locked->status];
            $locked->update(['status' => 'cancelled']);
            $audit->record($request->user(), 'media.upload.cancelled', MediaUploadSession::class, $locked->id, $before, ['status' => 'cancelled']);
            app(MediaUploadBatchService::class)->markSession($locked->id, 'cancelled');
            return true;
        });
        if ($cancelled) Storage::disk('private')->deleteDirectory("media/uploads/{$session}");
        return response()->json(['data' => ['id' => $session, 'cancelled' => true]]);
    }

    public function completeUpload(Request $request, string $sessionId, FileUploadValidationService $uploads, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $priorityData = $request->validate(['priority' => ['sometimes', 'integer', 'min:1', 'max:255']]);
        $priority = (int) ($priorityData['priority'] ?? 100);
        $knownSession = MediaUploadSession::query()->whereKey($sessionId)->where('user_id', $request->user()->id)->firstOrFail();
        if ($knownSession->provider === 'bunny') {
            return $this->completeBunnyUpload($knownSession, $request, $audit, app(BunnyMediaSynchronizationService::class));
        }
        $disk = Storage::disk('private');
        $session = DB::transaction(function () use ($request, $sessionId): MediaUploadSession {
            $session = MediaUploadSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $session->user_id === (int) $request->user()->id, 404);
            abort_if($session->status !== 'uploading' || $session->expires_at->isPast(), 409, 'Upload session is no longer active.');
            $session->update(['status' => 'assembling']);
            return $session;
        });

        $assembled = tmpfile();
        abort_if($assembled === false, 500, 'Unable to assemble media upload.');
        $hash = hash_init('sha256');
        $total = 0;
        try {
            for ($index = 0; $index < $session->chunk_count; $index++) {
                $chunkPath = "media/uploads/{$session->id}/{$index}.part";
                abort_unless($disk->exists($chunkPath), 409, "Upload is missing chunk {$index}.");
                $stream = $disk->readStream($chunkPath);
                abort_if($stream === false, 500, 'Unable to read uploaded media chunk.');
                while (!feof($stream)) {
                    $buffer = fread($stream, 1024 * 1024);
                    if ($buffer === false) {
                        fclose($stream);
                        abort(500, 'Unable to assemble uploaded media.');
                    }
                    if ($buffer !== '') {
                        $total += strlen($buffer);
                        hash_update($hash, $buffer);
                        fwrite($assembled, $buffer);
                    }
                }
                fclose($stream);
            }
            $sha = hash_final($hash);
            abort_unless($total === (int) $session->total_size, 422, 'Assembled size does not match the upload declaration.');
            abort_if($session->expected_sha256 && !hash_equals($session->expected_sha256, $sha), 422, 'Media checksum verification failed.');
            $duplicate = MediaAsset::query()->where('sha256', $sha)->first();
            if ($duplicate) {
                MediaUploadSession::query()->whereKey($session->id)->where('status', 'assembling')->update(['status' => 'duplicate']);
                app(MediaUploadBatchService::class)->markSession($session->id, 'duplicate', (int) $duplicate->id);
                $disk->deleteDirectory("media/uploads/{$session->id}");
                return response()->json(['data' => [
                    'upload_complete' => false, 'duplicate' => true,
                    'existing_asset_id' => $duplicate->id, 'message' => 'This exact source file is already in the media library.',
                ]], 409);
            }
            $tempMeta = stream_get_meta_data($assembled);
            $path = $tempMeta['uri'];
            $uploaded = new UploadedFile($path, $session->original_name, mime_content_type($path) ?: null, null, true);
            $uploads->validate($uploaded, 'video');
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
            $assetDirectory = (string) Str::uuid();
            $sourcePath = "media/originals/{$assetDirectory}/source.".strtolower(pathinfo($session->original_name, PATHINFO_EXTENSION));
            $read = fopen($path, 'rb');
            $stored = $disk->put($sourcePath, $read);
            fclose($read);
            abort_unless($stored, 500, 'Unable to store uploaded media.');

            [$asset, $job] = DB::transaction(function () use ($request, $session, $sourcePath, $mime, $total, $sha, $audit, $priority): array {
                $locked = MediaUploadSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'assembling', 409, 'Upload is no longer available for completion.');
                $previous = $locked->replaces_asset_id
                    ? MediaAsset::query()->whereKey($locked->replaces_asset_id)->lockForUpdate()->firstOrFail()
                    : null;
                if ($previous) {
                    abort_unless(in_array($previous->status, ['ready', 'failed'], true), 409, 'Media asset became busy while replacement was uploading.');
                }
                $asset = MediaAsset::query()->create([
                    'replaces_asset_id' => $previous?->id, 'version' => $previous ? $previous->version + 1 : 1,
                    'is_active_version' => $previous === null,
                    'category' => $session->category, 'display_name' => $session->display_name,
                    'quality_status' => 'pending_inspection',
                    'uploaded_by' => $request->user()->id, 'original_name' => $session->original_name,
                    'disk' => 'private', 'source_path' => $sourcePath, 'mime_type' => $mime,
                    'extension' => strtolower(pathinfo($session->original_name, PATHINFO_EXTENSION)),
                    'size_bytes' => $total, 'sha256' => $sha, 'status' => 'queued',
                ]);
                $job = MediaProcessingJob::query()->create([
                    'media_asset_id' => $asset->id, 'type' => 'transcode', 'status' => 'queued',
                    'priority' => $priority,
                    'idempotency_key' => hash('sha256', 'transcode:'.$asset->id.':v'.$asset->version),
                ]);
                $locked->update(['status' => 'completed']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'completed', (int) $asset->id);
                $audit->record($request->user(), 'media.upload.completed', MediaAsset::class, $asset->id, null, ['version' => 1, 'size_bytes' => $total]);
                return [$asset, $job];
            });
            $transcodeProfile = \Illuminate\Support\Facades\Schema::hasTable('media_transcode_profiles')
                ? DB::table('media_transcode_profiles')->where('is_active', true)->orderByDesc('is_default')->first()
                : null;
            $eventPayload = ['media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority];
            if ($transcodeProfile) {
                $eventPayload['transcode_profile'] = [
                    'name' => $transcodeProfile->name,
                    'heights' => json_decode((string) $transcodeProfile->heights, true),
                    'video_codec' => $transcodeProfile->video_codec,
                    'audio_bitrate_kbps' => (int) $transcodeProfile->audio_bitrate_kbps,
                ];
            }
            $published = EventPublisher::publish('media.transcode.requested', $eventPayload, 'media-job-'.$job->id, $priority);
            if (!$published) {
                $job->update(['status' => 'failed', 'failure_code' => 'queue_unavailable', 'failure_message' => 'The processing queue did not accept the job.', 'completed_at' => now()]);
                $asset->update(['status' => 'failed', 'failure_code' => 'queue_unavailable']);
                $audit->record($request->user(), 'media.transcode.enqueue_failed', MediaAsset::class, $asset->id, ['status' => 'queued'], ['status' => 'failed'], 'failure');
            }
            $disk->deleteDirectory("media/uploads/{$session->id}");
            return response()->json(['data' => [
                ...$this->assetPayload($asset->fresh()->load(['processingJobs', 'assetTracks'])),
                'upload_complete' => true, 'processing_queue' => $published ? 'queued' : 'unavailable',
            ]], $published ? 201 : 202);
        } catch (\Throwable $exception) {
            MediaUploadSession::query()->whereKey($session->id)->where('status', 'assembling')->update(['status' => 'uploading']);
            if (isset($sourcePath)) {
                $disk->delete($sourcePath);
            }
            throw $exception;
        } finally {
            fclose($assembled);
        }
    }

    private function beginBunnyUpload(Request $request, string $name, int $size, string $category, string $displayName, ?int $replacesAssetId, ?string $sessionId, BunnyStreamProvider $provider): JsonResponse
    {
        if ($sessionId) {
            $session = MediaUploadSession::query()->whereKey($sessionId)->where('user_id', $request->user()->id)->where('provider', 'bunny')->with('asset')->firstOrFail();
            abort_unless($session->status === 'uploading' && ! $session->expires_at->isPast() && $session->asset, 409, 'Bunny upload session cannot be resumed.');
            abort_unless($session->original_name === $name && (int) $session->total_size === $size
                && $session->display_name === $displayName && $session->category === $category
                && $session->replaces_asset_id === $replacesAssetId, 409, 'Upload session cannot be resumed for this file.');
            return response()->json(['data' => $this->bunnyUploadPayload($session, $provider)]);
        }

        $existing = MediaUploadSession::query()->where('user_id', $request->user()->id)->where('provider', 'bunny')
            ->where('original_name', $name)->where('total_size', $size)->where('display_name', $displayName)
            ->where('replaces_asset_id', $replacesAssetId)->where('status', 'uploading')->where('expires_at', '>', now())
            ->with('asset')->latest('created_at')->first();
        if ($existing?->asset) return response()->json(['data' => $this->bunnyUploadPayload($existing, $provider)]);

        $asset = MediaAsset::query()->create([
            'replaces_asset_id' => $replacesAssetId, 'version' => 1 + (int) ($replacesAssetId ? MediaAsset::query()->findOrFail($replacesAssetId)->version : 0),
            'is_active_version' => $replacesAssetId === null, 'category' => $category, 'display_name' => $displayName,
            'quality_status' => 'pending_inspection', 'uploaded_by' => $request->user()->id,
            'original_name' => $name, 'disk' => 'bunny-stream', 'source_path' => 'pending-provider-upload',
            'mime_type' => $this->videoMimeType($name), 'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'size_bytes' => $size, 'sha256' => null, 'status' => 'uploaded', 'upload_status' => 'pending',
            'processing_provider' => 'bunny', 'delivery_provider' => 'bunny',
            'provider_library_id' => (string) config('media_providers.bunny.library_id'),
        ]);
        $remote = null;
        try {
            $remote = $provider->createVideo($asset);
            $asset->forceFill(['provider_video_id' => $remote['guid'], 'source_path' => 'bunny/'.$remote['guid'].'/original', 'upload_status' => 'uploading'])->save();
            $session = MediaUploadSession::query()->create([
                'id' => (string) Str::uuid(), 'user_id' => $request->user()->id, 'media_asset_id' => $asset->id,
                'provider' => 'bunny', 'provider_video_id' => $remote['guid'], 'original_name' => $name,
                'display_name' => $displayName, 'category' => $category, 'total_size' => $size,
                'chunk_size' => 0, 'chunk_count' => 1, 'replaces_asset_id' => $replacesAssetId,
                'status' => 'uploading', 'expires_at' => now()->addSeconds((int) config('media_providers.bunny.upload_expiry_seconds', 86400)),
            ]);
            $job = $asset->processingJobs()->create([
                'type' => 'transcode', 'status' => 'queued', 'idempotency_key' => hash('sha256', 'bunny-transcode:'.$asset->id.':v'.$asset->version),
            ]);
            return response()->json(['data' => $this->bunnyUploadPayload($session->load('asset'), $provider)], 201);
        } catch (\Throwable $exception) {
            $remoteDeleted = false;
            if (filled($remote['guid'] ?? null)) {
                try {
                    $provider->deleteVideoGuid((string) $remote['guid']);
                    $remoteDeleted = true;
                } catch (\Throwable $cleanupException) {
                    \Illuminate\Support\Facades\Log::warning('Bunny Stream initialization cleanup failed.', [
                        'media_asset_id' => $asset->id, 'exception' => $cleanupException::class,
                    ]);
                }
                MediaUploadSession::query()->where('provider', 'bunny')->where('provider_video_id', (string) $remote['guid'])
                    ->where('status', 'uploading')->update(['status' => 'cancelled', 'updated_at' => now()]);
            }
            $asset->forceFill([
                'status' => 'failed', 'upload_status' => 'failed',
                'failure_code' => 'provider_upload_initialization_failed',
                'provider_deleted_at' => $remoteDeleted ? now() : null,
            ])->save();
            \Illuminate\Support\Facades\Log::warning('Bunny Stream upload initialization failed.', [
                'media_asset_id' => $asset->id, 'exception' => $exception::class,
            ]);
            return response()->json(['message' => 'The Bunny Stream upload could not be initialized.'], 502);
        }
    }

    private function completeBunnyUpload(MediaUploadSession $session, Request $request, AdminAuditLogger $audit, BunnyMediaSynchronizationService $synchronizer): JsonResponse
    {
        $asset = $session->asset;
        abort_unless($asset && (int) $asset->uploaded_by === (int) $request->user()->id, 404);
        abort_unless($asset->processing_provider === 'bunny' && $asset->provider_video_id === $session->provider_video_id, 409, 'Upload provider identity mismatch.');
        abort_if($session->status === 'completed', 409, 'This Bunny upload was already completed.');
        abort_unless($session->status === 'uploading' && ! $session->expires_at->isPast(), 409, 'Upload session is no longer active.');
        try {
            $remote = app(BunnyStreamProvider::class)->getVideo($asset);
            abort_unless((string) ($remote['guid'] ?? '') === (string) $asset->provider_video_id, 409, 'Bunny has not confirmed the uploaded video.');
            $job = $asset->processingJobs()->where('type', 'transcode')->latest('id')->firstOrFail();
            DB::transaction(function () use ($session, $job, $audit, $request): void {
                $locked = MediaUploadSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'uploading', 409, 'Upload session changed before completion.');
                $locked->update(['status' => 'completed']);
                app(MediaUploadBatchService::class)->markSession($locked->id, 'completed', (int) $session->media_asset_id);
                $job->update(['status' => 'processing', 'started_at' => now(), 'stage' => 'provider_encoding']);
                $audit->record($request->user(), 'media.upload.completed', MediaAsset::class, $session->media_asset_id, ['provider' => 'bunny'], ['provider_video_id' => $session->provider_video_id]);
            });
            $asset = $synchronizer->synchronize($asset);
            return response()->json(['data' => [...$this->assetPayload($asset->load(['processingJobs', 'assetTracks'])), 'upload_complete' => true, 'processing_queue' => 'provider']]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::notice('Bunny upload completion is awaiting provider confirmation.', ['media_asset_id' => $asset->id, 'exception' => $exception::class]);
            return response()->json(['message' => 'Bunny has not confirmed this upload yet. Retry completion after the upload finishes.'], 409);
        }
    }

    private function bunnyUploadPayload(MediaUploadSession $session, BunnyStreamProvider $provider): array
    {
        abort_unless($session->asset && $session->asset->provider_video_id === $session->provider_video_id, 409, 'Provider upload identity mismatch.');
        return [
            'id' => $session->id, 'provider' => 'bunny', 'asset_id' => $session->media_asset_id,
            'chunk_size' => 0, 'chunk_count' => 1, 'received_chunks' => [],
            'expires_at' => $session->expires_at->toIso8601String(),
            'tus' => $provider->authorizeUpload($session->asset),
        ];
    }

    private function videoMimeType(string $filename): string
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
            'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo', 'mpeg', 'mpg' => 'video/mpeg',
            default => 'application/octet-stream',
        };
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
        return response()->json(['data' => $this->assetPayload($updated->load(['processingJobs', 'assetTracks']))]);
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

    public function addTrack(Request $request, MediaAsset $asset, FileUploadValidationService $uploads, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:subtitle,audio'],
            'language' => ['required', 'string', 'regex:/^[a-zA-Z]{2,3}([-_][a-zA-Z0-9]{2,8})?$/'],
            'display_name' => ['sometimes', 'string', 'max:255'],
            'role' => ['sometimes', 'string', 'in:main,dub,commentary,description,captions,forced,other'],
            'is_default' => ['sometimes', 'boolean'], 'is_forced' => ['sometimes', 'boolean'],
            'is_accessibility' => ['sometimes', 'boolean'], 'is_original' => ['sometimes', 'boolean'],
            'is_dubbed' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:255'],
            'file' => ['required', 'file', 'max:51200'],
        ]);
        $priority = (int) ($data['priority'] ?? 100);
        $permission = $data['kind'] === 'subtitle' ? 'media.subtitles.manage' : 'media.audio.manage';
        abort_unless(ExplicitPermission::allows($request->user(), $permission), 403);
        if ($asset->processing_provider === 'bunny') {
            abort_if($data['kind'] === 'audio', 501, 'Audio track upload to Bunny Stream is not supported by the current provider adapter. No local-only track was created.');
            abort_unless(in_array($asset->status, ['uploaded', 'ready', 'failed'], true), 409, 'Wait for current media processing to finish before changing tracks.');
            $role = $data['role'] ?? 'main';
            $lang = strtolower($data['language']);
            abort_if($asset->assetTracks()->where('kind', 'subtitle')->where('language', $lang)->where('role', $role)->exists(), 409, 'This track role and language already exists.');
            abort_if($asset->assetTracks()->where('kind', 'subtitle')->count() >= 8, 422, 'The maximum number of tracks for this type has been reached.');
            $file = $request->file('file');
            $uploads->validate($file, 'subtitle');
            $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
            $displayName = $data['display_name'] ?? pathinfo($filename, PATHINFO_FILENAME);
            $captionsContent = (string) file_get_contents($file->getRealPath());
            app(BunnyStreamProvider::class)->addCaption($asset, $lang, $displayName, $captionsContent);
            $track = DB::transaction(function () use ($request, $asset, $data, $file, $filename, $displayName, $role, $lang, $audit): MediaAssetTrack {
                $lockedAsset = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
                if ((bool) ($data['is_default'] ?? false)) {
                    $lockedAsset->assetTracks()->where('kind', 'subtitle')->update(['is_default' => false]);
                }
                $track = MediaAssetTrack::query()->create([
                    'media_asset_id' => $lockedAsset->id, 'uploaded_by' => $request->user()->id,
                    'kind' => 'subtitle', 'language' => $lang,
                    'display_name' => $displayName, 'role' => $role,
                    'is_default' => (bool) ($data['is_default'] ?? false), 'is_forced' => (bool) ($data['is_forced'] ?? false),
                    'is_accessibility' => (bool) ($data['is_accessibility'] ?? false), 'is_original' => (bool) ($data['is_original'] ?? false),
                    'is_dubbed' => (bool) ($data['is_dubbed'] ?? false), 'sort_order' => (int) ($data['sort_order'] ?? 0),
                    'original_name' => $filename, 'disk' => 'bunny-stream', 'path' => "bunny://{$lockedAsset->provider_video_id}/captions/{$lang}",
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'size_bytes' => $file->getSize(),
                ]);
                $audit->record($request->user(), 'media.track.added', MediaAssetTrack::class, $track->id, null, [
                    'media_asset_id' => $lockedAsset->id, 'kind' => 'subtitle', 'language' => $lang, 'provider' => 'bunny',
                ]);
                return $track;
            });
            return response()->json(['data' => [...$this->trackPayload($track), 'processing_queue' => 'provider_managed']], 201);
        }
        abort_unless(in_array($asset->status, ['uploaded', 'ready', 'failed'], true), 409, 'Wait for current media processing to finish before changing tracks.');
        $role = $data['role'] ?? 'main';
        abort_if($asset->assetTracks()->where('kind', $data['kind'])->where('language', strtolower($data['language']))->where('role', $role)->exists(), 409, 'This track role and language already exists.');
        abort_if($asset->assetTracks()->where('kind', $data['kind'])->count() >= 8, 422, 'The maximum number of tracks for this type has been reached.');
        $file = $request->file('file');
        $uploads->validate($file, $data['kind']);
        $extension = strtolower($file->getClientOriginalExtension());
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $path = "media/tracks/{$asset->id}/".(string) Str::uuid().".{$extension}";
        $storedPath = Storage::disk('private')->putFileAs(dirname($path), $file, basename($path));
        abort_unless(is_string($storedPath) && $storedPath === $path, 500, 'The uploaded track could not be stored.');

        try {
            [$track, $job, $wasReady] = DB::transaction(function () use ($request, $asset, $data, $file, $filename, $path, $audit, $role, $priority): array {
                $lockedAsset = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($lockedAsset->status, ['uploaded', 'ready', 'failed'], true), 409, 'Wait for current media processing to finish before changing tracks.');
                abort_if($lockedAsset->assetTracks()->where('kind', $data['kind'])->where('language', strtolower($data['language']))->where('role', $role)->exists(), 409, 'This track role and language already exists.');
                abort_if($lockedAsset->assetTracks()->where('kind', $data['kind'])->count() >= 8, 422, 'The maximum number of tracks for this type has been reached.');
                $kind = $data['kind'];
                if ((bool) ($data['is_default'] ?? false)) $lockedAsset->assetTracks()->where('kind', $kind)->update(['is_default' => false]);
                $track = MediaAssetTrack::query()->create([
                    'media_asset_id' => $asset->id, 'uploaded_by' => $request->user()->id,
                    'kind' => $data['kind'], 'language' => strtolower($data['language']),
                    'display_name' => $data['display_name'] ?? pathinfo($filename, PATHINFO_FILENAME), 'role' => $role,
                    'is_default' => (bool) ($data['is_default'] ?? false), 'is_forced' => (bool) ($data['is_forced'] ?? false),
                    'is_accessibility' => (bool) ($data['is_accessibility'] ?? false), 'is_original' => (bool) ($data['is_original'] ?? false),
                    'is_dubbed' => (bool) ($data['is_dubbed'] ?? false), 'sort_order' => (int) ($data['sort_order'] ?? 0),
                    'original_name' => $filename, 'disk' => 'private', 'path' => $path,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'size_bytes' => $file->getSize(),
                ]);
                $audit->record($request->user(), 'media.track.added', MediaAssetTrack::class, $track->id, null, [
                    'media_asset_id' => $asset->id, 'kind' => $track->kind, 'language' => $track->language,
                ]);
                $job = null;
                $wasReady = $lockedAsset->status === 'ready' && filled($lockedAsset->rendition_path);
                if ($wasReady || $lockedAsset->status === 'failed') {
                    $job = MediaProcessingJob::query()->create([
                        'media_asset_id' => $lockedAsset->id, 'type' => 'transcode', 'status' => 'queued',
                        'priority' => $priority,
                        'idempotency_key' => hash('sha256', 'track-update:'.$lockedAsset->id.':'.$track->id),
                    ]);
                    if (! $wasReady) $lockedAsset->update(['status' => 'queued', 'failure_code' => null]);
                }
                return [$track, $job, $wasReady];
            });
        } catch (\Throwable $exception) {
            Storage::disk('private')->delete($path);
            throw $exception;
        }
        if ($job) {
            $published = EventPublisher::publish('media.transcode.requested', [
                'media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority,
            ], 'media-job-'.$job->id, $priority);
            if (!$published) {
                $job->update(['status' => 'failed', 'failure_code' => 'queue_unavailable', 'failure_message' => 'The processing queue did not accept the track update.', 'completed_at' => now()]);
                if (! $wasReady) $asset->update(['status' => 'failed', 'failure_code' => 'queue_unavailable']);
            }
        }
        return response()->json(['data' => [...$this->trackPayload($track), 'processing_queue' => $job ? ($published ? 'queued' : 'unavailable') : 'not_required']], 201);
    }

    public function deleteTrack(Request $request, MediaAsset $asset, int $track, AdminAuditLogger $audit): JsonResponse
    {
        $record = $asset->assetTracks()->whereKey($track)->firstOrFail();
        $permission = $record->kind === 'subtitle' ? 'media.subtitles.manage' : 'media.audio.manage';
        abort_unless(ExplicitPermission::allows($request->user(), $permission), 403);
        if ($asset->processing_provider === 'bunny') {
            abort_if($record->kind === 'audio', 501, 'Audio track removal from Bunny Stream is not supported by the current provider adapter.');
            app(BunnyStreamProvider::class)->deleteCaption($asset, (string) $record->language);
            DB::transaction(function () use ($request, $record, $asset, $audit): void {
                $lockedAsset = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
                abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
                $lockedRecord = $lockedAsset->assetTracks()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                $before = ['media_asset_id' => $lockedAsset->id, 'kind' => $lockedRecord->kind, 'language' => $lockedRecord->language, 'role' => $lockedRecord->role];
                $lockedRecord->delete();
                $audit->record($request->user(), 'media.track.removed', MediaAssetTrack::class, $lockedRecord->id, $before, null);
            });
            return response()->json(['data' => ['deleted' => true, 'active_rendition_preserved' => true, 'processing_queue' => 'provider_managed']]);
        }
        $priorityData = $request->validate(['priority' => ['sometimes', 'integer', 'min:1', 'max:255']]);
        $priority = (int) ($priorityData['priority'] ?? 100);
        [$job, $wasReady] = DB::transaction(function () use ($request, $record, $asset, $audit, $priority): array {
            $lockedAsset = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
            $lockedRecord = $lockedAsset->assetTracks()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $wasReady = $lockedAsset->status === 'ready' && filled($lockedAsset->rendition_path);
            $before = ['media_asset_id' => $lockedAsset->id, 'kind' => $lockedRecord->kind, 'language' => $lockedRecord->language, 'role' => $lockedRecord->role];
            $lockedRecord->delete();
            $job = null;
            if ($wasReady) {
                $job = MediaProcessingJob::query()->create([
                    'media_asset_id' => $lockedAsset->id, 'type' => 'transcode', 'status' => 'queued',
                    'priority' => $priority,
                    'idempotency_key' => hash('sha256', 'track-remove:'.$lockedAsset->id.':'.$lockedRecord->id.':'.now()->timestamp),
                ]);
            }
            $audit->record($request->user(), 'media.track.removed', MediaAssetTrack::class, $lockedRecord->id, $before, null);
            return [$job, $wasReady];
        });
        $published = null;
        if ($job) {
            $transcodeProfile = \Illuminate\Support\Facades\Schema::hasTable('media_transcode_profiles')
                ? DB::table('media_transcode_profiles')->where('is_active', true)->orderByDesc('is_default')->first()
                : null;
            $eventPayload = ['media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority];
            if ($transcodeProfile) {
                $eventPayload['transcode_profile'] = [
                    'name' => $transcodeProfile->name,
                    'heights' => json_decode((string) $transcodeProfile->heights, true),
                    'video_codec' => $transcodeProfile->video_codec,
                    'audio_bitrate_kbps' => (int) $transcodeProfile->audio_bitrate_kbps,
                ];
            }
            $published = EventPublisher::publish('media.transcode.requested', $eventPayload, 'media-job-'.$job->id, $priority);
            if (! $published) $job->update(['status' => 'failed', 'failure_code' => 'queue_unavailable', 'failure_message' => 'The processing queue did not accept the track update.', 'completed_at' => now()]);
        }
        return response()->json(['data' => ['deleted' => true, 'active_rendition_preserved' => $wasReady, 'processing_queue' => $job ? ($published ? 'queued' : 'unavailable') : 'not_required']]);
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
            abort_if($this->hasPublishedUsage($locked), 409, 'This asset is required by published content. Detach it through the content review workflow before archiving.');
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

    public function proposeReplacement(Request $request, MediaAsset $asset, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.version.activate'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $data = $request->validate([
            'content_type' => ['required', 'string', 'in:entertainment,episode,video'],
            'content_id' => ['required', 'string', 'max:64'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        abort_unless($asset->status === 'ready' && $asset->quality_status === 'approved', 409, 'Only ready, QC-approved media assets can be proposed for published content replacement.');
        abort_unless(app(MediaReadinessService::class)->inspect($asset)['ready'], 409, 'The proposed media asset failed technical readiness checks.');

        $contentModel = match ($data['content_type']) {
            'episode' => Episode::class,
            'video' => Video::class,
            default => Entertainment::class,
        };
        $content = $contentModel::query()->findOrFail($data['content_id']);
        abort_unless((bool) $content->status, 409, 'Draft content does not require a replacement approval request.');

        $replacementId = DB::transaction(function () use ($request, $asset, $content, $data, $audit): int {
            $duplicate = DB::table('media_replacement_requests')
                ->where('content_type', $data['content_type'])
                ->where('content_id', (string) $content->getKey())
                ->where('proposed_media_asset_id', $asset->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->exists();
            abort_if($duplicate, 409, 'A pending replacement request already exists for this content and asset.');

            $now = now('UTC');
            $id = DB::table('media_replacement_requests')->insertGetId([
                'content_type' => $data['content_type'],
                'content_id' => (string) $content->getKey(),
                'current_media_asset_id' => $content->media_asset_id,
                'proposed_media_asset_id' => $asset->id,
                'status' => 'pending',
                'requested_by' => $request->user()->id,
                'review_notes' => $data['notes'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $audit->record($request->user(), 'media.replacement.proposed', MediaAsset::class, $asset->id, [
                'content_type' => $data['content_type'],
                'content_id' => (string) $content->getKey(),
                'current_media_asset_id' => $content->media_asset_id,
            ], [
                'replacement_request_id' => $id,
                'proposed_media_asset_id' => $asset->id,
            ]);

            return $id;
        }, 3);

        $row = DB::table('media_replacement_requests')->where('id', $replacementId)->first();

        return response()->json(['data' => $row], 201);
    }

    public function replacementRequests(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:pending,approved,rejected'],
            'content_type' => ['sometimes', 'string', 'in:entertainment,episode,video'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = DB::table('media_replacement_requests')->orderByDesc('created_at')->orderByDesc('id');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['content_type'])) {
            $query->where('content_type', $filters['content_type']);
        }

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();

        return response()->json([
            'data' => $items->items(),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function approveReplacement(Request $request, int $replacement, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $data = $request->validate(['notes' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        $updated = DB::transaction(function () use ($request, $replacement, $data, $audit): object {
            $row = DB::table('media_replacement_requests')->where('id', $replacement)->lockForUpdate()->first();
            abort_unless($row !== null, 404, 'Replacement request not found.');
            abort_unless($row->status === 'pending', 409, 'Only pending replacement requests can be approved.');
            abort_if((int) $row->requested_by === (int) $request->user()->id, 409, 'A different administrator must approve this replacement request.');

            $proposed = MediaAsset::query()->whereKey($row->proposed_media_asset_id)->lockForUpdate()->firstOrFail();
            abort_unless($proposed->status === 'ready' && $proposed->quality_status === 'approved', 409, 'The proposed media asset must be ready and QC-approved.');
            abort_unless(app(MediaReadinessService::class)->inspect($proposed)['ready'], 409, 'The proposed media asset failed technical readiness checks.');

            $contentModel = match ($row->content_type) {
                'episode' => Episode::class,
                'video' => Video::class,
                default => Entertainment::class,
            };
            $content = $contentModel::query()->whereKey($row->content_id)->lockForUpdate()->firstOrFail();
            $previousMediaAssetId = $content->media_asset_id;
            $content->forceFill(['media_asset_id' => $proposed->id])->save();

            $chainIds = $this->versionChain($proposed)->pluck('id')->all();
            if ($chainIds !== []) {
                MediaAsset::query()->whereIn('id', $chainIds)->update(['is_active_version' => false]);
            }
            MediaAsset::query()->whereKey($proposed->id)->update(['is_active_version' => true]);

            $now = now('UTC');
            DB::table('media_replacement_requests')->where('id', $replacement)->update([
                'status' => 'approved',
                'reviewed_by' => $request->user()->id,
                'review_notes' => $data['notes'] ?? $row->review_notes,
                'reviewed_at' => $now,
                'applied_at' => $now,
                'updated_at' => $now,
            ]);

            $audit->record($request->user(), 'media.replacement.approved', MediaAsset::class, $proposed->id, [
                'replacement_request_id' => $replacement,
                'content_type' => $row->content_type,
                'content_id' => $row->content_id,
                'media_asset_id' => $previousMediaAssetId,
            ], [
                'replacement_request_id' => $replacement,
                'media_asset_id' => $proposed->id,
                'status' => 'approved',
            ]);

            return DB::table('media_replacement_requests')->where('id', $replacement)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function rejectReplacement(Request $request, int $replacement, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.quality.review'), 403);
        abort_unless(Schema::hasTable('media_replacement_requests'), 503, 'Replacement request storage is unavailable.');

        $data = $request->validate(['notes' => ['required', 'string', 'min:3', 'max:2000']]);

        $updated = DB::transaction(function () use ($request, $replacement, $data, $audit): object {
            $row = DB::table('media_replacement_requests')->where('id', $replacement)->lockForUpdate()->first();
            abort_unless($row !== null, 404, 'Replacement request not found.');
            abort_unless($row->status === 'pending', 409, 'Only pending replacement requests can be rejected.');

            $now = now('UTC');
            DB::table('media_replacement_requests')->where('id', $replacement)->update([
                'status' => 'rejected',
                'reviewed_by' => $request->user()->id,
                'review_notes' => $data['notes'],
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);

            $audit->record($request->user(), 'media.replacement.rejected', MediaAsset::class, $row->proposed_media_asset_id, [
                'replacement_request_id' => $replacement,
                'status' => 'pending',
            ], [
                'replacement_request_id' => $replacement,
                'status' => 'rejected',
            ]);

            return DB::table('media_replacement_requests')->where('id', $replacement)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function artworkIndex(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.view'), 403);
        $filters = $request->validate([
            'category' => ['sometimes', 'string', 'in:poster,backdrop,thumbnail,artwork'],
            'search' => ['sometimes', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = MediaAsset::query()
            ->whereIn('category', ['poster', 'backdrop', 'thumbnail', 'artwork'])
            ->with('uploader:id,username,first_name,last_name')
            ->orderByDesc('created_at');

        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn (Builder $builder) => $builder->where('original_name', 'like', $term)->orWhere('display_name', 'like', $term));
        }

        $items = $query->paginate($filters['per_page'] ?? 25)->withQueryString();

        return response()->json([
            'data' => $items->getCollection()->map(fn (MediaAsset $asset): array => $this->assetPayload($asset)),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function uploadArtwork(Request $request, FileUploadValidationService $uploads, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.upload'), 403);
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'category' => ['required', 'string', 'in:poster,backdrop,thumbnail,artwork'],
            'display_name' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $uploads->validate($file, 'image');

        $imageInfo = @getimagesize($file->getRealPath());
        abort_unless(is_array($imageInfo) && ($imageInfo[0] ?? 0) > 0 && ($imageInfo[1] ?? 0) > 0, 422, 'Uploaded artwork is not a valid image.');
        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];

        $sha256 = hash_file('sha256', $file->getRealPath());
        abort_unless(is_string($sha256), 500, 'Unable to hash uploaded artwork.');

        $originalName = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $extension = strtolower($file->getClientOriginalExtension() ?: pathinfo($originalName, PATHINFO_EXTENSION));
        $displayName = trim((string) ($data['display_name'] ?? pathinfo($originalName, PATHINFO_FILENAME)));
        abort_if($displayName === '', 422, 'Enter a display name for the artwork.');

        $relativePath = 'media/artwork/'.(string) Str::uuid().'.'.$extension;
        $stored = Storage::disk('private')->putFileAs(dirname($relativePath), $file, basename($relativePath));
        abort_unless(is_string($stored) && $stored === $relativePath, 500, 'Unable to store uploaded artwork.');

        try {
            $asset = DB::transaction(function () use ($request, $data, $file, $originalName, $extension, $displayName, $relativePath, $sha256, $width, $height, $audit): MediaAsset {
                $asset = MediaAsset::query()->create([
                    'version' => 1,
                    'is_active_version' => true,
                    'category' => $data['category'],
                    'display_name' => $displayName,
                    'description' => $data['description'] ?? null,
                    'quality_status' => 'approved',
                    'quality_reviewed_by' => $request->user()->id,
                    'quality_reviewed_at' => now('UTC'),
                    'uploaded_by' => $request->user()->id,
                    'original_name' => $originalName,
                    'disk' => 'private',
                    'source_path' => $relativePath,
                    'mime_type' => $file->getMimeType() ?: ($imageInfo['mime'] ?? 'image/jpeg'),
                    'extension' => $extension,
                    'size_bytes' => (int) $file->getSize(),
                    'sha256' => $sha256,
                    'status' => 'ready',
                    'ready_at' => now('UTC'),
                    'metadata' => [
                        'width' => $width,
                        'height' => $height,
                        'Streams' => [['codec_type' => 'image', 'width' => $width, 'height' => $height]],
                    ],
                ]);

                $audit->record($request->user(), 'media.artwork.uploaded', MediaAsset::class, $asset->id, null, [
                    'category' => $asset->category,
                    'width' => $width,
                    'height' => $height,
                    'size_bytes' => $asset->size_bytes,
                ]);

                return $asset;
            });
        } catch (\Throwable $exception) {
            Storage::disk('private')->delete($relativePath);
            throw $exception;
        }

        return response()->json(['data' => $this->assetPayload($asset->load('uploader:id,username,first_name,last_name'))], 201);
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

    private function ownedActiveSession(Request $request, string $id): MediaUploadSession
    {
        return MediaUploadSession::query()->whereKey($id)->where('user_id', $request->user()->id)
            ->where('status', 'uploading')->where('expires_at', '>', now())->firstOrFail();
    }

    private function previewUrl(MediaAsset $asset, string $file): string
    {
        return \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'admin.media.preview.file', now()->addSeconds(120), ['asset' => $asset->id, 'file' => $file]
        );
    }

    private function normalizePreviewPath(string $file): string
    {
        abort_if($file === '' || str_contains($file, "\0") || str_contains($file, '\\') || str_starts_with($file, '/'), 404);
        $segments = explode('/', $file);
        abort_if(in_array('.', $segments, true) || in_array('..', $segments, true) || in_array('', $segments, true), 404);
        abort_unless(in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['m3u8', 'mpd', 'ts', 'm4s', 'mp4', 'm4a', 'aac', 'vtt'], true), 404);
        return $file;
    }

    private function versionChain(MediaAsset $asset): \Illuminate\Support\Collection
    {
        $ids = [];
        $cursor = MediaAsset::withTrashed()->findOrFail($asset->id);
        while ($cursor && ! in_array($cursor->id, $ids, true) && count($ids) < 100) {
            $ids[] = $cursor->id;
            $cursor = $cursor->replaces_asset_id ? MediaAsset::withTrashed()->find($cursor->replaces_asset_id) : null;
        }
        $frontier = $ids;
        while ($frontier !== [] && count($ids) < 100) {
            $children = MediaAsset::withTrashed()->whereIn('replaces_asset_id', $frontier)->pluck('id')->all();
            $frontier = array_values(array_diff($children, $ids));
            $ids = array_merge($ids, $frontier);
        }
        return MediaAsset::withTrashed()->whereIn('id', $ids)->orderBy('version')->orderBy('id')->get();
    }

    private function setActiveVersion(
        Request $request,
        MediaAsset $contextAsset,
        MediaAsset $target,
        MediaReadinessService $readiness,
        AdminAuditLogger $audit,
        string $action
    ): JsonResponse {
        $versions = $this->versionChain($contextAsset);
        abort_unless($versions->contains('id', $target->id), 404);
        abort_unless($target->status === 'ready' && $target->quality_status === 'approved', 409, 'Only a ready, quality-approved version can be activated.');
        abort_unless($readiness->inspect($target)['ready'], 409, 'The selected version failed technical readiness checks.');
        $ids = $versions->pluck('id')->all();
        $updatedContent = 0;
        DB::transaction(function () use ($request, $target, $ids, $audit, $action, &$updatedContent): void {
            $lockedVersions = MediaAsset::withTrashed()->whereIn('id', $ids)->lockForUpdate()->get();
            abort_unless($lockedVersions->contains(fn (MediaAsset $item): bool => (int) $item->id === (int) $target->id), 404);
            foreach ([Entertainment::class, Episode::class, Video::class] as $model) {
                $contentRows = $model::query()->whereIn('media_asset_id', $ids)->lockForUpdate()->get(['id', 'status', 'media_asset_id']);
                abort_if($contentRows->contains(fn ($content): bool => (bool) $content->status), 409, 'Published titles require the content review and publication workflow before activating a different source version.');
                foreach ($contentRows as $content) {
                    if ((int) $content->media_asset_id !== (int) $target->id) {
                        $content->forceFill(['media_asset_id' => $target->id])->save();
                        $updatedContent++;
                    }
                }
            }
            MediaAsset::query()->whereIn('id', $ids)->update(['is_active_version' => false]);
            $target->newQuery()->whereKey($target->id)->update(['is_active_version' => true]);
            $audit->record($request->user(), $action, MediaAsset::class, $target->id,
                ['active_versions' => $lockedVersions->where('is_active_version', true)->pluck('id')->all()],
                ['active_version' => $target->id, 'draft_content_updated' => $updatedContent]);
        }, 3);
        return response()->json(['data' => ['active_version_id' => $target->id, 'draft_content_updated' => $updatedContent]]);
    }

    private function hasPublishedUsage(MediaAsset $asset): bool
    {
        foreach ([Entertainment::class, Episode::class, Video::class] as $model) {
            if ($model::query()->where('media_asset_id', $asset->id)->where('status', 1)->exists()) return true;
        }
        return false;
    }

    private function uploadPayload(MediaUploadSession $session): array
    {
        $directory = "media/uploads/{$session->id}";
        $files = Storage::disk('private')->files($directory);
        $received = collect($files)->map(fn (string $file): ?int => preg_match('/\/(\d+)\.part$/', $file, $matches) ? (int) $matches[1] : null)
            ->filter(fn ($index): bool => $index !== null)->sort()->values()->all();
        return [
            'id' => $session->id, 'chunk_size' => $session->chunk_size,
            'chunk_count' => $session->chunk_count, 'received_chunks' => $received,
            'chunk_checksums' => $session->chunk_checksums ?? [], 'category' => $session->category,
            'display_name' => $session->display_name, 'replaces_asset_id' => $session->replaces_asset_id,
            'expires_at' => $session->expires_at->toIso8601String(),
        ];
    }

    private function bunnyThumbnailUrl(MediaAsset $asset): ?string
    {
        if (! $asset->provider_video_id || $asset->status !== 'ready') return null;
        try {
            return app(BunnyStreamProvider::class)->authorizeFile($asset, 'thumbnail.jpg', (int) config('media_providers.bunny.preview_token_ttl', 300))['url'];
        } catch (\Throwable) {
            return null;
        }
    }

    private function assetPayload(MediaAsset $asset, bool $includePreview = false): array
    {
        $attachments = collect();
        foreach (['entertainments' => 'entertainment', 'episodes' => 'episode', 'videos' => 'video'] as $relation => $type) {
            if ($asset->relationLoaded($relation)) {
                $attachments = $attachments->concat($asset->getRelation($relation)->map(fn ($content) => [
                    'id' => (string) $content->id, 'title' => (string) $content->name, 'type' => $type,
                    'status' => (bool) $content->status ? 'published' : 'draft',
                ]));
            }
        }
        $metadata = $asset->metadata ?? [];
        $videoStream = collect($metadata['Streams'] ?? [])->first(fn ($stream) => ($stream['codec_type'] ?? null) === 'video');
        $audioStream = collect($metadata['Streams'] ?? [])->first(fn ($stream) => ($stream['codec_type'] ?? null) === 'audio');
        $providerMetadata = $asset->provider_metadata ?? [];
        $width = (int) ($videoStream['width'] ?? $providerMetadata['width'] ?? 0);
        $height = (int) ($videoStream['height'] ?? $providerMetadata['height'] ?? 0);
        $aspectRatio = $width > 0 && $height > 0 ? $this->aspectRatio($width, $height) : null;
        return [
            'id' => $asset->id, 'display_name' => $asset->display_name, 'category' => $asset->category,
            'processing_provider' => $asset->processing_provider ?: 'local', 'delivery_provider' => $asset->delivery_provider ?: 'local',
            'provider_video_id' => $asset->provider_video_id, 'provider_library_id' => $asset->provider_library_id,
            'provider_status' => $asset->provider_status, 'provider_error_code' => $asset->provider_error_code,
            'provider_metadata' => $asset->provider_metadata,
            'provider_synced_at' => $asset->provider_synced_at?->toIso8601String(), 'upload_status' => $asset->upload_status,
            'description' => $asset->description, 'original_name' => $asset->original_name, 'mime_type' => $asset->mime_type,
            'extension' => $asset->extension, 'size_bytes' => $asset->size_bytes, 'status' => $asset->status,
            'thumbnail_url' => $includePreview && $asset->processing_provider === 'bunny'
                ? $this->bunnyThumbnailUrl($asset) : ($includePreview && $asset->disk === 'private' && filled($asset->rendition_path)
                    ? $this->previewUrl($asset, 'poster.jpg') : null),
            'version' => $asset->version, 'metadata' => $metadata, 'tracks' => $asset->tracks,
            'duration_seconds' => is_numeric($metadata['Format']['duration'] ?? null) ? (float) $metadata['Format']['duration'] : (is_numeric($providerMetadata['duration'] ?? null) ? (float) $providerMetadata['duration'] : null),
            'resolution' => $width > 0 && $height > 0 ? $width.'x'.$height : null,
            'aspect_ratio' => $aspectRatio, 'frame_rate' => $videoStream['avg_frame_rate'] ?? $videoStream['r_frame_rate'] ?? null,
            'codec' => $videoStream['codec_name'] ?? null, 'audio_codec' => $audioStream['codec_name'] ?? null,
            'bitrate' => $metadata['Format']['bit_rate'] ?? null,
            'storage_provider' => $asset->disk,
            'checksum' => $asset->relationLoaded('processingJobs') ? $asset->sha256 : null,
            'quality_status' => $asset->quality_status,
            'quality_notes' => $asset->quality_notes,
            'quality_reviewed_at' => $asset->quality_reviewed_at?->toIso8601String(),
            'quality_reviewer' => $asset->relationLoaded('qualityReviewer') ? $asset->qualityReviewer?->only(['id', 'name', 'email']) : null,
            'updated_at' => $asset->updated_at?->toIso8601String(),
            'archived_at' => $asset->archived_at?->toIso8601String(),
            'archived_by' => $asset->relationLoaded('archiver') ? $asset->archiver?->only(['id', 'name', 'email']) : null,
            'archive_reason' => $asset->archive_reason, 'is_active_version' => (bool) $asset->is_active_version,
            'previous_asset_id' => $asset->replaces_asset_id,
            'failure_code' => $asset->failure_code, 'ready_at' => $asset->ready_at?->toIso8601String(),
            'uploader' => $asset->relationLoaded('uploader') && $asset->uploader ? [
                'id' => $asset->uploader->id,
                'name' => trim((string) $asset->uploader->full_name) ?: ($asset->uploader->username ?: 'Unknown'),
            ] : null,
            'created_at' => $asset->created_at?->toIso8601String(),
            'content_attachments' => $attachments->values(),
            'latest_processing_job' => $asset->relationLoaded('latestProcessingJob') && $asset->latestProcessingJob ? [
                'id' => $asset->latestProcessingJob->id, 'type' => $asset->latestProcessingJob->type,
                'status' => $asset->latestProcessingJob->status, 'stage' => $asset->latestProcessingJob->stage,
                'progress' => $asset->latestProcessingJob->progress, 'failure_code' => $asset->latestProcessingJob->failure_code,
                'failure_message' => $asset->latestProcessingJob->failure_message,
            ] : null,
            'processing_jobs' => $asset->relationLoaded('processingJobs') ? $asset->processingJobs->map(fn (MediaProcessingJob $job) => [
                'id' => $job->id, 'type' => $job->type, 'status' => $job->status, 'attempts' => $job->attempts,
                'max_attempts' => $job->max_attempts, 'stage' => $job->stage, 'progress' => $job->progress,
                'worker_name' => $job->worker_name, 'failure_code' => $job->failure_code, 'failure_message' => $job->failure_message,
                'started_at' => $job->started_at?->toIso8601String(), 'completed_at' => $job->completed_at?->toIso8601String(),
            ])->values() : [],
            'asset_tracks' => $asset->relationLoaded('assetTracks') ? $asset->assetTracks->map(fn (MediaAssetTrack $track): array => $this->trackPayload($track))->values() : [],
        ];
    }

    /** @return array<string> */
    private function availableContentRelations(): array
    {
        $relations = [];
        foreach ([
            'entertainments' => 'id,name,name_bn,type,status,media_asset_id',
            'episodes' => 'id,name,status,media_asset_id',
            'videos' => 'id,name,status,media_asset_id',
        ] as $table => $columns) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'media_asset_id')) {
                $relations[] = $table.':'.$columns;
            }
        }

        return $relations;
    }

    /** @return array<string> */
    private function availableVersionRelations(): array
    {
        if (! Schema::hasTable('media_assets')) return [];

        $replacementColumns = ['id', 'version', 'status'];
        $replacementsColumns = ['id', 'replaces_asset_id', 'version', 'status', 'created_at'];
        if (Schema::hasColumn('media_assets', 'quality_status')) {
            $replacementColumns[] = 'quality_status';
            $replacementsColumns[] = 'quality_status';
        }
        if (Schema::hasColumn('media_assets', 'quality_notes')) $replacementsColumns[] = 'quality_notes';

        $relations = [
            'replacement:'.implode(',', $replacementColumns),
            'replacements:'.implode(',', $replacementsColumns),
        ];
        if (Schema::hasColumn('media_assets', 'quality_reviewed_by')) $relations[] = 'qualityReviewer:id,name,email';

        return $relations;
    }

    private function trackPayload(MediaAssetTrack $track): array
    {
        return [
            'id' => $track->id, 'kind' => $track->kind, 'language' => $track->language,
            'display_name' => $track->display_name ?: $track->original_name, 'original_name' => $track->original_name,
            'mime_type' => $track->mime_type, 'size_bytes' => $track->size_bytes, 'is_default' => (bool) $track->is_default,
            'is_forced' => (bool) $track->is_forced, 'is_accessibility' => (bool) $track->is_accessibility,
            'is_original' => (bool) $track->is_original, 'is_dubbed' => (bool) $track->is_dubbed,
            'sort_order' => (int) $track->sort_order, 'processing_status' => $track->processing_status,
            'created_at' => $track->created_at?->toIso8601String(),
        ];
    }

    private function aspectRatio(int $width, int $height): string
    {
        $a = $width;
        $b = $height;
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }
        return (string) intdiv($width, $a).':'.(string) intdiv($height, $a);
    }
}
