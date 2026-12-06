<?php

namespace App\Services\Media;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class CdnMediaUrlService
{
    public function sign(int $assetId, string $file, string $sessionId, int $ttlSeconds = 110, ?int $maximumQuality = null): string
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

        if ($maximumQuality !== null) {
            if (preg_match('/(?:^|\/)(240|360|480|720|1080|1440|2160)p(?:[_\.-]|$)/i', $normalizedFile, $qualityMatch)
                && isset($qualityMatch[1])
                && (int) $qualityMatch[1] > $maximumQuality
            ) {
                throw new AuthorizationException('This plan does not allow the requested video quality.');
            }

            if (in_array(basename($normalizedFile), ['master.m3u8', 'drm_master.m3u8'], true)) {
                return URL::temporarySignedRoute(
                    'playback.media',
                    now()->addSeconds($ttl),
                    ['assetId' => $assetId, 'file' => $normalizedFile, 'sessionId' => $sessionId]
                );
            }
        }

        $provider = strtolower(trim((string) config('media.cdn_provider', env('MEDIA_CDN_PROVIDER', env('CDN_PROVIDER', '')))));

        if ($provider === 'cloudfront') {
            $signed = $this->signCloudFront($assetId, $normalizedFile, $sessionId, $ttl);
            if ($signed !== null) {
                return $signed;
            }
            throw new ServiceUnavailableHttpException(null, 'CloudFront signing is unavailable.');
        }

        if ($provider === 'cloudflare') {
            $signed = $this->signCloudflare($assetId, $normalizedFile, $sessionId, $ttl);
            if ($signed !== null) {
                return $signed;
            }
            throw new ServiceUnavailableHttpException(null, 'Cloudflare signing is unavailable.');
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
        if (! @openssl_sign($policy, $signature, $privateKey, OPENSSL_ALGO_SHA1)) {
            return null;
        }

        $encodedPolicy = $this->cloudFrontBase64Encode($policy);
        $encodedSignature = $this->cloudFrontBase64Encode($signature);

        return $resourceUrl
            .'&Policy='.$encodedPolicy
            .'&Signature='.$encodedSignature
            .'&Key-Pair-Id='.rawurlencode($keyPairId);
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
        $ring = $this->parseKeyRing(config('media.cloudfront_key_ring', env('CLOUDFRONT_KEY_RING', '')));
        foreach ($ring as $entry) {
            if (! $this->isKeyEntryActive($entry)) {
                continue;
            }
            $keyPairId = trim((string) ($entry['key_pair_id'] ?? $entry['kid'] ?? ''));
            $privateKey = trim((string) ($entry['private_key'] ?? ''));
            if ($keyPairId !== '' && $privateKey !== '') {
                return [$keyPairId, $privateKey];
            }
        }
        if ($this->hasConfiguredRing(config('media.cloudfront_key_ring', env('CLOUDFRONT_KEY_RING', '')))) {
            return ['', ''];
        }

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
        $ring = $this->parseKeyRing(config('media.cloudflare_cdn_key_ring', env('CLOUDFLARE_CDN_KEY_RING', '')));
        foreach ($ring as $entry) {
            if (! $this->isKeyEntryActive($entry)) {
                continue;
            }
            $kid = trim((string) ($entry['kid'] ?? ''));
            $secret = trim((string) ($entry['secret'] ?? ''));
            if ($kid !== '' && $secret !== '') {
                return [$kid, $secret];
            }
        }
        if ($this->hasConfiguredRing(config('media.cloudflare_cdn_key_ring', env('CLOUDFLARE_CDN_KEY_RING', '')))) {
            return ['', ''];
        }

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

    /**
     * @return list<array<string, mixed>>
     */
    private function parseKeyRing(mixed $raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, static fn ($item): bool => is_array($item)));
    }

    private function hasConfiguredRing(mixed $raw): bool
    {
        return is_array($raw) || (is_string($raw) && trim($raw) !== '');
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function isKeyEntryActive(array $entry): bool
    {
        $status = strtolower(trim((string) ($entry['status'] ?? 'active')));
        if ($status !== 'active') {
            return false;
        }

        $now = time();
        $notBefore = $this->parseTimestamp($entry['not_before'] ?? null);
        if (isset($entry['not_before']) && $notBefore === null) {
            return false;
        }
        if ($notBefore !== null && $now < $notBefore) {
            return false;
        }

        $notAfter = $this->parseTimestamp($entry['not_after'] ?? null);
        if (isset($entry['not_after']) && $notAfter === null) {
            return false;
        }
        if ($notAfter !== null && $now >= $notAfter) {
            return false;
        }

        return true;
    }

    private function parseTimestamp(mixed $value): ?int
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', trim($value))) {
            $parsed = strtotime($value);

            return $parsed !== false ? $parsed : null;
        }

        return null;
    }

    private function cloudFrontBase64Encode(string $value): string
    {
        return strtr(base64_encode($value), ['+' => '-', '=' => '_', '/' => '~']);
    }
}
