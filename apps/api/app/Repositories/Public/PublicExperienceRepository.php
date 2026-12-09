<?php

namespace App\Repositories\Public;

use App\Contracts\Repositories\PublicExperienceRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublicExperienceRepository implements PublicExperienceRepositoryInterface
{
    public function getFeatureFlags(): Collection
    {
        return DB::table('platform_feature_flags')->pluck('is_enabled', 'flag_key');
    }

    public function getTranslationOverrides(string $locale): Collection
    {
        return DB::table('platform_translation_overrides')->where('locale', $locale)->pluck('translation_value', 'translation_key');
    }

    public function hasAdvertisingConsent(int $userId): bool
    {
        return DB::table('marketing_consents')
            ->where('user_id', $userId)
            ->where('channel', 'advertising')
            ->where('consented', true)
            ->exists();
    }

    public function getActiveDisplayCampaigns(bool $consentGranted, int $limit = 20): Collection
    {
        return DB::table('ad_display_campaigns')
            ->where('status', 'active')
            ->when(! $consentGranted, fn ($q) => $q->where('consent_required', false))
            ->orderByDesc('approved_at')
            ->limit($limit)
            ->get(['id', 'name', 'format', 'pacing_mode', 'frequency_cap_per_day', 'consent_required']);
    }

    public function countTodayImpressions(string $campaignId, CarbonInterface $todayStart, ?int $userId, string $ipHash, bool $lockForUpdate = false): int
    {
        $query = DB::table('ad_delivery_events as e')
            ->leftJoin('ad_delivery_tokens as t', 't.id', '=', 'e.delivery_id')
            ->where('e.campaign_id', $campaignId)
            ->where('e.event_type', 'impression')
            ->where('e.occurred_at', '>=', $todayStart)
            ->when($userId !== null, fn ($q) => $q->where('e.user_id', $userId))
            ->when($userId === null, fn ($q) => $q->whereNull('e.user_id')->where('t.ip_hash', $ipHash));

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->count();
    }

    public function insertDeliveryToken(array $values): void
    {
        DB::table('ad_delivery_tokens')->insert($values);
    }

    public function findValidDeliveryToken(string $deliveryId, string $campaignId): ?object
    {
        return DB::table('ad_delivery_tokens')
            ->where('id', $deliveryId)
            ->where('campaign_id', $campaignId)
            ->where('expires_at', '>', now('UTC'))
            ->first();
    }

    public function findDisplayCampaign(string $campaignId): ?object
    {
        return DB::table('ad_display_campaigns')->where('id', $campaignId)->first();
    }

    public function insertAdDeliveryEvent(array $values): int
    {
        return DB::table('ad_delivery_events')->insertOrIgnore($values);
    }

    public function findActiveHomepageExperiment(string $region, string $device): ?object
    {
        return DB::table('homepage_experiments')
            ->where('status', 'active')
            ->where('target_region', $region)
            ->whereIn('target_device', ['all', $device])
            ->orderByDesc('created_at')
            ->first();
    }
}
