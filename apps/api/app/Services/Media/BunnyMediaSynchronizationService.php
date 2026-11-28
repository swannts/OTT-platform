<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\MediaProcessingJob;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class BunnyMediaSynchronizationService
{
    public function __construct(private readonly BunnyStreamProvider $provider) {}

    /** Confirm provider state through the authenticated API before changing readiness. */
    public function synchronize(MediaAsset $asset, ?string $eventTimestamp = null): MediaAsset
    {
        if ($asset->processing_provider !== 'bunny' || ! $asset->provider_video_id) {
            throw new RuntimeException('This media asset is not linked to a Bunny Stream video.');
        }
        DB::table('media_assets')->where('id', $asset->id)->update(['provider_sync_attempted_at' => now()]);
        try {
            $remote = $this->provider->getVideo($asset);
        } catch (RequestException $exception) {
            if ($exception->response?->status() !== 404) throw $exception;
            return DB::transaction(function () use ($asset): MediaAsset {
                $locked = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
                $locked->forceFill([
                    'provider_status' => 'missing', 'provider_error_code' => 'provider_video_missing',
                    'provider_synced_at' => now(), 'status' => 'failed', 'failure_code' => 'provider_video_missing',
                    'ready_at' => null, 'rendition_path' => null,
                ])->save();
                $job = $locked->processingJobs()->where('type', 'transcode')->latest('id')->first();
                if ($job) $job->update(['status' => 'failed', 'failure_code' => 'provider_video_missing', 'completed_at' => now()]);
                return $locked->fresh();
            }, 3);
        }
        $providerStatus = (int) ($remote['status'] ?? -1);
        $available = collect(preg_split('/[, ]+/', (string) ($remote['availableResolutions'] ?? '')))
            ->filter()->values()->all();
        $failure = $providerStatus === 5;
        $ready = $providerStatus === 3 && $available !== [] && (float) ($remote['length'] ?? 0) > 0;
        $mappedStatus = match ($providerStatus) {
            0 => 'queued', 1 => 'processing', 2 => 'encoding', 3 => 'finished', 4 => 'resolution_finished', 5 => 'failed',
            default => 'unknown',
        };
        $metadata = [
            'status' => $providerStatus,
            'encode_progress' => isset($remote['encodeProgress']) ? (int) $remote['encodeProgress'] : null,
            'available_resolutions' => $available,
            'duration' => isset($remote['length']) ? (float) $remote['length'] : null,
            'width' => isset($remote['width']) ? (int) $remote['width'] : null,
            'height' => isset($remote['height']) ? (int) $remote['height'] : null,
            'storage_size' => isset($remote['storageSize']) ? (int) $remote['storageSize'] : null,
            'thumbnail_file_name' => $remote['thumbnailFileName'] ?? null,
            'captions' => collect($remote['captions'] ?? [])->map(fn ($caption) => [
                'srclang' => $caption['srclang'] ?? null, 'label' => $caption['label'] ?? null,
            ])->filter(fn ($caption) => filled($caption['srclang']))->values()->all(),
            'provider_timestamp' => $eventTimestamp,
        ];

        return DB::transaction(function () use ($asset, $providerStatus, $mappedStatus, $metadata, $failure, $ready, $remote): MediaAsset {
            $locked = MediaAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'provider_status' => $mappedStatus,
                'provider_metadata' => $metadata,
                'provider_synced_at' => now(),
                'provider_error_code' => $failure ? 'provider_encoding_failed' : null,
                'status' => $failure ? 'failed' : ($ready ? 'ready' : 'processing'),
                'quality_status' => $ready ? 'awaiting_manual_review' : $locked->quality_status,
                'ready_at' => $ready ? ($locked->ready_at ?? now()) : null,
                'failure_code' => $failure ? 'provider_encoding_failed' : null,
                'rendition_path' => $ready ? 'bunny/'.$locked->provider_video_id : null,
                'upload_status' => 'uploaded',
            ])->save();
            $job = $locked->processingJobs()->where('type', 'transcode')->latest('id')->first();
            if ($job) {
                $job->forceFill([
                    'status' => $failure ? 'failed' : ($ready ? 'completed' : 'processing'),
                    'progress' => isset($metadata['encode_progress']) ? min(100, max(0, $metadata['encode_progress'])) : 0,
                    'stage' => $failure ? 'failed' : ($ready ? 'finished' : 'encoding'),
                    'failure_code' => $failure ? 'provider_encoding_failed' : null,
                    'completed_at' => ($failure || $ready) ? now() : null,
                ])->save();
            }
            return $locked->fresh();
        }, 3);
    }
}
