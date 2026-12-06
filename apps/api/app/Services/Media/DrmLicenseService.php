<?php

namespace App\Services\Media;

use App\Models\User;

final class DrmLicenseService
{
    public function isConfigured(): bool
    {
        $provider = (string) config('media.drm_provider', 'none');
        $licenseUrl = (string) config('media.drm_license_url', '');
        $secret = (string) config('media.drm_secret', '');

        return $provider !== '' && $provider !== 'none' && $licenseUrl !== '' && $secret !== '';
    }

    /**
     * Build DRM metadata or a short-lived signed entitlement token payload for playback authorization.
     *
     * @return array{enabled: bool, provider: ?string, license_url: ?string, entitlement_token?: string, expires_at?: string}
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
            ];
        }

        $provider = (string) config('media.drm_provider');
        $licenseUrl = (string) config('media.drm_license_url');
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
            'license_url' => $licenseUrl,
            'entitlement_token' => $encodedPayload.'.'.$signature,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
