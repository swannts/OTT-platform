<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Seeds real-time & last-24h streaming, QoE, and media worker telemetry
 * relative to current UTC time so Streaming & Infra BI charts populate.
 */
class DemoRealtimeStreamingSeeder extends Seeder
{
    public function run(): void
    {
        $now = now('UTC');

        $userIds = DB::table('users')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->limit(12)
            ->pluck('id')
            ->all();

        if ($userIds === []) {
            return;
        }

        $movieIds = Schema::hasTable('entertainment')
            ? DB::table('entertainment')->where('type', 'movie')->limit(6)->pluck('id')->all()
            : [1, 2, 3];
        if ($movieIds === []) {
            $movieIds = [1];
        }

        $liveIds = Schema::hasTable('live_tv_channel')
            ? DB::table('live_tv_channel')->whereNull('deleted_at')->limit(3)->pluck('id')->all()
            : [1];
        if ($liveIds === []) {
            $liveIds = [1];
        }

        $deviceClasses = ['desktop', 'mobile', 'tv'];
        $resolutions = ['1080p', '720p', '480p', '4K'];
        $diagCodes = ['BUFFER_STALL', 'BITRATE_DROP', 'CDN_TIMEOUT', 'DRM_LICENSE_RETRY', 'STARTUP_DELAY'];

        $hasViewerKey = Schema::hasColumn('playback_sessions', 'viewer_key');
        $hasMediaVer = Schema::hasColumn('playback_sessions', 'media_version');

        // 1. Seed 8 live active sessions + rollups + recent playback events
        for ($i = 0; $i < 8; $i++) {
            $uid = $userIds[$i % count($userIds)];
            $isLive = $i % 3 === 2;
            $contentType = $isLive ? 'livetv' : ($i % 2 === 0 ? 'movie' : 'episode');
            $contentId = $isLive
                ? (string) $liveIds[$i % count($liveIds)]
                : (string) $movieIds[$i % count($movieIds)];
            $sessionId = sprintf('rt-live-%s-%02d', $now->format('YmdH'), $i + 1);
            $viewerKey = "user:{$uid}";
            $startedAt = $now->copy()->subMinutes(12 + $i * 4);
            $heartbeatAt = $now->copy()->subSeconds(15 + $i * 10);

            $deviceId = Schema::hasTable('devices')
                ? (DB::table('devices')->where('user_id', $uid)->value('id') ?? 1)
                : 1;
            $profileId = Schema::hasTable('user_profiles')
                ? (DB::table('user_profiles')->where('user_id', $uid)->value('id') ?? 1)
                : 1;
            $sessionRow = [
                'session_id' => $sessionId,
                'user_id' => $uid,
                'device_token_id' => $deviceId,
                'profile_id' => $profileId,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'last_heartbeat_at' => $heartbeatAt->toDateTimeString(),
                'expires_at' => $now->copy()->addHours(3)->toDateTimeString(),
                'ended_at' => null,
                'created_at' => $startedAt->toDateTimeString(),
                'updated_at' => $heartbeatAt->toDateTimeString(),
            ];
            if ($hasViewerKey) {
                $sessionRow['viewer_key'] = $viewerKey;
            }
            if ($hasMediaVer) {
                $sessionRow['media_version'] = 'v1';
            }

            DB::table('playback_sessions')->updateOrInsert(['session_id' => $sessionId], $sessionRow);

            if (Schema::hasTable('analytics_session_rollups')) {
                DB::table('analytics_session_rollups')->updateOrInsert(
                    ['playback_session_id' => $sessionId],
                    [
                        'user_id' => $uid,
                        'viewer_key' => $viewerKey,
                        'content_type' => $contentType,
                        'content_id' => $contentId,
                        'first_started_at' => $startedAt->copy()->addSeconds(2)->toDateTimeString(),
                        'is_paused' => false,
                        'is_buffering' => false,
                        'created_at' => $startedAt->toDateTimeString(),
                        'updated_at' => $heartbeatAt->toDateTimeString(),
                    ]
                );
            }

            $deviceClass = $deviceClasses[$i % count($deviceClasses)];
            $resolution = $resolutions[$i % count($resolutions)];
            $this->insertPlaybackEvent($sessionId, $uid, $viewerKey, $contentType, $contentId, 'playback_requested', $startedAt, null, $deviceClass, $resolution);
            $this->insertPlaybackEvent($sessionId, $uid, $viewerKey, $contentType, $contentId, 'playback_started', $startedAt->copy()->addSeconds(2), 240 + ($i * 65), $deviceClass, $resolution);
        }

        // 2. Seed 32 sessions distributed over the last 20 hours for overlap concurrency, starts, latency & errors
        for ($h = 0; $h < 32; $h++) {
            $uid = $userIds[$h % count($userIds)];
            $isLive = $h % 4 === 0;
            $contentType = $isLive ? 'livetv' : ($h % 2 === 0 ? 'movie' : 'episode');
            $contentId = $isLive
                ? (string) $liveIds[$h % count($liveIds)]
                : (string) $movieIds[$h % count($movieIds)];
            $sessionId = sprintf('rt-24h-%s-%02d', $now->format('YmdH'), $h + 1);
            $viewerKey = "user:{$uid}";
            $startAt = $now->copy()->subHours(($h % 20) + 1)->subMinutes(($h * 7) % 50);
            $endAt = $startAt->copy()->addMinutes(18 + ($h % 25));

            $deviceId = Schema::hasTable('devices')
                ? (DB::table('devices')->where('user_id', $uid)->value('id') ?? 1)
                : 1;
            $profileId = Schema::hasTable('user_profiles')
                ? (DB::table('user_profiles')->where('user_id', $uid)->value('id') ?? 1)
                : 1;
            $sessionRow = [
                'session_id' => $sessionId,
                'user_id' => $uid,
                'device_token_id' => $deviceId,
                'profile_id' => $profileId,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'last_heartbeat_at' => $endAt->toDateTimeString(),
                'expires_at' => $startAt->copy()->addHours(4)->toDateTimeString(),
                'ended_at' => $endAt->toDateTimeString(),
                'created_at' => $startAt->toDateTimeString(),
                'updated_at' => $endAt->toDateTimeString(),
            ];
            if ($hasViewerKey) {
                $sessionRow['viewer_key'] = $viewerKey;
            }
            if ($hasMediaVer) {
                $sessionRow['media_version'] = 'v1';
            }

            DB::table('playback_sessions')->updateOrInsert(['session_id' => $sessionId], $sessionRow);

            $deviceClass = $deviceClasses[$h % count($deviceClasses)];
            $resolution = $resolutions[$h % count($resolutions)];
            $this->insertPlaybackEvent($sessionId, $uid, $viewerKey, $contentType, $contentId, 'playback_requested', $startAt, null, $deviceClass, $resolution);

            if ($h % 15 === 14) {
                // Startup error sample
                $this->insertPlaybackEvent($sessionId, $uid, $viewerKey, $contentType, $contentId, 'playback_error', $startAt->copy()->addSeconds(4), 1400, $deviceClass, $resolution);
            } else {
                $this->insertPlaybackEvent($sessionId, $uid, $viewerKey, $contentType, $contentId, 'playback_started', $startAt->copy()->addSeconds(1), 210 + (($h * 37) % 680), $deviceClass, $resolution);
            }

            if ($h < 12 && Schema::hasTable('playback_diagnostic_events')) {
                $occurred = $startAt->copy()->addMinutes(5)->toDateTimeString();
                $code = $diagCodes[$h % count($diagCodes)];
                $exists = DB::table('playback_diagnostic_events')
                    ->where('session_id', $sessionId)
                    ->where('event_code', $code)
                    ->exists();
                if (! $exists) {
                    DB::table('playback_diagnostic_events')->insert([
                        'user_id' => $uid,
                        'device_id' => null,
                        'session_id' => $sessionId,
                        'event_code' => $code,
                        'content_type' => $contentType,
                        'content_id' => $contentId,
                        'occurred_at' => $occurred,
                        'duration_ms' => 380 + ($h * 45),
                        'quality' => $resolution,
                        'created_at' => $occurred,
                        'updated_at' => $occurred,
                    ]);
                }
            }
        }

        // 3. Seed recent media_processing_jobs in the last 24 hours
        if (Schema::hasTable('media_processing_jobs') && Schema::hasTable('media_assets')) {
            $assetIds = DB::table('media_assets')->limit(5)->pluck('id')->all();
            $statuses = ['completed', 'completed', 'completed', 'processing', 'queued'];
            foreach ($assetIds as $idx => $assetId) {
                $status = $statuses[$idx % count($statuses)];
                $createdAt = $now->copy()->subHours(2 + $idx * 3);
                DB::table('media_processing_jobs')->updateOrInsert(
                    ['idempotency_key' => sprintf('rt-job-%s-%d', $now->format('YmdH'), $idx + 1)],
                    [
                        'media_asset_id' => $assetId,
                        'type' => 'transcode',
                        'status' => $status,
                        'attempts' => 1,
                        'max_attempts' => 3,
                        'failure_code' => null,
                        'failure_message' => null,
                        'stage' => $status === 'completed' ? 'packaged' : $status,
                        'progress' => $status === 'completed' ? 100 : ($status === 'processing' ? 64 : 0),
                        'started_at' => $status === 'queued' ? null : $createdAt->toDateTimeString(),
                        'completed_at' => $status === 'completed' ? $createdAt->copy()->addMinutes(8)->toDateTimeString() : null,
                        'created_at' => $createdAt->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }
        }
    }

    private function insertPlaybackEvent(
        string $sessionId,
        int $userId,
        string $viewerKey,
        string $contentType,
        string $contentId,
        string $eventType,
        \Carbon\CarbonInterface $occurredAt,
        ?int $bufferMs,
        string $deviceClass,
        string $resolution
    ): void {
        if (! Schema::hasTable('analytics_events')) {
            return;
        }
        $ts = $occurredAt->toDateTimeString();
        $id = (string) Str::uuid();
        DB::table('analytics_events')->insertOrIgnore([
            'id' => $id,
            'event_id' => (string) Str::uuid(),
            'event_category' => 'playback',
            'event_type' => $eventType,
            'occurred_at' => $ts,
            'received_at' => $ts,
            'user_id' => $userId,
            'viewer_key' => $viewerKey,
            'playback_session_id' => $sessionId,
            'content_type' => $contentType,
            'content_id' => $contentId,
            'device_class' => $deviceClass,
            'resolution' => $resolution,
            'buffer_ms' => $bufferMs,
            'created_at' => $ts,
        ]);
    }
}
