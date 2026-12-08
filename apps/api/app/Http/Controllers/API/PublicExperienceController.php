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
        if (! Schema::hasTable('ad_display_campaigns')) {
            return response()->json(['data' => []]);
        }

        $consentGranted = $request->boolean('consent', false);
        $campaigns = DB::table('ad_display_campaigns')
            ->where('status', 'active')
            ->when(! $consentGranted, fn ($q) => $q->where('consent_required', false))
            ->orderByDesc('approved_at')
            ->limit(20)
            ->get(['id', 'name', 'format', 'pacing_mode', 'frequency_cap_per_day', 'consent_required']);

        return response()->json(['data' => $campaigns]);
    }

    public function trackAdEvent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'campaign_id' => ['required', 'uuid', 'exists:ad_display_campaigns,id'],
            'event_type' => ['required', 'in:impression,completion,click'],
            'consent_verified' => ['required', 'boolean'],
        ]);

        $campaign = DB::table('ad_display_campaigns')->where('id', $data['campaign_id'])->first();
        if (! $campaign || $campaign->status !== 'active') {
            return response()->json(['message' => 'Campaign is not active.'], 409);
        }
        if ($campaign->consent_required && ! $data['consent_verified']) {
            return response()->json(['message' => 'Advertising consent is required before recording ad events.'], 403);
        }

        $now = now('UTC');
        DB::table('ad_delivery_events')->insert([
            'id' => (string) Str::uuid7(),
            'campaign_id' => $data['campaign_id'],
            'event_type' => $data['event_type'],
            'user_id' => $request->user()?->getKey(),
            'consent_verified' => (bool) $data['consent_verified'],
            'occurred_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['status' => 'recorded'], 201);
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
