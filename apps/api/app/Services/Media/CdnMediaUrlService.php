<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\URL;

class CdnMediaUrlService
{
    public function sign(int $assetId, string $file, string $sessionId, int $ttlSeconds = 110): string
    {
        $ttl = max(30, min($ttlSeconds, 3600));
        $normalizedFile = ltrim($file, '/');
        $provider = strtolower(trim((string) config('media.cdn_provider', env('CDN_PROVIDER', ''))));

        if ($provider === 'cloudfront') {
            $signed = $this->signCloudFront($assetId, $normalizedFile, $sessionId, $ttl);
            if ($signed !== null) {
                return $signed;
            }
        }

        if ($provider === 'cloudflare') {
            $signed = $this->signCloudflare($assetId, $normalizedFile, $sessionId, $ttl);
            if ($signed !== null) {
                return $signed;
            }
        }

        return URL::temporarySignedRoute(
            'playback.media',
            now()->addSeconds($ttl),
            ['assetId' => $assetId, 'file' => $normalizedFile, 'sessionId' => $sessionId]
        );
    }

    private function signCloudFront(int $assetId, string $file, string $sessionId, int $ttl): ?string
    {
        $domain = trim((string) config('media.cloudfront_domain', env('CLOUDFRONT_DOMAIN', '')));
        $keyPairId = trim((string) config('media.cloudfront_key_pair_id', env('CLOUDFRONT_KEY_PAIR_ID', '')));
        $privateKey = trim((string) config('media.cloudfront_private_key', env('CLOUDFRONT_PRIVATE_KEY', '')));

        if ($domain === '' || $keyPairId === '' || $privateKey === '') {
            return null;
        }

        $host = preg_replace('#^https?://#i', '', rtrim($domain, '/'));
        $expires = time() + $ttl;
        $resourceUrl = "https://{$host}/media/{$assetId}/{$file}?sessionId=".rawurlencode($sessionId);

        $policy = json_encode([
            'Statement' => [[
                'Resource' => $resourceUrl,
                'Condition' => ['DateLessThan' => ['AWS:EpochTime' => $expires]],
            ]],
        ], JSON_UNESCAPED_SLASHES);

        if (! is_string($policy) || ! openssl_sign($policy, $signature, $privateKey, OPENSSL_ALGO_SHA1)) {
            return null;
        }

        $encodedSignature = strtr(base64_encode($signature), ['+' => '-', '=' => '_', '/' => '~']);

        return $resourceUrl.'&Expires='.$expires.'&Signature='.$encodedSignature.'&Key-Pair-Id='.rawurlencode($keyPairId);
    }

    private function signCloudflare(int $assetId, string $file, string $sessionId, int $ttl): ?string
    {
        $domain = trim((string) config('media.cloudflare_cdn_domain', env('CLOUDFLARE_CDN_DOMAIN', '')));
        $secret = trim((string) config('media.cloudflare_cdn_token_secret', env('CLOUDFLARE_CDN_TOKEN_SECRET', '')));

        if ($domain === '' || $secret === '') {
            return null;
        }

        $host = preg_replace('#^https?://#i', '', rtrim($domain, '/'));
        $expires = time() + $ttl;
        $path = "/media/{$assetId}/{$file}";
        $token = rtrim(strtr(base64_encode(hash_hmac('sha256', $path.'|'.$expires.'|'.$sessionId, $secret, true)), '+/', '-_'), '=');

        return "https://{$host}{$path}?sessionId=".rawurlencode($sessionId)."&expires={$expires}&token={$token}";
    }
}
