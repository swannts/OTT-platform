<?php

namespace App\Services\Marketing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MarketingConsentHistoryService
{
    public function record(
        int $userId,
        string $channel,
        bool $consented,
        string $source,
        string $actorType,
        ?int $actorId,
    ): void {
        DB::table('marketing_consent_events')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $userId,
            'channel' => $channel,
            'consented' => $consented,
            'source' => $source,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'changed_at' => now('UTC'),
        ]);
    }
}
