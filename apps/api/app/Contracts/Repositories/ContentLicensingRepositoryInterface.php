<?php

namespace App\Contracts\Repositories;

use App\Models\ContentLicenseWindow;
use Illuminate\Database\Eloquent\Model;

interface ContentLicensingRepositoryInterface
{
    public function findContentOrFail(string $contentType, string $contentId, bool $lock = false): Model;

    public function findWindow(string $contentType, string $contentId, bool $lock = false): ?ContentLicenseWindow;

    /**
     * @return list<string>
     */
    public function getAllowedCountryCodes(string $contentType, string $contentId): array;

    /**
     * @param list<string> $countryCodes
     */
    public function replaceAllowedCountryCodes(string $contentType, string $contentId, array $countryCodes, int|string $actorId): void;
}
