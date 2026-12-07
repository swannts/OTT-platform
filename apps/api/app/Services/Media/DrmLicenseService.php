<?php

namespace App\Services\Media;

use App\Models\Setting;
use App\Models\User;

final class DrmLicenseService
{
    public function isConfigured(): bool
    {
        $provider = $this->resolvedProvider();
        $licenseUrl = $this->resolvedLicenseUrl();
        $secret = (string) config('media.drm_secret', '');

        return $provider !== '' && $provider !== 'none' && $licenseUrl !== '' && $secret !== '';
    }

    /**
     * Build DRM metadata or a short-lived signed entitlement token payload for playback authorization.
     *
     * @return array{enabled: bool, provider: ?string, license_url: ?string, certificate_url: ?string, entitlement_token?: string, expires_at?: string, drm_systems: array{widevine: bool, fairplay: bool, playready: bool}}
     */
    public function licenseForPlayback(
        User $user,
        string $contentType,
        string $contentId,
        string $sessionId,
        int $ttlSeconds = 300
    ): array {
        if (! $this->isConfigured()) {
            return [
                'enabled' => false,
                'provider' => null,
                'license_url' => null,
                'certificate_url' => null,
                'drm_systems' => [
                    'widevine' => false,
                    'fairplay' => false,
                    'playready' => false,
                ],
            ];
        }

        $provider = $this->resolvedProvider();
        $secret = (string) config('media.drm_secret');

        $expiresAt = now('UTC')->addSeconds(max(30, min($ttlSeconds, 3600)));
        $claims = [
            'sub' => (string) $user->getKey(),
            'content_type' => $contentType,
            'content_id' => $contentId,
            'session_id' => $sessionId,
            'provider' => $provider,
            'exp' => $expiresAt->timestamp,
        ];

        $encodedPayload = $this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $secret, true));

        return [
            'enabled' => true,
            'provider' => $provider,
            'license_url' => url('/api/v3/playback/drm-license'),
            'certificate_url' => $this->resolvedCertificateUrl(),
            'entitlement_token' => $encodedPayload.'.'.$signature,
            'expires_at' => $expiresAt->toIso8601String(),
            'drm_systems' => [
                'widevine' => $provider === 'widevine',
                'fairplay' => $provider === 'fairplay',
                'playready' => $provider === 'playready',
            ],
        ];
    }

    /**
     * Verify a short-lived DRM entitlement token and return its claims, or null if invalid/expired.
     *
     * @return array<string, mixed>|null
     */
    public function verifyEntitlementToken(string $token): ?array
    {
        $secret = (string) config('media.drm_secret', '');
        if ($secret === '' || ! str_contains($token, '.')) {
            return null;
        }

        [$encodedPayload, $signature] = explode('.', $token, 2);
        if ($encodedPayload === '' || $signature === '') {
            return null;
        }

        $expectedSignature = $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $secret, true));
        if (! hash_equals($expectedSignature, $signature)) {
            return null;
        }

        $decoded = base64_decode(strtr($encodedPayload, '-_', '+/'), true);
        if (! is_string($decoded)) {
            return null;
        }

        $claims = json_decode($decoded, true);
        if (! is_array($claims) || (int) ($claims['exp'] ?? 0) < time()) {
            return null;
        }

        return $claims;
    }

    private function resolvedProvider(): string
    {
        $fromSetting = Setting::get('drm_provider');
        $provider = is_string($fromSetting) && trim($fromSetting) !== ''
            ? trim($fromSetting)
            : (string) config('media.drm_provider', 'none');

        return strtolower($provider);
    }

    private function resolvedLicenseUrl(): string
    {
        $fromSetting = Setting::get('drm_license_url');

        return is_string($fromSetting) && trim($fromSetting) !== ''
            ? trim($fromSetting)
            : (string) config('media.drm_license_url', '');
    }

    private function resolvedCertificateUrl(): ?string
    {
        $fromSetting = Setting::get('drm_certificate_url');
        $url = is_string($fromSetting) && trim($fromSetting) !== ''
            ? trim($fromSetting)
            : trim((string) config('media.drm_certificate_url', ''));

        return $url !== '' ? $url : null;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
