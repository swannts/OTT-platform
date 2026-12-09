<?php

namespace App\Contracts\Repositories;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface PublicExperienceRepositoryInterface
{
    public function getFeatureFlags(): Collection;

    public function getTranslationOverrides(string $locale): Collection;

    public function hasAdvertisingConsent(int $userId): bool;

    public function getActiveDisplayCampaigns(bool $consentGranted, int $limit = 20): Collection;

    public function countTodayImpressions(string $campaignId, CarbonInterface $todayStart, ?int $userId, string $ipHash, bool $lockForUpdate = false): int;

    public function insertDeliveryToken(array $values): void;

    public function findValidDeliveryToken(string $deliveryId, string $campaignId): ?object;

    public function findDisplayCampaign(string $campaignId): ?object;

    public function insertAdDeliveryEvent(array $values): int;

    public function findActiveHomepageExperiment(string $region, string $device): ?object;
}
