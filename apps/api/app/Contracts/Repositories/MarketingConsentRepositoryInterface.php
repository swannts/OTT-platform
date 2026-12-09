<?php

namespace App\Contracts\Repositories;

use App\Models\MarketingConsent;
use Illuminate\Support\Collection;

interface MarketingConsentRepositoryInterface
{
    public function getConsentsForUser(int $userId): Collection;

    public function lockUser(int $userId): void;

    public function findConsentForUpdate(int $userId, string $channel): ?MarketingConsent;

    public function createConsent(array $attributes): MarketingConsent;

    public function hasEmailUnsubscribeToken(string $tokenHash): bool;

    public function findEmailDeliveryByUnsubscribeTokenForUpdate(string $tokenHash): ?object;

    public function findPublishedClickDelivery(string $tokenHash): ?object;

    public function markDeliveryClicked(int $deliveryId): void;

    public function markPublishedDeliveryOpened(string $tokenHash): void;
}
