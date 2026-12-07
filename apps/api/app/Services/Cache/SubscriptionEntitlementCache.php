<?php

namespace App\Services\Cache;

use Illuminate\Support\Facades\Cache;

/** Customer-scoped cache generation for responses containing subscription entitlements. */
final class SubscriptionEntitlementCache
{
    private const VERSION_TTL_SECONDS = 315360000; // Keep generations longer than any cached response.

    public static function versionFor(int|string|null $userId): int
    {
        if (! $userId || (int) $userId < 1) {
            return 0;
        }

        return (int) Cache::get(self::key((int) $userId), 0);
    }

    public static function invalidateFor(int $userId): void
    {
        if ($userId < 1) {
            return;
        }

        $key = self::key($userId);
        Cache::add($key, 0, self::VERSION_TTL_SECONDS);
        Cache::increment($key);
    }

    private static function key(int $userId): string
    {
        return 'subscription_entitlement_cache_version_'.$userId;
    }
}
