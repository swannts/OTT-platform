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
            'subtitle_track_mutation' => false, 'processing_retry' => false,
            'processing_cancellation' => false, 'storage_analytics' => false,
            'connection_probe' => false, 'commercial_drm' => false,
        ];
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
        $expires = time() + min(86400, max(300, (int) config('media_providers.bunny.upload_expiry_seconds', 86400)));
        return [
            'endpoint' => config('media_providers.bunny.tus_endpoint'),
            'headers' => [
                'AuthorizationSignature' => hash('sha256', $libraryId.$apiKey.$expires.$videoId),
                'AuthorizationExpire' => (string) $expires,
                'LibraryId' => $libraryId,
                'VideoId' => $videoId,
                'EnabledResolutions' => implode(',', array_values(array_filter(array_map('trim', explode(',', (string) config('media_providers.bunny.resolutions')))))),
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
        $host = trim((string) config('media_providers.bunny.cdn_hostname'));
        $key = trim((string) config('media_providers.bunny.token_auth_key'));
        if ($host === '' || $key === '' || ! $asset->provider_video_id) throw new RuntimeException('Bunny CDN token authentication is not configured.');
        $host = preg_replace('#^https?://#i', '', $host);
        $guid = rawurlencode((string) $asset->provider_video_id);
        return $this->signedCdnUrl($host, $key, '/'.$guid.'/playlist.m3u8', '/'.$guid.'/', $ttlSeconds);
    }

    public function authorizeFile(MediaAsset $asset, string $file, int $ttlSeconds): array
    {
        $host = trim((string) config('media_providers.bunny.cdn_hostname'));
        $key = trim((string) config('media_providers.bunny.token_auth_key'));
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

    private function request(): PendingRequest
    {
        if (! config('media_providers.bunny.enabled')) throw new RuntimeException('Bunny Stream is disabled.');
        return Http::baseUrl(rtrim((string) config('media_providers.bunny.api_base_url'), '/').'/'.rawurlencode($this->required('library_id')))
            ->withHeaders(['AccessKey' => $this->required('api_key')])
            ->acceptJson()->asJson()->connectTimeout(5)->timeout(20)->retry(2, 250)->throw();
    }

    private function required(string $key): string
    {
        $value = trim((string) config("media_providers.bunny.{$key}"));
        if ($value === '') throw new RuntimeException("Bunny Stream configuration is missing: {$key}.");
        return $value;
    }
}
