<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminContentLicensingServiceInterface
{
    /**
     * @return array{window: ?\App\Models\ContentLicenseWindow, country_codes: list<string>}
     */
    public function getWindow(string $contentType, string $contentId): array;

    /**
     * @param array<string, mixed> $data
     * @return array{window: \App\Models\ContentLicenseWindow, country_codes: list<string>}
     */
    public function updateWindow(User $actor, string $contentType, string $contentId, array $data): array;
}
