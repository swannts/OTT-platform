<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use Illuminate\Support\Facades\Storage;

class MediaReadinessService
{
    /** @return array{ready: bool, checks: array<string, bool>} */
    public function inspect(MediaAsset $asset): array
    {
        if ($asset->processing_provider === 'bunny') {
            $metadata = $asset->provider_metadata ?? [];
            $resolutions = $metadata['available_resolutions'] ?? [];
            $checks = [
                'provider_video' => filled($asset->provider_video_id),
                'provider_processing_complete' => (int) ($metadata['status'] ?? -1) === 3,
                'available_renditions' => is_array($resolutions) && count($resolutions) > 0,
                'valid_duration' => (float) ($metadata['duration'] ?? 0) > 0,
                'processing_complete' => $asset->status === 'ready',
            ];
            return ['ready' => ! in_array(false, $checks, true), 'checks' => $checks];
        }

        $disk = $asset->disk === 'private' ? Storage::disk('private') : null;
        $base = trim((string) $asset->rendition_path, '/');
        $metadata = $asset->metadata ?? [];
        // FFprobe-style metadata may be stored with capitalized keys, while the
        // Queue processing and existing local assets store normalized lowercase keys.
        $streams = $metadata['Streams'] ?? $metadata['streams'] ?? [];
        $streams = is_array($streams) ? $streams : [];
        $hasVideo = collect($streams)->contains(fn ($stream): bool => ($stream['codec_type'] ?? null) === 'video'
            && (int) ($stream['width'] ?? 0) > 0 && (int) ($stream['height'] ?? 0) > 0);
        $format = $metadata['Format'] ?? $metadata['format'] ?? [];
        $duration = is_array($format) ? ($format['duration'] ?? $format['Duration'] ?? null) : null;
        $hasDuration = is_numeric($duration) && (float) $duration > 0;
        $tracksAvailable = $disk !== null && $asset->assetTracks()->get()->every(
            fn ($track): bool => $track->disk === 'private' && $disk->exists($track->path),
        );
        $checks = [
            'private_source' => $disk !== null && $disk->exists($asset->source_path),
            'valid_video_metadata' => $hasVideo && $hasDuration,
            'hls_master' => $disk !== null && $base !== '' && $disk->exists($base.'/master.m3u8'),
            'dash_manifest' => $disk !== null && $base !== '' && $disk->exists($base.'/manifest.mpd'),
            'poster' => $disk !== null && $base !== '' && $disk->exists($base.'/poster.jpg'),
            'tracks' => $tracksAvailable,
            'processing_complete' => $asset->status === 'ready',
        ];
        return ['ready' => !in_array(false, $checks, true), 'checks' => $checks];
    }

    public function isApprovedForPublication(?int $mediaAssetId): bool
    {
        if (! $mediaAssetId) {
            return false;
        }

        $asset = MediaAsset::query()->find($mediaAssetId);
        if (! $asset) {
            return false;
        }

        return $this->inspect($asset)['ready'] && $asset->quality_status === 'approved';
    }
}
