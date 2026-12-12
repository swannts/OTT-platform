<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Services\Media\Contracts\MediaProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class BunnyStreamProvider implements MediaProvider
{
    public function key(): string
    {
        return 'bunny';
    }

    public function capabilities(): array
    {
        return [
            'video_creation' => true, 'resumable_upload_authorization' => true,
            'processing_status' => true, 'metadata_and_renditions' => true,
            'thumbnail_authorization' => true, 'playback_authorization' => true,
            'uncompleted_video_deletion' => true, 'audio_track_mutation' => false,
            'subtitle_track_mutation' => true, 'processing_retry' => true,
            'processing_cancellation' => false, 'storage_analytics' => true,
            'connection_probe' => true, 'commercial_drm' => false,
        ];
    }

    /**
     * Probe Bunny Stream API connectivity and return real status & latency.
     *
     * @return array{configured: bool, reachable: bool, http_status: ?int, latency_ms: ?int, checked_at: string}
     */
    public function probeConnection(): array
    {
        $checkedAt = now('UTC')->toIso8601String();
        $enabled = (bool) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('enabled');
        $libraryId = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('library_id'));
        $apiKey = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('api_key'));

        if (! $enabled || $libraryId === '' || $apiKey === '') {
            return [
                'configured' => false,
                'reachable' => false,
                'http_status' => null,
                'latency_ms' => null,
                'checked_at' => $checkedAt,
            ];
        }

        $baseUrl = rtrim((string) config('media_providers.bunny.api_base_url', 'https://video.bunnycdn.com/library'), '/');
        $start = hrtime(true);

        try {
            $response = Http::withHeaders(['AccessKey' => $apiKey])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(5)
                ->get($baseUrl.'/'.rawurlencode($libraryId));

            $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);

            return [
                'configured' => true,
                'reachable' => $response->successful(),
                'http_status' => $response->status(),
                'latency_ms' => $latencyMs,
                'checked_at' => $checkedAt,
            ];
        } catch (\Throwable) {
            $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);

            return [
                'configured' => true,
                'reachable' => false,
                'http_status' => null,
                'latency_ms' => $latencyMs,
                'checked_at' => $checkedAt,
            ];
        }
    }

    public function createVideo(MediaAsset $asset): array
    {
        $response = $this->request()->post('/videos', ['title' => $asset->display_name ?: $asset->original_name]);
        $guid = (string) $response->json('guid', '');
        if ($guid === '') throw new RuntimeException('Bunny Stream did not return a video identifier.');
        return ['guid' => $guid];
    }

    public function authorizeUpload(MediaAsset $asset): array
    {
        $libraryId = $this->required('library_id');
        $apiKey = $this->required('api_key');
        $videoId = (string) $asset->provider_video_id;
        if ($videoId === '') throw new RuntimeException('The media asset has no Bunny video identifier.');
        $expires = time() + min(86400, max(300, (int) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('upload_expiry_seconds')));
        return [
            'endpoint' => config('media_providers.bunny.tus_endpoint'),
            'headers' => [
                'AuthorizationSignature' => hash('sha256', $libraryId.$apiKey.$expires.$videoId),
                'AuthorizationExpire' => (string) $expires,
                'LibraryId' => $libraryId,
                'VideoId' => $videoId,
                'EnabledResolutions' => implode(',', array_values(array_filter(array_map('trim', explode(',', (string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('resolutions')))))),
            ],
            'metadata' => [
                'filetype' => $asset->mime_type,
                'title' => $asset->display_name ?: $asset->original_name,
            ],
            'expires_at' => gmdate(DATE_ATOM, $expires),
        ];
    }

    public function getVideo(MediaAsset $asset): array
    {
        if (! $asset->provider_video_id) throw new RuntimeException('The media asset has no Bunny video identifier.');
        return $this->request()->get('/videos/'.rawurlencode((string) $asset->provider_video_id))->json();
    }

    public function authorizePlayback(MediaAsset $asset, int $ttlSeconds): array
    {
        $host = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('cdn_hostname'));
        $key = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('token_auth_key'));
        if ($host === '' || $key === '' || ! $asset->provider_video_id) throw new RuntimeException('Bunny CDN token authentication is not configured.');
        $host = preg_replace('#^https?://#i', '', $host);
        $guid = rawurlencode((string) $asset->provider_video_id);
        return $this->signedCdnUrl($host, $key, '/'.$guid.'/playlist.m3u8', '/'.$guid.'/', $ttlSeconds);
    }

    /**
     * Fetch the Bunny master playlist and filter variants to <= $maxHeight,
     * rewriting allowed variant URIs with path-scoped bcdn_token URLs.
     */
    public function authorizeFilteredMasterPlaylist(MediaAsset $asset, int $maxHeight, int $ttlSeconds): string
    {
        $host = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('cdn_hostname'));
        $key = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('token_auth_key'));
        if ($host === '' || $key === '' || ! $asset->provider_video_id) {
            throw new RuntimeException('Bunny CDN token authentication is not configured.');
        }

        $host = preg_replace('#^https?://#i', '', $host);
        $guid = rawurlencode((string) $asset->provider_video_id);
        $masterAuth = $this->signedCdnUrl($host, $key, '/'.$guid.'/playlist.m3u8', '/'.$guid.'/', 60);

        $response = Http::connectTimeout(5)->timeout(10)->get($masterAuth['manifest_url']);
        if (! $response->successful()) {
            throw new RuntimeException('Unable to fetch Bunny master playlist.');
        }

        $lines = preg_split('/\r\n|\n|\r/', (string) $response->body()) ?: [];
        $filtered = [];
        $allowedVariants = 0;
        $pendingStreamInf = null;

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if (str_starts_with($trimmed, '#EXT-X-STREAM-INF:')) {
                if (preg_match('/RESOLUTION=\d+x(\d+)/i', $trimmed, $match) === 1 && (int) $match[1] <= $maxHeight) {
                    $pendingStreamInf = $line;
                } else {
                    $pendingStreamInf = false;
                }
                continue;
            }

            if ($pendingStreamInf !== null) {
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    if ($pendingStreamInf !== false) {
                        $filtered[] = $pendingStreamInf;
                        $filtered[] = $line;
                    }
                    continue;
                }

                if ($pendingStreamInf !== false) {
                    $filtered[] = $pendingStreamInf;
                    $filtered[] = $this->signBunnyVariantUri($host, $key, $guid, $trimmed, $ttlSeconds);
                    $allowedVariants++;
                }
                $pendingStreamInf = null;
                continue;
            }

            if (str_starts_with($trimmed, '#EXT-X-MEDIA:') && preg_match('/URI="([^"]+)"/', $line, $uriMatch) === 1) {
                $signedUri = $this->signBunnyVariantUri($host, $key, $guid, $uriMatch[1], $ttlSeconds);
                $line = str_replace('URI="'.$uriMatch[1].'"', 'URI="'.$signedUri.'"', $line);
            }

            $filtered[] = $line;
        }

        if ($allowedVariants === 0) {
            throw new RuntimeException("No Bunny playlist variants satisfy maximum quality {$maxHeight}p.");
        }

        return implode("\n", $filtered);
    }

    private function signBunnyVariantUri(string $host, string $key, string $guid, string $uri, int $ttlSeconds): string
    {
        $parsed = parse_url($uri);
        $path = ltrim((string) ($parsed['path'] ?? $uri), '/');
        $variantDir = trim((string) dirname($path), './');
        $tokenPath = $variantDir !== '' ? '/'.$guid.'/'.$variantDir.'/' : '/'.$guid.'/';
        $fullPath = '/'.$guid.'/'.$path;

        return $this->signedCdnUrl($host, $key, $fullPath, $tokenPath, $ttlSeconds)['url'];
    }

    public function authorizeFile(MediaAsset $asset, string $file, int $ttlSeconds): array
    {
        $host = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('cdn_hostname'));
        $key = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('token_auth_key'));
        if ($host === '' || $key === '' || ! $asset->provider_video_id) throw new RuntimeException('Bunny CDN token authentication is not configured.');
        abort_unless(preg_match('/^[A-Za-z0-9._-]+$/', $file) === 1, 422, 'Invalid Bunny media file.');
        $host = preg_replace('#^https?://#i', '', $host);
        $guid = rawurlencode((string) $asset->provider_video_id);
        return $this->signedCdnUrl($host, $key, '/'.$guid.'/'.$file, '/'.$guid.'/', $ttlSeconds);
    }

    private function signedCdnUrl(string $host, string $key, string $path, string $tokenPath, int $ttlSeconds): array
    {
        $expires = time() + min(3600, max(30, $ttlSeconds));
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $tokenPath.$expires, $key, true)), '+/', '-_'), '=');
        return [
            'url' => 'https://'.$host.'/bcdn_token=HS256-'.$signature.'&expires='.$expires.'&token_path='.rawurlencode($tokenPath).$path,
            'manifest_url' => 'https://'.$host.'/bcdn_token=HS256-'.$signature.'&expires='.$expires.'&token_path='.rawurlencode($tokenPath).$path,
            'expires_at' => gmdate(DATE_ATOM, $expires), 'expires_in_seconds' => $expires - time(),
        ];
    }

    public function deleteVideo(MediaAsset $asset): void
    {
        if ($asset->provider_video_id) $this->deleteVideoGuid((string) $asset->provider_video_id);
    }

    public function deleteVideoGuid(string $guid): void
    {
        if ($guid === '') return;
        try {
            $this->request()->delete('/videos/'.rawurlencode($guid));
        } catch (RequestException $exception) {
            if ($exception->response?->status() !== 404) throw $exception;
        }
    }

    public function addCaption(MediaAsset $asset, string $srclang, string $label, string $captionsContent): array
    {
        $guid = (string) $asset->provider_video_id;
        if ($guid === '') {
            throw new RuntimeException('The media asset has no Bunny video identifier.');
        }

        $lang = strtolower(trim($srclang));
        $response = $this->request()->post('/videos/'.rawurlencode($guid).'/captions/'.rawurlencode($lang), [
            'srclang' => $lang,
            'label' => $label,
            'captionsFile' => base64_encode($captionsContent),
        ]);

        return $response->json() ?? [];
    }

    public function deleteCaption(MediaAsset $asset, string $srclang): void
    {
        $guid = (string) $asset->provider_video_id;
        if ($guid === '') {
            throw new RuntimeException('The media asset has no Bunny video identifier.');
        }

        $lang = strtolower(trim($srclang));
        try {
            $this->request()->delete('/videos/'.rawurlencode($guid).'/captions/'.rawurlencode($lang));
        } catch (RequestException $exception) {
            if ($exception->response?->status() !== 404) {
                throw $exception;
            }
        }
    }

    public function reencodeVideo(MediaAsset $asset): array
    {
        $guid = (string) $asset->provider_video_id;
        if ($guid === '') {
            throw new RuntimeException('The media asset has no Bunny video identifier.');
        }

        $response = $this->request()->post('/videos/'.rawurlencode($guid).'/reencode');

        return $response->json() ?? [];
    }

    public function getStatistics(?string $videoGuid = null): array
    {
        $query = [];
        if ($videoGuid !== null && trim($videoGuid) !== '') {
            $query['videoGuid'] = trim($videoGuid);
        }

        $response = $this->request()->get('/statistics', $query);

        return $response->json() ?? [];
    }

    private function request(): PendingRequest
    {
        if (! app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny('enabled')) throw new RuntimeException('Bunny Stream is disabled.');
        return Http::baseUrl(rtrim((string) config('media_providers.bunny.api_base_url'), '/').'/'.rawurlencode($this->required('library_id')))
            ->withHeaders(['AccessKey' => $this->required('api_key')])
            ->acceptJson()->asJson()->connectTimeout(5)->timeout(20)->retry(2, 250)->throw();
    }

    private function required(string $key): string
    {
        $value = trim((string) app(\App\Services\Integrations\IntegrationSettingsService::class)->bunny($key));
        if ($value === '') throw new RuntimeException("Bunny Stream configuration is missing: {$key}.");
        return $value;
    }
}
