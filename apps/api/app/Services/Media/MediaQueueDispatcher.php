<?php

namespace App\Services\Media;

use App\Jobs\GeneratePublicImageBlurHash;
use App\Jobs\ProcessLegacyMediaUpload;
use App\Jobs\ProcessMediaTranscode;
use App\Models\MediaProcessingJob;
use Illuminate\Support\Facades\Log;

/** Dispatch media work to Laravel's configured queue connection. */
final class MediaQueueDispatcher
{
    /**
     * Compatibility-shaped dispatcher for the media events previously sent to RabbitMQ.
     * The payload is persisted by Laravel's queue driver before this returns true.
     */
    public static function publish(string $routingKey, array $payload, ?string $correlationId = null, ?int $priority = null): bool
    {
        try {
            if ($routingKey === 'media.transcode.requested') {
                $job = MediaProcessingJob::query()->findOrFail((int) ($payload['job_id'] ?? 0));
                $queue = self::queueForPriority((int) ($priority ?? $payload['priority'] ?? $job->priority ?? 100));
                ProcessMediaTranscode::dispatch(
                    (int) ($payload['media_asset_id'] ?? $job->media_asset_id),
                    (int) $job->id,
                    is_array($payload['transcode_profile'] ?? null) ? $payload['transcode_profile'] : null,
                )->onConnection('media')->onQueue($queue)->afterCommit();

                return true;
            }

            if ($routingKey === 'media.upload.process') {
                ProcessLegacyMediaUpload::dispatch(
                    (int) ($payload['filemanager_id'] ?? 0),
                    (string) ($payload['file_path'] ?? ''),
                    (string) ($payload['file_type'] ?? ''),
                )->afterCommit();

                return true;
            }

            Log::warning('Unknown media queue event was not dispatched.', ['event' => $routingKey]);
        } catch (\Throwable $exception) {
            Log::error('Laravel media queue dispatch failed.', [
                'event' => $routingKey,
                'exception' => $exception::class,
            ]);
        }

        return false;
    }

    public static function dispatchThumbnailBlurHash(string $table, string|int $id, string $imageUrl, string $pageType = 'thumbnail'): bool
    {
        try {
            GeneratePublicImageBlurHash::dispatch($table, (string) $id, $imageUrl)->afterCommit();

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Laravel image placeholder job dispatch failed.', ['exception' => $exception::class]);

            return false;
        }
    }

    private static function queueForPriority(int $priority): string
    {
        return match (true) {
            $priority >= 180 => 'media-high',
            $priority <= 40 => 'media-low',
            default => 'media',
        };
    }
}
