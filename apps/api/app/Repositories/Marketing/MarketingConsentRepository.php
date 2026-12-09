<?php

namespace App\Repositories\Marketing;

use App\Contracts\Repositories\MarketingConsentRepositoryInterface;
use App\Models\MarketingCampaignDelivery;
use App\Models\MarketingConsent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MarketingConsentRepository implements MarketingConsentRepositoryInterface
{
    public function getConsentsForUser(int $userId): Collection
    {
        return MarketingConsent::query()
            ->where('user_id', $userId)
            ->get(['channel', 'consented', 'consented_at', 'updated_at'])
            ->keyBy('channel');
    }

    public function lockUser(int $userId): void
    {
        DB::table('users')->where('id', $userId)->lockForUpdate()->first();
    }

    public function findConsentForUpdate(int $userId, string $channel): ?MarketingConsent
    {
        return MarketingConsent::query()
            ->where('user_id', $userId)
            ->where('channel', $channel)
            ->lockForUpdate()
            ->first();
    }

    public function createConsent(array $attributes): MarketingConsent
    {
        return MarketingConsent::query()->create($attributes);
    }

    public function hasEmailUnsubscribeToken(string $tokenHash): bool
    {
        return DB::table('marketing_campaign_deliveries')
            ->where('channel', 'email')
            ->where('unsubscribe_token_hash', $tokenHash)
            ->exists();
    }

    public function findEmailDeliveryByUnsubscribeTokenForUpdate(string $tokenHash): ?object
    {
        return MarketingCampaignDelivery::query()
            ->where('channel', 'email')
            ->where('unsubscribe_token_hash', $tokenHash)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function findPublishedClickDelivery(string $tokenHash): ?object
    {
        return DB::table('marketing_campaign_deliveries as d')
            ->join('marketing_campaigns as c', 'c.id', '=', 'd.campaign_id')
            ->where('d.tracking_token_hash', $tokenHash)
            ->where('d.status', 'sent')
            ->where('c.status', 'published')
            ->where(fn ($query) => $query->whereNull('c.expires_at')->orWhere('c.expires_at', '>', now()))
            ->select('d.id', 'd.campaign_id', 'd.variant', 'c.destination_url', 'c.variant_b')
            ->first();
    }

    public function markDeliveryClicked(int $deliveryId): void
    {
        DB::table('marketing_campaign_deliveries')
            ->where('id', $deliveryId)
            ->update(['clicked_at' => DB::raw('COALESCE(clicked_at, NOW())')]);
    }

    public function markPublishedDeliveryOpened(string $tokenHash): void
    {
        DB::table('marketing_campaign_deliveries as d')
            ->join('marketing_campaigns as c', 'c.id', '=', 'd.campaign_id')
            ->where('d.tracking_token_hash', $tokenHash)
            ->where('d.status', 'sent')
            ->where('c.status', 'published')
            ->where(fn ($query) => $query->whereNull('c.expires_at')->orWhere('c.expires_at', '>', now()))
            ->update(['d.opened_at' => DB::raw('COALESCE(d.opened_at, NOW())')]);
    }
}
