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

class AdminMediaArtworkController extends Controller
{
    public function __construct(
        private readonly AdminMediaSupport $support,
    ) {}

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
                $urls[$key] = $this->support->previewUrl($asset, $file);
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
                        'url' => $this->support->previewUrl($asset, $relative),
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
        $relativeFile = $this->support->normalizePreviewPath($file);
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
                return 'URI="'.$this->support->previewUrl($asset, $this->support->normalizePreviewPath(($base ? $base.'/' : '').$match[1])).'"';
            }, $manifest);
            $lines = preg_split('/\r\n|\n|\r/', (string) $manifest);
            foreach ($lines as &$line) {
                $trimmed = trim($line);
                if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
                    $line = $this->support->previewUrl($asset, $this->support->normalizePreviewPath(($base ? $base.'/' : '').$trimmed));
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
            return response()->json(['data' => [...$this->support->trackPayload($track), 'processing_queue' => 'provider_managed']], 201);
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
        return response()->json(['data' => [...$this->support->trackPayload($track), 'processing_queue' => $job ? ($published ? 'queued' : 'unavailable') : 'not_required']], 201);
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
            'data' => $items->getCollection()->map(fn (MediaAsset $asset): array => $this->support->assetPayload($asset)),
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

        return response()->json(['data' => $this->support->assetPayload($asset->load('uploader:id,username,first_name,last_name'))], 201);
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
