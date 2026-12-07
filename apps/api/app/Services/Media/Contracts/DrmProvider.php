<?php

namespace App\Services\Media\Contracts;

interface DrmProvider
{
    public function key(): string;

    public function isConfigured(): bool;

    /**
     * Forward a verified DRM license challenge to the upstream license server.
     *
     * @param  array<string, mixed>  $claims
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, content_type: string}
     */
    public function forwardLicenseRequest(array $claims, string $challengePayload, array $headers = []): array;
}
