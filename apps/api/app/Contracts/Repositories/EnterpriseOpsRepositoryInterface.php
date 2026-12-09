<?php

namespace App\Contracts\Repositories;

use Illuminate\Support\Collection;

interface EnterpriseOpsRepositoryInterface
{
    public function getOverviewData(): array;

    public function upsertTranscodeProfile(string $name, array $values): object;

    public function upsertAlertThreshold(string $metricKey, array $values): object;

    public function upsertFeatureFlag(string $flagKey, array $values): object;

    public function upsertPlatformSetting(string $key, string $value, int|string $actorId): void;

    public function upsertTranslationOverride(string $locale, string $key, array $values): void;

    public function upsertApprovalPolicy(string $domain, array $values): object;
}
