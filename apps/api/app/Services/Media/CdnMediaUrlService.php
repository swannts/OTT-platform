<?php

namespace App\Services\Media;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class CdnMediaUrlService
{
    public function sign(int $assetId, string $file, string $sessionId, int $ttlSeconds = 110): string
    {
        $activeSession = DB::table('playback_sessions')
            ->where('session_id', $sessionId)
            ->whereNull('ended_at')
            ->where('expires_at', '>', now('UTC'))
            ->exists();

        if (! $activeSession) {
            throw new AuthorizationException('Playback session expired or revoked.');
        }

        $ttl = max(30, min($ttlSeconds, 3600));
        $normalizedFile = ltrim($file, '/');
        $provider = strtolower(trim((string) config('media.cdn_provider', env('MEDIA_CDN_PROVIDER', env('CDN_PROVIDER', '')))));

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
        if ($domain === '') {
            return null;
        }

        [$keyPairId, $privateKey] = $this->resolveCloudFrontSigningKey();
        if ($keyPairId === '' || $privateKey === '') {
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

        if (! is_string($policy)) {
            return null;
        }

        $signature = '';
        $signed = @openssl_sign($policy, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        if (! $signed && $this->allowCloudFrontSha1Fallback()) {
            $signed = @openssl_sign($policy, $signature, $privateKey, OPENSSL_ALGO_SHA1);
        }
        if (! $signed) {
            return null;
        }

        $encodedSignature = strtr(base64_encode($signature), ['+' => '-', '=' => '_', '/' => '~']);

        return $resourceUrl
            .'&Expires='.$expires
            .'&Signature='.$encodedSignature
            .'&Key-Pair-Id='.rawurlencode($keyPairId)
            .'&kid='.rawurlencode($keyPairId);
    }

    private function signCloudflare(int $assetId, string $file, string $sessionId, int $ttl): ?string
    {
        $domain = trim((string) config('media.cloudflare_cdn_domain', env('CLOUDFLARE_CDN_DOMAIN', '')));
        if ($domain === '') {
            return null;
        }

        [$kid, $secret] = $this->resolveCloudflareSigningKey();
        if ($secret === '') {
            return null;
        }

        $host = preg_replace('#^https?://#i', '', rtrim($domain, '/'));
        $expires = time() + $ttl;
        $path = "/media/{$assetId}/{$file}";
        $token = rtrim(strtr(base64_encode(hash_hmac('sha256', $path.'|'.$expires.'|'.$sessionId.'|'.$kid, $secret, true)), '+/', '-_'), '=');

        return "https://{$host}{$path}?sessionId=".rawurlencode($sessionId)
            ."&expires={$expires}"
            .'&kid='.rawurlencode($kid)
            ."&token={$token}";
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveCloudFrontSigningKey(): array
    {
        $primaryId = trim((string) config('media.cloudfront_key_pair_id', env('CLOUDFRONT_KEY_PAIR_ID', '')));
        $primaryKey = trim((string) config('media.cloudfront_private_key', env('CLOUDFRONT_PRIVATE_KEY', '')));
        if ($primaryId !== '' && $primaryKey !== '') {
            return [$primaryId, $primaryKey];
        }

        $previousId = trim((string) config('media.cloudfront_previous_key_pair_id', env('CLOUDFRONT_PREVIOUS_KEY_PAIR_ID', '')));
        $previousKey = trim((string) config('media.cloudfront_previous_private_key', env('CLOUDFRONT_PREVIOUS_PRIVATE_KEY', '')));
        if ($previousId !== '' && $previousKey !== '') {
            return [$previousId, $previousKey];
        }

        return ['', ''];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveCloudflareSigningKey(): array
    {
        $primarySecret = trim((string) config('media.cloudflare_cdn_token_secret', env('CLOUDFLARE_CDN_TOKEN_SECRET', '')));
        if ($primarySecret !== '') {
            $primaryKid = trim((string) config('media.cloudflare_cdn_key_id', env('CLOUDFLARE_CDN_KEY_ID', 'v1')));

            return [$primaryKid !== '' ? $primaryKid : 'v1', $primarySecret];
        }

        $previousSecret = trim((string) config('media.cloudflare_cdn_previous_token_secret', env('CLOUDFLARE_CDN_PREVIOUS_TOKEN_SECRET', '')));
        if ($previousSecret !== '') {
            $previousKid = trim((string) config('media.cloudflare_cdn_previous_key_id', env('CLOUDFLARE_CDN_PREVIOUS_KEY_ID', 'v0')));

            return [$previousKid !== '' ? $previousKid : 'v0', $previousSecret];
        }

        return ['', ''];
    }

    private function allowCloudFrontSha1Fallback(): bool
    {
        return filter_var(
            config('media.cloudfront_allow_sha1_fallback', env('CLOUDFRONT_ALLOW_SHA1_FALLBACK', false)),
            FILTER_VALIDATE_BOOLEAN
        );
    }
}
