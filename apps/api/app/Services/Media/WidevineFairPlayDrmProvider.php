<?php

namespace App\Services\Media;

use App\Models\Setting;
use App\Services\Media\Contracts\DrmProvider;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class WidevineFairPlayDrmProvider implements DrmProvider
{
    public function key(): string
    {
        return $this->resolvedProvider();
    }

    public function isConfigured(): bool
    {
        $provider = $this->resolvedProvider();
        $licenseUrl = $this->resolvedLicenseUrl();
        $secret = trim((string) config('media.drm_secret', ''));

        return $provider !== '' && $provider !== 'none' && $licenseUrl !== '' && $secret !== '';
    }

    public function forwardLicenseRequest(array $claims, string $challengePayload, array $headers = []): array
    {
        if (! $this->isConfigured()) {
            throw new HttpException(503, 'Commercial DRM license proxy is not configured.');
        }

        $licenseUrl = $this->resolvedLicenseUrl();
        $secret = trim((string) config('media.drm_secret', ''));
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$challengePayload, $secret);

        $forwardHeaders = array_merge([
            'X-DRM-Provider' => $this->resolvedProvider(),
            'X-DRM-User-Id' => (string) ($claims['sub'] ?? ''),
            'X-DRM-Content-Type' => (string) ($claims['content_type'] ?? ''),
            'X-DRM-Content-Id' => (string) ($claims['content_id'] ?? ''),
            'X-DRM-Session-Id' => (string) ($claims['session_id'] ?? ''),
            'X-DRM-Timestamp' => $timestamp,
            'X-DRM-Signature' => $signature,
        ], $headers);

        $response = Http::withHeaders($forwardHeaders)
            ->connectTimeout(5)
            ->timeout(10)
            ->withBody($challengePayload, $headers['Content-Type'] ?? 'application/octet-stream')
            ->post($licenseUrl);

        if ($response->serverError()) {
            throw new HttpException(503, 'Upstream DRM license server is unavailable.');
        }

        return [
            'status' => $response->status(),
            'body' => $response->body(),
            'content_type' => (string) ($response->header('Content-Type') ?: 'application/octet-stream'),
        ];
    }

    public function resolvedProvider(): string
    {
        $fromSetting = Setting::get('drm_provider');
        $provider = is_string($fromSetting) && trim($fromSetting) !== ''
            ? trim($fromSetting)
            : (string) config('media.drm_provider', 'none');

        return strtolower($provider);
    }

    public function resolvedLicenseUrl(): string
    {
        $fromSetting = Setting::get('drm_license_url');
        $url = is_string($fromSetting) && trim($fromSetting) !== ''
            ? trim($fromSetting)
            : (string) config('media.drm_license_url', '');

        return trim($url);
    }
}
