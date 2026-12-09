<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminEnterpriseOpsServiceInterface
{
    public function overview(User $actor): array;

    public function saveTranscodeProfile(User $actor, array $data): object;

    public function saveAlertThreshold(User $actor, array $data): object;

    public function saveFeatureFlag(User $actor, array $data): object;

    public function savePlatformSettings(User $actor, array $data): array;

    public function saveTranslation(User $actor, array $data): void;

    public function saveApprovalPolicy(User $actor, array $data): object;

    public function storeRecurringTask(User $actor, array $data): array;
}
