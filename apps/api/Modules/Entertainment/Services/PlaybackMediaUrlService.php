<?php

namespace Modules\Entertainment\Services;

use App\Services\Media\CdnMediaUrlService;
use Illuminate\Support\Facades\URL;

class PlaybackMediaUrlService
{
    public function __construct(
        private readonly ?CdnMediaUrlService $cdnUrls = null,
    ) {}

    public function sign(int $assetId, string $file, string $sessionId, int $ttlSeconds = 110, ?int $maximumQuality = null): string
    {
        $normalizedFile = ltrim($file, '/');
        $ttl = max(30, min($ttlSeconds, 3600));
        $provider = strtolower(trim((string) config('media.cdn_provider', env('MEDIA_CDN_PROVIDER', env('CDN_PROVIDER', '')))));

        if (in_array($provider, ['cloudfront', 'cloudflare'], true)) {
            if ($maximumQuality !== null && in_array(basename($normalizedFile), ['master.m3u8', 'drm_master.m3u8'], true)) {
                return URL::temporarySignedRoute(
                    'playback.media',
                    now()->addSeconds($ttl),
                    ['assetId' => $assetId, 'file' => $normalizedFile, 'sessionId' => $sessionId]
                );
            }

            return ($this->cdnUrls ?? app(CdnMediaUrlService::class))->sign(
                $assetId,
                $normalizedFile,
                $sessionId,
                $ttl,
                $maximumQuality
            );
        }

        return URL::temporarySignedRoute(
            'playback.media',
            now()->addSeconds($ttl),
            ['assetId' => $assetId, 'file' => $normalizedFile, 'sessionId' => $sessionId]
        );
    }
}
