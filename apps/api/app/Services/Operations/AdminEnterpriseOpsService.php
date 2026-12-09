<?php

namespace App\Services\Operations;

use App\Contracts\Repositories\EnterpriseOpsRepositoryInterface;
use App\Contracts\Services\AdminEnterpriseOpsServiceInterface;
use App\Contracts\Services\AdminTaskServiceInterface;
use App\Models\User;
use App\Repositories\Operations\EnterpriseOpsRepository;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Str;

final class AdminEnterpriseOpsService implements AdminEnterpriseOpsServiceInterface
{
    public function __construct(
        private readonly EnterpriseOpsRepositoryInterface $repository,
        private readonly AdminTaskServiceInterface $tasks,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function overview(User $actor): array
    {
        $data = $this->repository->getOverviewData();
        $thresholds = $data['thresholds'];
        $metricValues = [
            'failed_jobs' => $data['failed_jobs_count'],
            'failed_media_jobs' => $data['failed_media_jobs_count'],
        ];

        $activeAlerts = $thresholds
            ->filter(fn (object $t): bool => (bool) $t->is_active && isset($metricValues[$t->metric_key]) && $metricValues[$t->metric_key] >= (int) $t->warning_threshold)
            ->map(fn (object $t): array => [
                'metric_key' => $t->metric_key,
                'current_value' => $metricValues[$t->metric_key],
                'severity' => $metricValues[$t->metric_key] >= (int) $t->critical_threshold ? 'critical' : 'warning',
            ])->values();

        $canViewTasks = ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_VIEW)
            || ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_CREATE)
            || ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN);

        return [
            'transcode_profiles' => $data['transcode_profiles'],
            'alert_thresholds' => $thresholds,
            'active_alerts' => $activeAlerts,
            'feature_flags' => $data['feature_flags'],
            'translations' => $data['translations'],
            'approval_policies' => $data['approval_policies'],
            'recurring_tasks' => $canViewTasks ? $this->tasks->recurringIndex($actor) : [],
            'platform_settings' => $data['safe_settings'],
            'playback_by_platform' => $data['device_playback'],
        ];
    }

    public function saveTranscodeProfile(User $actor, array $data): object
    {
        $now = now('UTC');
        $name = trim($data['name']);
        $profile = $this->repository->upsertTranscodeProfile($name, [
            'id' => (string) Str::uuid7(),
            'heights' => json_encode(array_values(array_unique($data['heights']))),
            'video_codec' => $data['video_codec'],
            'audio_bitrate_kbps' => (int) $data['audio_bitrate_kbps'],
            'is_default' => (bool) $data['is_default'],
            'is_active' => (bool) $data['is_active'],
            'updated_by' => $actor->getKey(),
            'updated_at' => $now,
            'created_at' => $now,
        ]);

        $this->audit->record($actor, 'media.transcode_profile.saved', 'media_transcode_profile', $name, null, $data);

        return $profile;
    }

    public function saveAlertThreshold(User $actor, array $data): object
    {
        $now = now('UTC');
        $metricKey = trim($data['metric_key']);
        $threshold = $this->repository->upsertAlertThreshold($metricKey, [
            'id' => (string) Str::uuid7(),
            'warning_threshold' => (int) $data['warning_threshold'],
            'critical_threshold' => (int) $data['critical_threshold'],
            'is_active' => (bool) $data['is_active'],
            'updated_by' => $actor->getKey(),
            'updated_at' => $now,
            'created_at' => $now,
        ]);

        $this->audit->record($actor, 'operations.alert_threshold.saved', 'operations_alert_threshold', $metricKey, null, $data);

        return $threshold;
    }

    public function saveFeatureFlag(User $actor, array $data): object
    {
        $now = now('UTC');
        $flagKey = trim($data['flag_key']);
        $flag = $this->repository->upsertFeatureFlag($flagKey, [
            'id' => (string) Str::uuid7(),
            'description' => $data['description'] ?? null,
            'is_enabled' => (bool) $data['is_enabled'],
            'updated_by' => $actor->getKey(),
            'updated_at' => $now,
            'created_at' => $now,
        ]);

        $this->audit->record($actor, 'settings.feature_flag.saved', 'platform_feature_flag', $flagKey, null, $data);

        return $flag;
    }

    public function savePlatformSettings(User $actor, array $data): array
    {
        $updated = [];
        foreach ($data['settings'] as $key => $value) {
            if (! in_array($key, EnterpriseOpsRepository::SAFE_PLATFORM_KEYS, true)) {
                abort(422, "Setting key [{$key}] is not editable through platform settings.");
            }
            $this->repository->upsertPlatformSetting($key, (string) $value, $actor->getKey());
            $updated[$key] = (string) $value;
        }

        $this->audit->record($actor, 'settings.platform.updated', 'setting', 'platform', null, [
            'keys' => array_keys($updated),
            'reason' => trim($data['reason']),
        ]);

        return $updated;
    }

    public function saveTranslation(User $actor, array $data): void
    {
        $now = now('UTC');
        $key = trim($data['translation_key']);
        $this->repository->upsertTranslationOverride($data['locale'], $key, [
            'id' => (string) Str::uuid7(),
            'translation_value' => $data['translation_value'],
            'updated_by' => $actor->getKey(),
            'updated_at' => $now,
            'created_at' => $now,
        ]);

        $this->audit->record($actor, 'settings.translation.saved', 'platform_translation', $data['locale'].':'.$data['translation_key'], null, $data);
    }

    public function saveApprovalPolicy(User $actor, array $data): object
    {
        $now = now('UTC');
        $domain = trim($data['domain']);
        $policy = $this->repository->upsertApprovalPolicy($domain, [
            'id' => (string) Str::uuid7(),
            'default_sla_hours' => (int) $data['default_sla_hours'],
            'escalation_role' => $data['escalation_role'] ?? null,
            'is_active' => (bool) $data['is_active'],
            'updated_by' => $actor->getKey(),
            'updated_at' => $now,
            'created_at' => $now,
        ]);

        $this->audit->record($actor, 'approvals.policy.saved', 'admin_approval_policy', $domain, null, $data);

        return $policy;
    }

    public function storeRecurringTask(User $actor, array $data): array
    {
        return $this->tasks->createRecurring($actor, $data, $this->audit);
    }
}
