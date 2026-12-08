<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PublicExperienceController extends Controller
{
    public function runtimeConfig(Request $request): JsonResponse
    {
        $locale = in_array($request->string('locale')->toString(), ['en', 'bn'], true)
            ? $request->string('locale')->toString()
            : 'en';

        $flags = Schema::hasTable('platform_feature_flags')
            ? DB::table('platform_feature_flags')->pluck('is_enabled', 'flag_key')
            : collect();

        $translations = Schema::hasTable('platform_translation_overrides')
            ? DB::table('platform_translation_overrides')->where('locale', $locale)->pluck('translation_value', 'translation_key')
            : collect();

        $maintenance = \App\Models\Setting::get('maintenance_mode', '0') === '1';

        return response()->json([
            'data' => [
                'locale' => $locale,
                'maintenance_mode' => $maintenance,
                'maintenance_message' => $maintenance ? (string) \App\Models\Setting::get('maintenance_message', '') : '',
                'feature_flags' => $flags,
                'translations' => $translations,
            ],
        ]);
    }

    public function activeDisplayAds(Request $request): JsonResponse
    {
        if (! Schema::hasTable('ad_display_campaigns') || ! Schema::hasTable('ad_delivery_tokens')) {
            return response()->json(['data' => []]);
        }

        $userId = $request->user()?->getKey();
        $ipHash = hash('sha256', (string) ($request->ip() ?: 'unknown'));
        $consentGranted = $request->boolean('consent', false);

        if ($userId !== null && Schema::hasTable('marketing_consents')) {
            $dbConsent = DB::table('marketing_consents')
                ->where('user_id', $userId)
                ->where('channel', 'advertising')
                ->value('consented');
            if ($dbConsent !== null) {
                $consentGranted = (bool) $dbConsent;
            }
        }

        $campaigns = DB::table('ad_display_campaigns')
            ->where('status', 'active')
            ->when(! $consentGranted, fn ($q) => $q->where('consent_required', false))
            ->orderByDesc('approved_at')
            ->limit(20)
            ->get(['id', 'name', 'format', 'pacing_mode', 'frequency_cap_per_day', 'consent_required']);

        $now = now('UTC');
        $todayStart = $now->copy()->startOfDay();
        $deliveries = [];

        foreach ($campaigns as $campaign) {
            if ((int) $campaign->frequency_cap_per_day > 0) {
                $todayImpressions = DB::table('ad_delivery_events as e')
                    ->leftJoin('ad_delivery_tokens as t', 't.id', '=', 'e.delivery_id')
                    ->where('e.campaign_id', $campaign->id)
                    ->where('e.event_type', 'impression')
                    ->where('e.occurred_at', '>=', $todayStart)
                    ->when($userId !== null, fn ($q) => $q->where('e.user_id', $userId))
                    ->when($userId === null, fn ($q) => $q->whereNull('e.user_id')->where('t.ip_hash', $ipHash))
                    ->count();
                if ($todayImpressions >= (int) $campaign->frequency_cap_per_day) {
                    continue;
                }
            }

            $deliveryId = (string) Str::uuid7();
            DB::table('ad_delivery_tokens')->insert([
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

        return response()->json(['data' => $deliveries]);
    }

    public function trackAdEvent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'delivery_id' => ['required', 'uuid'],
            'campaign_id' => ['required', 'uuid', 'exists:ad_display_campaigns,id'],
            'event_type' => ['required', 'in:impression,completion,click'],
            'consent_verified' => ['required', 'boolean'],
        ]);

        $actorUserId = $request->user()?->getKey();
        $ipHash = hash('sha256', (string) ($request->ip() ?: 'unknown'));

        $token = DB::table('ad_delivery_tokens')
            ->where('id', $data['delivery_id'])
            ->where('campaign_id', $data['campaign_id'])
            ->where('expires_at', '>', now('UTC'))
            ->first();
        if (! $token) {
            return response()->json(['message' => 'Invalid or expired advertisement delivery token.'], 403);
        }

        if ($token->user_id !== null && (int) $token->user_id !== (int) $actorUserId) {
            return response()->json(['message' => 'Delivery token does not belong to the authenticated viewer.'], 403);
        }
        if ($token->user_id === null && $token->ip_hash !== $ipHash) {
            return response()->json(['message' => 'Delivery token viewer binding mismatch.'], 403);
        }

        $campaign = DB::table('ad_display_campaigns')->where('id', $data['campaign_id'])->first();
        if (! $campaign || $campaign->status !== 'active') {
            return response()->json(['message' => 'Campaign is not active.'], 409);
        }

        $authoritativeConsent = (bool) $data['consent_verified'];
        if ($actorUserId !== null && Schema::hasTable('marketing_consents')) {
            $dbConsent = DB::table('marketing_consents')
                ->where('user_id', $actorUserId)
                ->where('channel', 'advertising')
                ->value('consented');
            if ($dbConsent !== null) {
                $authoritativeConsent = (bool) $dbConsent;
            }
        }
        if ($campaign->consent_required && ! $authoritativeConsent) {
            return response()->json(['message' => 'Advertising consent is required before recording ad events.'], 403);
        }

        $result = DB::transaction(function () use ($data, $campaign, $token, $actorUserId, $ipHash, $authoritativeConsent): string {
            $now = now('UTC');
            if ($data['event_type'] === 'impression' && (int) $campaign->frequency_cap_per_day > 0) {
                $todayStart = $now->copy()->startOfDay();
                $todayCount = DB::table('ad_delivery_events as e')
                    ->leftJoin('ad_delivery_tokens as t', 't.id', '=', 'e.delivery_id')
                    ->where('e.campaign_id', $data['campaign_id'])
                    ->where('e.event_type', 'impression')
                    ->where('e.occurred_at', '>=', $todayStart)
                    ->when($actorUserId !== null, fn ($q) => $q->where('e.user_id', $actorUserId))
                    ->when($actorUserId === null, fn ($q) => $q->whereNull('e.user_id')->where('t.ip_hash', $ipHash))
                    ->lockForUpdate()
                    ->count();
                if ($todayCount >= (int) $campaign->frequency_cap_per_day) {
                    return 'frequency_capped';
                }
            }

            $inserted = DB::table('ad_delivery_events')->insertOrIgnore([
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
            return response()->json(['message' => 'Advertisement daily frequency cap reached.'], 429);
        }

        return response()->json(['status' => $result], $result === 'recorded' ? 201 : 200);
    }

    public function homepageExperiment(Request $request): JsonResponse
    {
        if (! Schema::hasTable('homepage_experiments')) {
            return response()->json(['data' => null]);
        }

        $region = strtoupper(trim((string) ($request->string('region')->toString() ?: 'BD')));
        $device = strtolower(trim((string) ($request->string('device')->toString() ?: 'web')));

        $experiment = DB::table('homepage_experiments')
            ->where('status', 'active')
            ->where('target_region', $region)
            ->whereIn('target_device', ['all', $device])
            ->orderByDesc('created_at')
            ->first();

        if (! $experiment) {
            return response()->json(['data' => null]);
        }

        $bucketKey = (string) ($request->user()?->getKey() ?: $request->ip() ?: 'guest');
        $bucket = abs(crc32($experiment->id.'|'.$bucketKey)) % 100;
        $variant = $bucket < (int) $experiment->traffic_split_pct ? 'variant_a' : 'variant_b';

        return response()->json([
            'data' => [
                'experiment_id' => $experiment->id,
                'name' => $experiment->name,
                'assigned_variant' => $variant,
                'config' => json_decode((string) ($experiment->{$variant} ?? '{}'), true),
            ],
        ]);
    }
}
