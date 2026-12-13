<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\MediaAssetTrack;
use App\Models\MediaProcessingJob;
use App\Models\MediaUploadSession;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class AdminMediaSupport
{
    public function previewUrl(MediaAsset $asset, string $file): string
    {
        $path = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'admin.media.preview.file', now()->addSeconds(120), ['asset' => $asset->id, 'file' => $file], false
        );

        return rtrim((string) config('app.url'), '/').$path;
    }

    public function normalizePreviewPath(string $file): string
    {
        abort_if($file === '' || str_contains($file, "\0") || str_contains($file, '\\') || str_starts_with($file, '/'), 404);
        $segments = explode('/', $file);
        abort_if(in_array('.', $segments, true) || in_array('..', $segments, true) || in_array('', $segments, true), 404);
        abort_unless(in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['m3u8', 'mpd', 'ts', 'm4s', 'mp4', 'm4a', 'aac', 'vtt'], true), 404);
        return $file;
    }

    public function versionChain(MediaAsset $asset): \Illuminate\Support\Collection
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

    public function setActiveVersion(
        Request $request,
        MediaAsset $contextAsset,
        MediaAsset $target,
        MediaReadinessService $readiness,
        AdminAuditLogger $audit,
        string $action
    ): JsonResponse {
        $versions = $this->support->versionChain($contextAsset);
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

    public function hasPublishedUsage(MediaAsset $asset): bool
    {
        foreach ([Entertainment::class, Episode::class, Video::class] as $model) {
            if ($model::query()->where('media_asset_id', $asset->id)->where('status', 1)->exists()) return true;
        }
        return false;
    }

    public function uploadPayload(MediaUploadSession $session): array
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

    public function bunnyThumbnailUrl(MediaAsset $asset): ?string
    {
        if (! $asset->provider_video_id || $asset->status !== 'ready') return null;
        try {
            return app(BunnyStreamProvider::class)->authorizeFile($asset, 'thumbnail.jpg', (int) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('preview_token_ttl'))['url'];
        } catch (\Throwable) {
            return null;
        }
    }

    public function assetPayload(MediaAsset $asset, bool $includePreview = false): array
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
            'quality_reviewer' => $asset->relationLoaded('qualityReviewer') && $asset->qualityReviewer ? [
                'id' => $asset->qualityReviewer->id,
                'name' => trim((string) $asset->qualityReviewer->full_name) ?: ($asset->qualityReviewer->username ?: 'Unknown'),
                'email' => $asset->qualityReviewer->email,
            ] : null,
            'updated_at' => $asset->updated_at?->toIso8601String(),
            'archived_at' => $asset->archived_at?->toIso8601String(),
            'archived_by' => $asset->relationLoaded('archiver') && $asset->archiver ? [
                'id' => $asset->archiver->id,
                'name' => trim((string) $asset->archiver->full_name) ?: ($asset->archiver->username ?: 'Unknown'),
                'email' => $asset->archiver->email,
            ] : null,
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
    public function availableContentRelations(): array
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
    public function availableVersionRelations(): array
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
        if (Schema::hasColumn('media_assets', 'quality_reviewed_by')) {
            $relations[] = 'qualityReviewer:id,username,first_name,last_name,email';
        }

        return $relations;
    }

    public function trackPayload(MediaAssetTrack $track): array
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

}
