<?php

namespace App\Contracts\Services;

interface ExecutiveAnalyticsServiceInterface
{
    /** @return array<string, mixed> */
    public function overview(string $period): array;

    /** @param array{period: string, department: string, metric_key: string, target_value: int|string, currency?: ?string} $data */
    public function saveTarget(array $data, int|string $actorId): void;
}
