<?php

namespace App\Repositories\Media;

use App\Contracts\Repositories\DrmRepositoryInterface;
use App\Models\Device;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

final class DrmRepository implements DrmRepositoryInterface
{
    public function hasActiveDevice(int|string $userId, int|string $tokenId): bool
    {
        return Device::query()
            ->where('user_id', $userId)
            ->where('sanctum_token_id', $tokenId)
            ->whereNull('deleted_at')
            ->exists();
    }

    public function findActivePlaybackSession(string $sessionId, int|string $userId, int|string $tokenId): ?object
    {
        return DB::table('playback_sessions')
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->where('device_token_id', $tokenId)
            ->whereNull('ended_at')
            ->where('expires_at', '>', now('UTC'))
            ->first();
    }

    public function saveSetting(string $key, string $value): void
    {
        Setting::add($key, $value, 'string');
    }
}
