<?php

namespace Modules\Entertainment\Services;

use App\Services\Media\CdnMediaUrlService;
use Illuminate\Support\Facades\URL;

class PlaybackMediaUrlService
{
    public function __construct(
        private readonly ?CdnMediaUrlService $cdnUrls = null,
    ) {}

    public function sign(int $assetId, string $file, string $sessionId, int $ttlSeconds = 110): string
    {
        $provider = strtolower(trim((string) config('media.cdn_provider', env('MEDIA_CDN_PROVIDER', env('CDN_PROVIDER', '')))));
        if (in_array($provider, ['cloudfront', 'cloudflare'], true)) {
            return ($this->cdnUrls ?? app(CdnMediaUrlService::class))->sign($assetId, $file, $sessionId, $ttlSeconds);
        }

        return URL::temporarySignedRoute(
            'playback.media',
            now()->addSeconds(max(30, min($ttlSeconds, 3600))),
            ['assetId' => $assetId, 'file' => ltrim($file, '/'), 'sessionId' => $sessionId]
        );
    }
}
