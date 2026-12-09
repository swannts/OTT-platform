<?php

namespace App\Repositories\Operations;

use App\Contracts\Repositories\EnterpriseOpsRepositoryInterface;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

final class EnterpriseOpsRepository implements EnterpriseOpsRepositoryInterface
{
    public const SAFE_PLATFORM_KEYS = [
        'seo_title',
        'seo_description',
        'maintenance_mode',
        'maintenance_message',
        'invoice_prefix',
        'invoice_footer',
        'mobile_min_version',
        'tv_min_version',
        'branding_logo_url',
        'branding_favicon_url',
        'branding_primary_color',
        'default_currency',
        'mobile_app_store_url',
        'tv_app_store_url',
        'support_email',
    ];

    public function getOverviewData(): array
    {
        $safeSettings = Setting::query()
            ->whereIn('name', self::SAFE_PLATFORM_KEYS)
            ->pluck('val', 'name');

        $devicePlayback = DB::table('playback_sessions as ps')
            ->leftJoin('devices as d', 'd.id', '=', 'ps.device_id')
            ->groupBy('d.platform')
            ->selectRaw("COALESCE(d.platform, 'unknown') as platform, COUNT(*) as session_count")
            ->get();

        $thresholds = DB::table('operations_alert_thresholds')->orderBy('metric_key')->get();

        return [
            'safe_settings' => $safeSettings,
            'device_playback' => $devicePlayback,
            'thresholds' => $thresholds,
            'failed_jobs_count' => DB::table('failed_jobs')->count(),
            'failed_media_jobs_count' => DB::table('media_processing_jobs')->where('status', 'failed')->count(),
            'transcode_profiles' => DB::table('media_transcode_profiles')->orderBy('name')->get(),
            'feature_flags' => DB::table('platform_feature_flags')->orderBy('flag_key')->get(),
            'translations' => DB::table('platform_translation_overrides')->orderBy('locale')->orderBy('translation_key')->limit(100)->get(),
            'approval_policies' => DB::table('admin_approval_policies')->orderBy('domain')->get(),
        ];
    }

    public function upsertTranscodeProfile(string $name, array $values): object
    {
        DB::table('media_transcode_profiles')->updateOrInsert(['name' => $name], $values);

        return DB::table('media_transcode_profiles')->where('name', $name)->first();
    }

    public function upsertAlertThreshold(string $metricKey, array $values): object
    {
        DB::table('operations_alert_thresholds')->updateOrInsert(['metric_key' => $metricKey], $values);

        return DB::table('operations_alert_thresholds')->where('metric_key', $metricKey)->first();
    }

    public function upsertFeatureFlag(string $flagKey, array $values): object
    {
        DB::table('platform_feature_flags')->updateOrInsert(['flag_key' => $flagKey], $values);

        return DB::table('platform_feature_flags')->where('flag_key', $flagKey)->first();
    }

    public function upsertPlatformSetting(string $key, string $value, int|string $actorId): void
    {
        Setting::updateOrCreate(
            ['name' => $key],
            ['val' => $value, 'type' => 'string', 'datatype' => 'misc', 'updated_by' => $actorId]
        );
    }

    public function upsertTranslationOverride(string $locale, string $key, array $values): void
    {
        DB::table('platform_translation_overrides')->updateOrInsert(
            ['locale' => $locale, 'translation_key' => $key],
            $values
        );
    }

    public function upsertApprovalPolicy(string $domain, array $values): object
    {
        DB::table('admin_approval_policies')->updateOrInsert(['domain' => $domain], $values);

        return DB::table('admin_approval_policies')->where('domain', $domain)->first();
    }
}
