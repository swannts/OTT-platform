<?php

namespace App\Contracts\Services;

use App\Models\User;

interface PublicExperienceServiceInterface
{
    public function runtimeConfig(string $localeInput): array;

    public function activeDisplayAds(?User $actor, string $ipAddress): array;

    public function trackAdEvent(?User $actor, string $ipAddress, array $data): array;

    public function homepageExperiment(?User $actor, string $ipAddress, string $regionInput, string $deviceInput): ?array;
}
