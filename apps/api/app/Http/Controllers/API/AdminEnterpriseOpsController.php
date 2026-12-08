<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminEnterpriseOpsController extends Controller
{
    private const SAFE_PLATFORM_KEYS = [
        'seo_title',
        'seo_description',
        'maintenance_mode',
        'maintenance_message',
        'invoice_prefix',
        'invoice_footer',
        'mobile_min_version',
        'tv_min_version',
    ];

    public function overview(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'settings.general.manage') || ExplicitPermission::allows($request->user(), 'operations.health.view'), 403);

        $safeSettings = Setting::query()
            ->whereIn('name', self::SAFE_PLATFORM_KEYS)
            ->pluck('val', 'name');

        $devicePlayback = DB::table('playback_sessions as ps')
            ->leftJoin('devices as d', 'd.id', '=', 'ps.device_id')
            ->groupBy('d.platform')
            ->selectRaw("COALESCE(d.platform, 'unknown') as platform, COUNT(*) as session_count")
            ->get();

        $thresholds = DB::table('operations_alert_thresholds')->orderBy('metric_key')->get();
        $failedJobsCount = DB::table('failed_jobs')->count();
        $failedMediaJobsCount = DB::table('media_processing_jobs')->where('status', 'failed')->count();
        $metricValues = [
            'failed_jobs' => $failedJobsCount,
            'failed_media_jobs' => $failedMediaJobsCount,
        ];
        $activeAlerts = $thresholds->filter(fn (object $t): bool => (bool) $t->is_active && isset($metricValues[$t->metric_key]) && $metricValues[$t->metric_key] >= (int) $t->warning_threshold)
            ->map(fn (object $t): array => [
                'metric_key' => $t->metric_key,
                'current_value' => $metricValues[$t->metric_key],
                'severity' => $metricValues[$t->metric_key] >= (int) $t->critical_threshold ? 'critical' : 'warning',
            ])->values();

        return response()->json([
            'data' => [
                'transcode_profiles' => DB::table('media_transcode_profiles')->orderBy('name')->get(),
                'alert_thresholds' => $thresholds,
                'active_alerts' => $activeAlerts,
                'feature_flags' => DB::table('platform_feature_flags')->orderBy('flag_key')->get(),
                'translations' => DB::table('platform_translation_overrides')->orderBy('locale')->orderBy('translation_key')->limit(100)->get(),
                'approval_policies' => DB::table('admin_approval_policies')->orderBy('domain')->get(),
                'recurring_tasks' => DB::table('admin_recurring_tasks')->orderBy('next_run_at')->limit(50)->get(),
                'platform_settings' => $safeSettings,
                'playback_by_platform' => $devicePlayback,
            ],
        ]);
    }

    public function saveTranscodeProfile(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'media.processing.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'heights' => ['required', 'array', 'min:1', 'max:6'],
            'heights.*' => ['integer', 'in:240,360,480,720,1080,1440,2160'],
            'video_codec' => ['required', 'in:h264,h265,vp9'],
            'audio_bitrate_kbps' => ['required', 'integer', 'min:64', 'max:512'],
            'is_default' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]);

        $now = now('UTC');
        DB::table('media_transcode_profiles')->updateOrInsert(
            ['name' => trim($data['name'])],
            [
                'id' => (string) Str::uuid7(),
                'heights' => json_encode(array_values(array_unique($data['heights']))),
                'video_codec' => $data['video_codec'],
                'audio_bitrate_kbps' => (int) $data['audio_bitrate_kbps'],
                'is_default' => (bool) $data['is_default'],
                'is_active' => (bool) $data['is_active'],
                'updated_by' => $request->user()->getKey(),
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
        $audit->record($request->user(), 'media.transcode_profile.saved', 'media_transcode_profile', trim($data['name']), null, $data);

        return response()->json(['data' => DB::table('media_transcode_profiles')->where('name', trim($data['name']))->first()]);
    }

    public function saveAlertThreshold(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'operations.health.view'), 403);
        $data = $request->validate([
            'metric_key' => ['required', 'string', 'max:64'],
            'warning_threshold' => ['required', 'integer', 'min:1'],
            'critical_threshold' => ['required', 'integer', 'gte:warning_threshold'],
            'is_active' => ['required', 'boolean'],
        ]);

        $now = now('UTC');
        DB::table('operations_alert_thresholds')->updateOrInsert(
            ['metric_key' => trim($data['metric_key'])],
            [
                'id' => (string) Str::uuid7(),
                'warning_threshold' => (int) $data['warning_threshold'],
                'critical_threshold' => (int) $data['critical_threshold'],
                'is_active' => (bool) $data['is_active'],
                'updated_by' => $request->user()->getKey(),
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
        $audit->record($request->user(), 'operations.alert_threshold.saved', 'operations_alert_threshold', trim($data['metric_key']), null, $data);

        return response()->json(['data' => DB::table('operations_alert_thresholds')->where('metric_key', trim($data['metric_key']))->first()]);
    }

    public function saveFeatureFlag(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'settings.general.manage'), 403);
        $data = $request->validate([
            'flag_key' => ['required', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_enabled' => ['required', 'boolean'],
        ]);

        $now = now('UTC');
        DB::table('platform_feature_flags')->updateOrInsert(
            ['flag_key' => trim($data['flag_key'])],
            [
                'id' => (string) Str::uuid7(),
                'description' => $data['description'] ?? null,
                'is_enabled' => (bool) $data['is_enabled'],
                'updated_by' => $request->user()->getKey(),
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
        $audit->record($request->user(), 'settings.feature_flag.saved', 'platform_feature_flag', trim($data['flag_key']), null, $data);

        return response()->json(['data' => DB::table('platform_feature_flags')->where('flag_key', trim($data['flag_key']))->first()]);
    }

    public function savePlatformSettings(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'settings.general.manage'), 403);
        $data = $request->validate([
            'settings' => ['required', 'array'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $updated = [];
        foreach ($data['settings'] as $key => $value) {
            if (! in_array($key, self::SAFE_PLATFORM_KEYS, true)) {
                abort(422, "Setting key [{$key}] is not editable through platform settings.");
            }
            Setting::updateOrCreate(
                ['name' => $key],
                ['val' => (string) $value, 'type' => 'string', 'datatype' => 'misc', 'updated_by' => $request->user()->getKey()]
            );
            $updated[$key] = (string) $value;
        }
        $audit->record($request->user(), 'settings.platform.updated', 'setting', 'platform', null, ['keys' => array_keys($updated), 'reason' => trim($data['reason'])]);

        return response()->json(['data' => $updated]);
    }

    public function saveTranslation(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'settings.general.manage'), 403);
        $data = $request->validate([
            'locale' => ['required', 'in:en,bn'],
            'translation_key' => ['required', 'string', 'max:120'],
            'translation_value' => ['required', 'string', 'max:2000'],
        ]);

        $now = now('UTC');
        DB::table('platform_translation_overrides')->updateOrInsert(
            ['locale' => $data['locale'], 'translation_key' => trim($data['translation_key'])],
            [
                'id' => (string) Str::uuid7(),
                'translation_value' => $data['translation_value'],
                'updated_by' => $request->user()->getKey(),
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
        $audit->record($request->user(), 'settings.translation.saved', 'platform_translation', $data['locale'].':'.$data['translation_key'], null, $data);

        return response()->json(['message' => 'Translation override saved.']);
    }

    public function saveApprovalPolicy(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'admin.roles.manage'), 403);
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:64'],
            'default_sla_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'escalation_role' => ['sometimes', 'nullable', 'string', 'max:64'],
            'is_active' => ['required', 'boolean'],
        ]);

        $now = now('UTC');
        DB::table('admin_approval_policies')->updateOrInsert(
            ['domain' => trim($data['domain'])],
            [
                'id' => (string) Str::uuid7(),
                'default_sla_hours' => (int) $data['default_sla_hours'],
                'escalation_role' => $data['escalation_role'] ?? null,
                'is_active' => (bool) $data['is_active'],
                'updated_by' => $request->user()->getKey(),
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
        $audit->record($request->user(), 'approvals.policy.saved', 'admin_approval_policy', trim($data['domain']), null, $data);

        return response()->json(['data' => DB::table('admin_approval_policies')->where('domain', trim($data['domain']))->first()]);
    }

    public function storeRecurringTask(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'admin.tasks.create'), 403);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:191'],
            'cadence' => ['required', 'in:daily,weekly,monthly'],
            'priority' => ['required', 'in:low,medium,high,urgent'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'next_run_at' => ['required', 'date'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('admin_recurring_tasks')->insert([
            'id' => $id,
            'title' => trim($data['title']),
            'cadence' => $data['cadence'],
            'priority' => $data['priority'],
            'assigned_to' => $data['assigned_to'] ?? null,
            'next_run_at' => date('Y-m-d H:i:s', strtotime((string) $data['next_run_at'])),
            'is_active' => true,
            'created_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'admin.recurring_task.created', 'admin_recurring_task', $id, null, $data);

        return response()->json(['data' => DB::table('admin_recurring_tasks')->where('id', $id)->first()], 201);
    }
}
