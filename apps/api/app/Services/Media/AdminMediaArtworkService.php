<?php

namespace App\Services\Media;

use App\Contracts\Repositories\MediaArtworkRepositoryInterface;
use App\Contracts\Services\AdminMediaArtworkServiceInterface;
use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\User;
use App\Services\Media\MediaQueueDispatcher;
use App\Services\Upload\FileUploadValidationService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminMediaArtworkService implements AdminMediaArtworkServiceInterface
{
    public function __construct(
        private readonly MediaArtworkRepositoryInterface $repository,
        private readonly AdminMediaSupport $support,
        private readonly FileUploadValidationService $uploads,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function preview(MediaAsset $asset): array
    {
        if ($asset->processing_provider === 'bunny') {
            abort_unless(in_array($asset->status, ['processing', 'ready'], true), 409, 'No provider preview is available.');
            try {
                $authorization = app(BunnyStreamProvider::class)->authorizePlayback($asset, (int) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('preview_token_ttl'));
                $thumbnail = app(BunnyStreamProvider::class)->authorizeFile($asset, 'thumbnail.jpg', (int) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('preview_token_ttl'));
            } catch (\Throwable $exception) {
                Log::warning('Bunny administrator preview authorization failed.', ['media_asset_id' => $asset->id, 'exception' => $exception::class]);

                return ['error' => true];
            }

            return [
                'data' => [
                    'manifest_url' => $authorization['manifest_url'],
                    'dash_url' => null,
                    'poster_url' => $thumbnail['url'],
                    'tracks' => [],
                    'renditions' => $asset->provider_metadata['available_resolutions'] ?? [],
                ],
                'expires_in_seconds' => $authorization['expires_in_seconds'],
            ];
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
        $tracks = $this->repository->getOrderedTracks($asset)->map(fn (MediaAssetTrack $track): array => [
            'id' => $track->id,
            'kind' => $track->kind,
            'language' => $track->language,
            'display_name' => $track->display_name ?: $track->original_name,
            'role' => $track->role,
            'is_default' => (bool) $track->is_default,
            'is_forced' => (bool) $track->is_forced,
            'processing_status' => $track->processing_status,
        ])->values()->all();

        return [
            'data' => [
                ...$urls,
                'tracks' => $tracks,
                'renditions' => $renditions,
            ],
            'expires_in_seconds' => 120,
        ];
    }

    public function previewFile(MediaAsset $asset, string $file): BinaryFileResponse|Response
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
            // HLS requires #EXTM3U to be the first line; tolerate BOM/whitespace
            // that may be introduced by an encoder or storage adapter.
            $manifest = ltrim($manifest, "\xEF\xBB\xBF \t\r\n");
            $base = trim(dirname($relativeFile), '.');
            $manifest = preg_replace_callback('/URI="([^"]+)"/', function (array $match) use ($asset, $base): string {
                return 'URI="'.$this->support->previewUrl($asset, $this->support->normalizePreviewPath(($base ? $base.'/' : '').$match[1])).'"';
            }, $manifest);
            $lines = preg_split('/\r\n|\n|\r/', (string) $manifest);
            foreach ($lines as &$line) {
                $trimmed = trim($line);
                if ($trimmed !== '' && ! str_starts_with($trimmed, '#')) {
                    $line = $this->support->previewUrl($asset, $this->support->normalizePreviewPath(($base ? $base.'/' : '').$trimmed));
                }
            }
            unset($line);

            return response(implode("\n", $lines), 200, [
                'Content-Type' => 'application/vnd.apple.mpegurl',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        if ($extension === 'mpd') {
            return response()->file($fullPath, [
                'Content-Type' => 'application/dash+xml',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->file($fullPath, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function addTrack(User $actor, MediaAsset $asset, array $data, UploadedFile $file): array
    {
        $priority = (int) ($data['priority'] ?? 100);
        $permission = $data['kind'] === 'subtitle' ? 'media.subtitles.manage' : 'media.audio.manage';
        abort_unless(ExplicitPermission::allows($actor, $permission), 403);

        if ($asset->processing_provider === 'bunny') {
            abort_if($data['kind'] === 'audio', 501, 'Audio track upload to Bunny Stream is not supported by the current provider adapter. No local-only track was created.');
            abort_unless(in_array($asset->status, ['uploaded', 'ready', 'failed'], true), 409, 'Wait for current media processing to finish before changing tracks.');
            $role = $data['role'] ?? 'main';
            $lang = strtolower($data['language']);
            abort_if($asset->assetTracks()->where('kind', 'subtitle')->where('language', $lang)->where('role', $role)->exists(), 409, 'This track role and language already exists.');
            abort_if($asset->assetTracks()->where('kind', 'subtitle')->count() >= 8, 422, 'The maximum number of tracks for this type has been reached.');
            $this->uploads->validate($file, 'subtitle');
            $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
            $displayName = $data['display_name'] ?? pathinfo($filename, PATHINFO_FILENAME);
            $captionsContent = (string) file_get_contents($file->getRealPath());
            app(BunnyStreamProvider::class)->addCaption($asset, $lang, $displayName, $captionsContent);

            $track = DB::transaction(function () use ($actor, $asset, $data, $file, $filename, $displayName, $role, $lang): MediaAssetTrack {
                $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
                if ((bool) ($data['is_default'] ?? false)) {
                    $lockedAsset->assetTracks()->where('kind', 'subtitle')->update(['is_default' => false]);
                }
                $track = $this->repository->createTrack([
                    'media_asset_id' => $lockedAsset->id,
                    'uploaded_by' => $actor->id,
                    'kind' => 'subtitle',
                    'language' => $lang,
                    'display_name' => $displayName,
                    'role' => $role,
                    'is_default' => (bool) ($data['is_default'] ?? false),
                    'is_forced' => (bool) ($data['is_forced'] ?? false),
                    'is_accessibility' => (bool) ($data['is_accessibility'] ?? false),
                    'is_original' => (bool) ($data['is_original'] ?? false),
                    'is_dubbed' => (bool) ($data['is_dubbed'] ?? false),
                    'sort_order' => (int) ($data['sort_order'] ?? 0),
                    'original_name' => $filename,
                    'disk' => 'bunny-stream',
                    'path' => "bunny://{$lockedAsset->provider_video_id}/captions/{$lang}",
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => $file->getSize(),
                ]);
                $this->audit->record($actor, 'media.track.added', MediaAssetTrack::class, $track->id, null, [
                    'media_asset_id' => $lockedAsset->id,
                    'kind' => 'subtitle',
                    'language' => $lang,
                    'provider' => 'bunny',
                ]);

                return $track;
            });

            return [...$this->support->trackPayload($track), 'processing_queue' => 'provider_managed'];
        }

        abort_unless(in_array($asset->status, ['uploaded', 'ready', 'failed'], true), 409, 'Wait for current media processing to finish before changing tracks.');
        $role = $data['role'] ?? 'main';
        abort_if($asset->assetTracks()->where('kind', $data['kind'])->where('language', strtolower($data['language']))->where('role', $role)->exists(), 409, 'This track role and language already exists.');
        abort_if($asset->assetTracks()->where('kind', $data['kind'])->count() >= 8, 422, 'The maximum number of tracks for this type has been reached.');
        $this->uploads->validate($file, $data['kind']);
        $extension = strtolower($file->getClientOriginalExtension());
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $path = "media/tracks/{$asset->id}/".(string) Str::uuid().".{$extension}";
        $storedPath = Storage::disk('private')->putFileAs(dirname($path), $file, basename($path));
        abort_unless(is_string($storedPath) && $storedPath === $path, 500, 'The uploaded track could not be stored.');

        try {
            [$track, $job, $wasReady] = DB::transaction(function () use ($actor, $asset, $data, $file, $filename, $path, $role, $priority): array {
                $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
                abort_unless(in_array($lockedAsset->status, ['uploaded', 'ready', 'failed'], true), 409, 'Wait for current media processing to finish before changing tracks.');
                abort_if($lockedAsset->assetTracks()->where('kind', $data['kind'])->where('language', strtolower($data['language']))->where('role', $role)->exists(), 409, 'This track role and language already exists.');
                abort_if($lockedAsset->assetTracks()->where('kind', $data['kind'])->count() >= 8, 422, 'The maximum number of tracks for this type has been reached.');
                $kind = $data['kind'];
                if ((bool) ($data['is_default'] ?? false)) {
                    $lockedAsset->assetTracks()->where('kind', $kind)->update(['is_default' => false]);
                }
                $track = $this->repository->createTrack([
                    'media_asset_id' => $asset->id,
                    'uploaded_by' => $actor->id,
                    'kind' => $data['kind'],
                    'language' => strtolower($data['language']),
                    'display_name' => $data['display_name'] ?? pathinfo($filename, PATHINFO_FILENAME),
                    'role' => $role,
                    'is_default' => (bool) ($data['is_default'] ?? false),
                    'is_forced' => (bool) ($data['is_forced'] ?? false),
                    'is_accessibility' => (bool) ($data['is_accessibility'] ?? false),
                    'is_original' => (bool) ($data['is_original'] ?? false),
                    'is_dubbed' => (bool) ($data['is_dubbed'] ?? false),
                    'sort_order' => (int) ($data['sort_order'] ?? 0),
                    'original_name' => $filename,
                    'disk' => 'private',
                    'path' => $path,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => $file->getSize(),
                ]);
                $this->audit->record($actor, 'media.track.added', MediaAssetTrack::class, $track->id, null, [
                    'media_asset_id' => $asset->id,
                    'kind' => $track->kind,
                    'language' => $track->language,
                ]);
                $job = null;
                $wasReady = $lockedAsset->status === 'ready' && filled($lockedAsset->rendition_path);
                if ($wasReady || $lockedAsset->status === 'failed') {
                    $job = $this->repository->createTranscodeJob([
                        'media_asset_id' => $lockedAsset->id,
                        'type' => 'transcode',
                        'status' => 'queued',
                        'priority' => $priority,
                        'idempotency_key' => hash('sha256', 'track-update:'.$lockedAsset->id.':'.$track->id),
                    ]);
                    if (! $wasReady) {
                        $lockedAsset->update(['status' => 'queued', 'failure_code' => null]);
                    }
                }

                return [$track, $job, $wasReady];
            });
        } catch (\Throwable $exception) {
            Storage::disk('private')->delete($path);
            throw $exception;
        }

        $published = false;
        if ($job) {
            $published = (bool) MediaQueueDispatcher::publish(
                'media.transcode.requested',
                ['media_asset_id' => $asset->id, 'job_id' => $job->id, 'priority' => $priority],
                'media-job-'.$job->id,
                $priority
            );
            if (! $published) {
                $job->update([
                    'status' => 'failed',
                    'failure_code' => 'queue_unavailable',
                    'failure_message' => 'The processing queue did not accept the track update.',
                    'completed_at' => now(),
                ]);
                if (! $wasReady) {
                    $asset->update(['status' => 'failed', 'failure_code' => 'queue_unavailable']);
                }
            }
        }

        return [
            ...$this->support->trackPayload($track),
            'processing_queue' => $job ? ($published ? 'queued' : 'unavailable') : 'not_required',
        ];
    }

    public function deleteTrack(User $actor, MediaAsset $asset, int $trackId, int $priority): array
    {
        $record = $this->repository->findTrackOrFail($asset, $trackId);
        $permission = $record->kind === 'subtitle' ? 'media.subtitles.manage' : 'media.audio.manage';
        abort_unless(ExplicitPermission::allows($actor, $permission), 403);

        if ($asset->processing_provider === 'bunny') {
            abort_if($record->kind === 'audio', 501, 'Audio track removal from Bunny Stream is not supported by the current provider adapter.');
            app(BunnyStreamProvider::class)->deleteCaption($asset, (string) $record->language);
            DB::transaction(function () use ($actor, $record, $asset): void {
                $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
                abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
                $lockedRecord = $lockedAsset->assetTracks()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                $before = [
                    'media_asset_id' => $lockedAsset->id,
                    'kind' => $lockedRecord->kind,
                    'language' => $lockedRecord->language,
                    'role' => $lockedRecord->role,
                ];
                $lockedRecord->delete();
                $this->audit->record($actor, 'media.track.removed', MediaAssetTrack::class, $lockedRecord->id, $before, null);
            });

            return ['deleted' => true, 'active_rendition_preserved' => true, 'processing_queue' => 'provider_managed'];
        }

        [$job, $wasReady] = DB::transaction(function () use ($actor, $record, $asset, $priority): array {
            $lockedAsset = $this->repository->findAssetForUpdateOrFail($asset->id);
            abort_if($lockedAsset->purging_at !== null || $lockedAsset->deletion_state === 'deleting', 409, 'This media asset is being permanently deleted.');
            $lockedRecord = $lockedAsset->assetTracks()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $wasReady = $lockedAsset->status === 'ready' && filled($lockedAsset->rendition_path);
            $before = [
                'media_asset_id' => $lockedAsset->id,
                'kind' => $lockedRecord->kind,
                'language' => $lockedRecord->language,
                'role' => $lockedRecord->role,
            ];
            $lockedRecord->delete();
            $job = null;
            if ($wasReady) {
                $job = $this->repository->createTranscodeJob([
                    'media_asset_id' => $lockedAsset->id,
                    'type' => 'transcode',
                    'status' => 'queued',
                    'priority' => $priority,
                    'idempotency_key' => hash('sha256', 'track-remove:'.$lockedAsset->id.':'.$lockedRecord->id.':'.now()->timestamp),
                ]);
            }
            $this->audit->record($actor, 'media.track.removed', MediaAssetTrack::class, $lockedRecord->id, $before, null);

            return [$job, $wasReady];
        });

        $published = null;
        if ($job) {
            $transcodeProfile = Schema::hasTable('media_transcode_profiles')
                ? $this->repository->findActiveTranscodeProfile()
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
            $published = MediaQueueDispatcher::publish('media.transcode.requested', $eventPayload, 'media-job-'.$job->id, $priority);
            if (! $published) {
                $job->update([
                    'status' => 'failed',
                    'failure_code' => 'queue_unavailable',
                    'failure_message' => 'The processing queue did not accept the track update.',
                    'completed_at' => now(),
                ]);
            }
        }

        return [
            'deleted' => true,
            'active_rendition_preserved' => $wasReady,
            'processing_queue' => $job ? ($published ? 'queued' : 'unavailable') : 'not_required',
        ];
    }

    public function artworkIndex(array $filters): array
    {
        $items = $this->repository->paginateArtwork(
            $filters['category'] ?? null,
            $filters['search'] ?? null,
            (int) ($filters['per_page'] ?? 25)
        );

        return [
            'data' => $items->getCollection()->map(fn (MediaAsset $asset): array => $this->support->assetPayload($asset)),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ];
    }

    public function uploadArtwork(User $actor, array $data, UploadedFile $file): array
    {
        $this->uploads->validate($file, 'image');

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
            $asset = DB::transaction(function () use ($actor, $data, $file, $originalName, $extension, $displayName, $relativePath, $sha256, $width, $height): MediaAsset {
                $asset = $this->repository->createAsset([
                    'version' => 1,
                    'is_active_version' => true,
                    'category' => $data['category'],
                    'display_name' => $displayName,
                    'description' => $data['description'] ?? null,
                    'quality_status' => 'approved',
                    'quality_reviewed_by' => $actor->id,
                    'quality_reviewed_at' => now('UTC'),
                    'uploaded_by' => $actor->id,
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

                $this->audit->record($actor, 'media.artwork.uploaded', MediaAsset::class, $asset->id, null, [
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

        return $this->support->assetPayload($asset->load('uploader:id,username,first_name,last_name'));
    }
}
