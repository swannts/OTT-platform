<?php

namespace App\Services\Media;

use App\Models\Setting;
use App\Services\Media\Contracts\DrmProvider;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class WidevineFairPlayDrmProvider implements DrmProvider
{
    private const ALLOWED_CONTENT_TYPES = [
        'application/octet-stream',
        'application/json',
        'application/x-www-form-urlencoded',
    ];

    private const ALLOWED_RESPONSE_CONTENT_TYPES = [
        'application/octet-stream',
        'application/json',
        'text/plain',
    ];

    private const MAX_RESPONSE_BYTES = 262144;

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

    public function validateUpstreamUrl(string $url): void
    {
        $this->resolveAndValidateUpstreamTarget($url);
    }

    /**
     * Resolve and validate an upstream DRM URL, returning the pinned host, port, and public IP.
     *
     * @return array{host: string, port: int, ip: string}
     */
    private function resolveAndValidateUpstreamTarget(string $url): array
    {
        $trimmed = trim($url);
        $parts = parse_url($trimmed);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('DRM license URL must be a valid HTTPS URL.');
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            throw new InvalidArgumentException('DRM license URL must use the HTTPS scheme.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('DRM license URL must not contain userinfo.');
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if ($host === '') {
            throw new InvalidArgumentException('DRM license URL host is missing.');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('DRM license URL port is invalid.');
        }

        $allowedHosts = config('media.drm_allowed_hosts', []);
        if (is_string($allowedHosts)) {
            $allowedHosts = array_filter(array_map('trim', explode(',', $allowedHosts)));
        }
        $normalizedAllowed = is_array($allowedHosts)
            ? array_values(array_map(
                static fn ($h): string => strtolower(rtrim(trim((string) $h), '.')),
                array_filter($allowedHosts, static fn ($h): bool => is_string($h) && trim($h) !== '')
            ))
            : [];

        if ($normalizedAllowed === []) {
            if (app()->environment('production')) {
                throw new InvalidArgumentException('DRM allowed hosts must be configured in production.');
            }
        } elseif (! in_array($host, $normalizedAllowed, true)) {
            throw new InvalidArgumentException('DRM license URL host is not in the configured allowlist.');
        }

        $ipLiteral = trim($host, '[]');
        if (filter_var($ipLiteral, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($ipLiteral, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new InvalidArgumentException('DRM license URL resolves to a disallowed IP address.');
            }

            return ['host' => $host, 'port' => $port, 'ip' => $ipLiteral];
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (! empty($record['ip'])) {
                    $ips[] = (string) $record['ip'];
                }
                if (! empty($record['ipv6'])) {
                    $ips[] = (string) $record['ipv6'];
                }
            }
        }

        $ipv4List = @gethostbynamel($host);
        if (is_array($ipv4List)) {
            foreach ($ipv4List as $ip) {
                $ips[] = (string) $ip;
            }
        }

        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw new InvalidArgumentException('DRM license URL host could not be resolved.');
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new InvalidArgumentException('DRM license URL resolves to a disallowed IP address.');
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public function forwardLicenseRequest(array $claims, string $challengePayload, array $headers = []): array
    {
        if (! $this->isConfigured()) {
            throw new HttpException(503, 'Commercial DRM license proxy is not configured.');
        }

        $licenseUrl = $this->resolvedLicenseUrl();
        try {
            $target = $this->resolveAndValidateUpstreamTarget($licenseUrl);
        } catch (InvalidArgumentException $exception) {
            throw new HttpException(503, $exception->getMessage());
        }

        $secret = trim((string) config('media.drm_secret', ''));
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$challengePayload, $secret);

        $rawContentType = '';
        $sanitizedHeaders = [];
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === 'content-type') {
                $rawContentType = (string) $value;
                continue;
            }
            $sanitizedHeaders[$key] = $value;
        }

        $normalizedContentType = strtolower(trim(explode(';', $rawContentType)[0]));
        $contentType = in_array($normalizedContentType, self::ALLOWED_CONTENT_TYPES, true)
            ? $normalizedContentType
            : 'application/octet-stream';

        $forwardHeaders = array_merge([
            'X-DRM-Provider' => $this->resolvedProvider(),
            'X-DRM-User-Id' => (string) ($claims['sub'] ?? ''),
            'X-DRM-Content-Type' => (string) ($claims['content_type'] ?? ''),
            'X-DRM-Content-Id' => (string) ($claims['content_id'] ?? ''),
            'X-DRM-Session-Id' => (string) ($claims['session_id'] ?? ''),
            'X-DRM-Timestamp' => $timestamp,
            'X-DRM-Signature' => $signature,
        ], $sanitizedHeaders);

        $options = [];
        if (defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [
                CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $target['host'], $target['port'], $target['ip'])],
            ];
        }

        $response = Http::withHeaders($forwardHeaders)
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(10)
            ->withOptions($options)
            ->withBody($challengePayload, $contentType)
            ->post($licenseUrl);

        if ($response->serverError()) {
            throw new HttpException(503, 'Upstream DRM license server is unavailable.');
        }

        $responseBody = $response->body();
        if (strlen($responseBody) > self::MAX_RESPONSE_BYTES) {
            throw new HttpException(502, 'Upstream DRM license response exceeded the maximum allowed size.');
        }

        $rawResponseContentType = (string) ($response->header('Content-Type') ?: 'application/octet-stream');
        $normalizedResponseContentType = strtolower(trim(explode(';', $rawResponseContentType)[0]));
        if (! in_array($normalizedResponseContentType, self::ALLOWED_RESPONSE_CONTENT_TYPES, true)) {
            throw new HttpException(502, 'Upstream DRM license server returned an unsupported content type.');
        }

        return [
            'status' => $response->status(),
            'body' => $responseBody,
            'content_type' => $normalizedResponseContentType,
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

    public function resolvedCertificateUrl(): string
    {
        $fromSetting = Setting::get('drm_certificate_url');
        $url = is_string($fromSetting) && trim($fromSetting) !== ''
            ? trim($fromSetting)
            : (string) config('media.drm_certificate_url', '');

        return trim($url);
    }
}
