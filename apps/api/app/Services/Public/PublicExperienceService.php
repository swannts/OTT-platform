<?php

namespace App\Services\Public;

use App\Contracts\Repositories\PublicExperienceRepositoryInterface;
use App\Contracts\Services\PublicExperienceServiceInterface;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PublicExperienceService implements PublicExperienceServiceInterface
{
    public function __construct(
        private readonly PublicExperienceRepositoryInterface $repository,
    ) {
    }

    public function runtimeConfig(string $localeInput): array
    {
        $locale = in_array($localeInput, ['en', 'bn'], true) ? $localeInput : 'en';

        $flags = Schema::hasTable('platform_feature_flags')
            ? $this->repository->getFeatureFlags()
            : collect();

        $translations = Schema::hasTable('platform_translation_overrides')
            ? $this->repository->getTranslationOverrides($locale)
            : collect();

        $maintenance = Setting::get('maintenance_mode', '0') === '1';

        return [
            'locale' => $locale,
            'maintenance_mode' => $maintenance,
            'maintenance_message' => $maintenance ? (string) Setting::get('maintenance_message', '') : '',
            'feature_flags' => $flags,
            'translations' => $translations,
            'branding' => [
                'logo_url' => (string) Setting::get('branding_logo_url', ''),
                'favicon_url' => (string) Setting::get('branding_favicon_url', ''),
                'primary_color' => (string) Setting::get('branding_primary_color', ''),
                'default_currency' => (string) Setting::get('default_currency', 'BDT'),
                'support_email' => (string) Setting::get('support_email', ''),
                'seo_title' => (string) Setting::get('seo_title', ''),
                'seo_description' => (string) Setting::get('seo_description', ''),
            ],
            'app_config' => [
                'mobile_min_version' => (string) Setting::get('mobile_min_version', ''),
                'tv_min_version' => (string) Setting::get('tv_min_version', ''),
                'mobile_app_store_url' => (string) Setting::get('mobile_app_store_url', ''),
                'tv_app_store_url' => (string) Setting::get('tv_app_store_url', ''),
            ],
        ];
    }

    public function activeDisplayAds(?User $actor, string $ipAddress): array
    {
        if (! Schema::hasTable('ad_display_campaigns') || ! Schema::hasTable('ad_delivery_tokens')) {
            return [];
        }

        $userId = $actor?->getKey();
        $ipHash = hash('sha256', $ipAddress !== '' ? $ipAddress : 'unknown');
        $consentGranted = false;

        if ($userId !== null && Schema::hasTable('marketing_consents')) {
            $consentGranted = $this->repository->hasAdvertisingConsent((int) $userId);
        }

        $campaigns = $this->repository->getActiveDisplayCampaigns($consentGranted, 20);
        $now = now('UTC');
        $todayStart = $now->copy()->startOfDay();
        $deliveries = [];

        foreach ($campaigns as $campaign) {
            if ((int) ($campaign->daily_budget_minor ?? 0) > 0 && (int) ($campaign->cpm_minor ?? 0) > 0) {
                $campaignImpressionsToday = DB::table('ad_delivery_events')
                    ->where('campaign_id', $campaign->id)
                    ->where('event_type', 'impression')
                    ->where('occurred_at', '>=', $todayStart)
                    ->count();
                $estimatedSpendMinor = (int) intdiv($campaignImpressionsToday * (int) $campaign->cpm_minor, 1000);
                if ($estimatedSpendMinor >= (int) $campaign->daily_budget_minor) {
                    continue;
                }
            }

            if ((int) $campaign->frequency_cap_per_day > 0) {
                $todayImpressions = $this->repository->countTodayImpressions(
                    $campaign->id,
                    $todayStart,
                    $userId !== null ? (int) $userId : null,
                    $ipHash
                );
                if ($todayImpressions >= (int) $campaign->frequency_cap_per_day) {
                    continue;
                }
            }

            $deliveryId = (string) Str::uuid7();
            $this->repository->insertDeliveryToken([
                'id' => $deliveryId,
                'campaign_id' => $campaign->id,
                'user_id' => $userId,
                'ip_hash' => $ipHash,
                'issued_at' => $now,
                'expires_at' => $now->copy()->addMinutes(30),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $deliveries[] = [
                'delivery_id' => $deliveryId,
                'id' => $campaign->id,
                'name' => $campaign->name,
                'format' => $campaign->format,
                'consent_required' => (bool) $campaign->consent_required,
            ];
        }

        return $deliveries;
    }

    public function trackAdEvent(?User $actor, string $ipAddress, array $data): array
    {
        $actorUserId = $actor?->getKey();
        $ipHash = hash('sha256', $ipAddress !== '' ? $ipAddress : 'unknown');

        $token = $this->repository->findValidDeliveryToken($data['delivery_id'], $data['campaign_id']);
        if (! $token) {
            return ['http_status' => 403, 'body' => ['message' => 'Invalid or expired advertisement delivery token.']];
        }

        if ($token->user_id !== null && (int) $token->user_id !== (int) $actorUserId) {
            return ['http_status' => 403, 'body' => ['message' => 'Delivery token does not belong to the authenticated viewer.']];
        }
        if ($token->user_id === null && $token->ip_hash !== $ipHash) {
            return ['http_status' => 403, 'body' => ['message' => 'Delivery token viewer binding mismatch.']];
        }

        $campaign = $this->repository->findDisplayCampaign($data['campaign_id']);
        if (! $campaign || $campaign->status !== 'active') {
            return ['http_status' => 409, 'body' => ['message' => 'Campaign is not active.']];
        }

        $authoritativeConsent = false;
        if ($actorUserId !== null && Schema::hasTable('marketing_consents')) {
            $authoritativeConsent = $this->repository->hasAdvertisingConsent((int) $actorUserId);
        }
        if ($campaign->consent_required && ! $authoritativeConsent) {
            return ['http_status' => 403, 'body' => ['message' => 'Authoritative advertising consent record is required before recording ad events.']];
        }

        $result = DB::transaction(function () use ($data, $campaign, $token, $actorUserId, $ipHash, $authoritativeConsent): string {
            $now = now('UTC');
            if ($data['event_type'] === 'impression' && (int) $campaign->frequency_cap_per_day > 0) {
                $todayStart = $now->copy()->startOfDay();
                $todayCount = $this->repository->countTodayImpressions(
                    $data['campaign_id'],
                    $todayStart,
                    $actorUserId !== null ? (int) $actorUserId : null,
                    $ipHash,
                    true
                );
                if ($todayCount >= (int) $campaign->frequency_cap_per_day) {
                    return 'frequency_capped';
                }
            }

            $inserted = $this->repository->insertAdDeliveryEvent([
                'id' => (string) Str::uuid7(),
                'campaign_id' => $data['campaign_id'],
                'delivery_id' => $data['delivery_id'],
                'event_type' => $data['event_type'],
                'user_id' => $actorUserId ?? $token->user_id,
                'consent_verified' => $authoritativeConsent,
                'occurred_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $inserted > 0 ? 'recorded' : 'already_recorded';
        }, 3);

        if ($result === 'frequency_capped') {
            return ['http_status' => 429, 'body' => ['message' => 'Advertisement daily frequency cap reached.']];
        }

        return ['http_status' => $result === 'recorded' ? 201 : 200, 'body' => ['status' => $result]];
    }

    public function homepageExperiment(?User $actor, string $ipAddress, string $regionInput, string $deviceInput): ?array
    {
        if (! Schema::hasTable('homepage_experiments')) {
            return null;
        }

        $region = strtoupper(trim($regionInput ?: 'BD'));
        $device = strtolower(trim($deviceInput ?: 'web'));

        $experiment = $this->repository->findActiveHomepageExperiment($region, $device);
        if (! $experiment) {
            return null;
        }

        $bucketKey = (string) ($actor?->getKey() ?: ($ipAddress !== '' ? $ipAddress : 'guest'));
        $bucket = abs(crc32($experiment->id.'|'.$bucketKey)) % 100;
        $variant = $bucket < (int) $experiment->traffic_split_pct ? 'variant_a' : 'variant_b';

        return [
            'experiment_id' => $experiment->id,
            'name' => $experiment->name,
            'assigned_variant' => $variant,
            'config' => json_decode((string) ($experiment->{$variant} ?? '{}'), true),
        ];
    }
}
