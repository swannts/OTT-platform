<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AnalyticsIngestionServiceInterface
{
    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array{accepted: int, deduplicated: int, rejected: int}
     */
    public function ingestBatch(?User $actor, array $events): array;
}
