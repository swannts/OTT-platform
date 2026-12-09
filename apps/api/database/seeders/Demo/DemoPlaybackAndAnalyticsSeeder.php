<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Services\Analytics\AnalyticsRollupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class DemoPlaybackAndAnalyticsSeeder
{
    public function run(DemoContext $ctx, bool $skipAnalytics = false): void
    {
        $cfg = $ctx->profileConfig();
        $now = $ctx->asOfUtc;
        $customers = array_values(array_filter(
            $ctx->entities['customers'] ?? [],
            fn (array $c): bool => $c['segment'] !== 'banned'
        ));
        $profiles = $ctx->entities['profiles'] ?? [];
        $movies = array_values(array_filter($ctx->entities['movies'] ?? [], fn (array $m): bool => $m['is_published']));
        $episodes = $ctx->entities['episodes'] ?? [];

        if ($customers === [] || $movies === []) {
            return;
        }

        // Cap session volume cleanly to keep small profile fast while remaining realistic
        $targetSessions = min($cfg['sessions'], max(40, count($customers) * 4));
        $eventBuffer = [];
        $sessionRows = [];
        $divisions = ['Dhaka', 'Chattogram', 'Sylhet', 'Rajshahi', 'Khulna', 'Barishal', 'Rangpur', 'Mymensingh'];
        $devices = ['mobile_android', 'mobile_ios', 'desktop_web', 'android_tv'];
        $searchQueries = ['Seerah', 'Cordoba', 'Ibn Battuta', 'Quran', 'Family', 'Animation', 'Urdu Dubbed Missing', 'Live Makkah'];

        $flushEvents = function () use (&$eventBuffer): void {
            if ($eventBuffer === []) {
                return;
            }
            foreach (array_chunk($eventBuffer, 500) as $chunk) {
                DB::table('analytics_events')->insertOrIgnore($chunk);
            }
            $eventBuffer = [];
        };

        $playbackErrors = [];

        for ($s = 0; $s < $targetSessions; $s++) {
            $cust = $customers[$s % count($customers)];
            $uid = $cust['user']->getKey();
            $profileId = $profiles[$uid] ?? null;
            $viewerKey = "user:{$uid}";

            $isEpisode = ($s % 4 === 0) && $episodes !== [];
            if ($isEpisode) {
                $ep = $episodes[$s % count($episodes)];
                $contentType = 'episode';
                $contentId = $ep['id'];
                $durSec = $ep['duration_seconds'];
            } else {
                // Zipf-like popularity skew toward first few movies
                $mIdx = ($s % 3 === 0) ? ($s % min(5, count($movies))) : ($s % count($movies));
                $mov = $movies[$mIdx];
                $contentType = 'movie';
                $contentId = $mov['id'];
                $durSec = $mov['duration_seconds'];
            }

            $sessionId = $ctx->deterministicUuid("pb-session:{$s}");
            $daysAgo = $s % max(2, min(30, $ctx->entities['days']));
            // Evening peak Bangladesh time (20:00 - 23:30 Asia/Dhaka)
            $startDhaka = $ctx->asOfDhaka->copy()->subDays($daysAgo)->startOfDay()->addHours(19 + ($s % 5))->addMinutes(($s * 7) % 55);
            if ($s === 0) {
                // Explicit cross-midnight Dhaka session (23:59 -> 00:02)
                $startDhaka = $ctx->asOfDhaka->copy()->subDays(1)->startOfDay()->addHours(23)->addMinutes(59);
            }
            $startUtc = $startDhaka->copy()->utc();
            if ($startUtc->gt($now)) {
                $startUtc = $now->copy()->subMinutes(15);
            }

            $scenario = match ($s % 8) {
                0, 1, 2 => 'complete',
                3 => 'partial_abandon',
                4 => 'pause_seek_rewatch',
                5 => 'buffering_quality_drop',
                6 => 'playback_error',
                default => 'short_preview',
            };

            $deviceClass = $devices[$s % count($devices)];
            $appId = str_contains($deviceClass, 'tv') ? 'tv' : (str_contains($deviceClass, 'mobile') ? 'mobile' : 'web');
            $division = $divisions[$s % count($divisions)];

            $sessionRows[] = [
                'session_id' => $sessionId,
                'user_id' => $uid,
                'profile_id' => $profileId,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'last_heartbeat_at' => $startUtc->copy()->addMinutes(5)->toDateTimeString(),
                'expires_at' => $startUtc->copy()->addHours(4)->toDateTimeString(),
                'ended_at' => $startUtc->copy()->addMinutes(10)->toDateTimeString(),
                'created_at' => $startUtc->toDateTimeString(),
                'updated_at' => $startUtc->toDateTimeString(),
            ];
            $ctx->track('playback_sessions', $sessionId, $scenario);

            $seq = 1;
            $pushEv = function (string $cat, string $type, \Illuminate\Support\Carbon $at, array $extra = []) use (
                &$eventBuffer,
                &$seq,
                $ctx,
                $appId,
                $viewerKey,
                $uid,
                $profileId,
                $sessionId,
                $contentType,
                $contentId,
                $deviceClass,
                $division
            ): void {
                $evId = $ctx->deterministicUuid("ev:{$sessionId}:{$seq}:{$type}");
                $eventBuffer[] = array_merge([
                    'id' => $evId,
                    'event_id' => $evId,
                    'schema_version' => '1.0',
                    'event_category' => $cat,
                    'event_type' => $type,
                    'occurred_at' => $at->toDateTimeString(),
                    'received_at' => $at->copy()->addSecond()->toDateTimeString(),
                    'app_id' => $appId,
                    'app_version' => '2.4.0',
                    'viewer_key' => $viewerKey,
                    'user_id' => $uid,
                    'profile_id' => $profileId,
                    'playback_session_id' => $cat === 'playback' ? $sessionId : null,
                    'content_type' => $contentType,
                    'content_id' => $contentId,
                    'media_version' => 'v1',
                    'device_class' => $deviceClass,
                    'os_name' => $appId === 'web' ? 'Windows' : 'Android',
                    'browser_name' => $appId === 'web' ? 'Chrome' : null,
                    'country_code' => 'BD',
                    'division_name' => $division,
                    'search_query' => null,
                    'search_results_count' => null,
                    'position_seconds' => null,
                    'sequence_number' => $cat === 'playback' ? $seq : null,
                    'watched_seconds' => null,
                    'buffer_ms' => null,
                    'bitrate_kbps' => 2400,
                    'resolution' => '1080p',
                    'metadata' => null,
                    'processed_at' => null,
                    'is_server_verified' => 0,
                    'telemetry_source' => $appId,
                    'created_at' => $at->toDateTimeString(),
                ], $extra);
                $seq++;
            };

            $pushEv('content', 'content_impression', $startUtc->copy()->subSeconds(10));
            $pushEv('content', 'content_detail_viewed', $startUtc->copy()->subSeconds(5));
            $pushEv('playback', 'playback_requested', $startUtc->copy()->subSeconds(2));

            if ($scenario === 'playback_error') {
                $pushEv('playback', 'playback_error', $startUtc, ['metadata' => json_encode(['error_code' => 'manifest_timeout'])]);
                $playbackErrors[] = ['user_id' => $uid, 'session_id' => $sessionId, 'at' => $startUtc, 'content_id' => $contentId];
                continue;
            }

            $pushEv('playback', 'playback_started', $startUtc, ['position_seconds' => 0, 'buffer_ms' => 450 + (($s * 37) % 900)]);

            if ($scenario === 'short_preview') {
                $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(15), ['position_seconds' => 15, 'watched_seconds' => 15]);
                $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(16), ['position_seconds' => 15]);
            } elseif ($scenario === 'partial_abandon') {
                $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(30), ['position_seconds' => 30, 'watched_seconds' => 30]);
                $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(60), ['position_seconds' => 60, 'watched_seconds' => 30]);
                $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(65), ['position_seconds' => 60]);
            } elseif ($scenario === 'pause_seek_rewatch') {
                $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(30), ['position_seconds' => 30, 'watched_seconds' => 30]);
                $pushEv('playback', 'playback_paused', $startUtc->copy()->addSeconds(32), ['position_seconds' => 30]);
                $pushEv('playback', 'playback_resumed', $startUtc->copy()->addSeconds(52), ['position_seconds' => 30]);
                $pushEv('playback', 'playback_seeked', $startUtc->copy()->addSeconds(55), ['position_seconds' => 15]);
                $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(85), ['position_seconds' => 45, 'watched_seconds' => 30]);
                $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(86), ['position_seconds' => 45]);
            } elseif ($scenario === 'buffering_quality_drop') {
                $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(30), ['position_seconds' => 30, 'watched_seconds' => 30]);
                $pushEv('playback', 'playback_buffering_started', $startUtc->copy()->addSeconds(35), ['position_seconds' => 35]);
                $pushEv('playback', 'playback_buffering_ended', $startUtc->copy()->addSeconds(41), ['position_seconds' => 35, 'buffer_ms' => 6000]);
                $pushEv('playback', 'playback_quality_changed', $startUtc->copy()->addSeconds(42), ['position_seconds' => 35, 'resolution' => '480p', 'bitrate_kbps' => 800]);
                $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(72), ['position_seconds' => 65, 'watched_seconds' => 30]);
                $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(75), ['position_seconds' => 65]);
            } else {
                // Complete viewing covering >= 90% of duration in clean 60s heartbeat steps (capped at 15 steps for speed)
                $steps = min(15, max(3, (int) ceil(($durSec * 0.9) / 60)));
                $stepSize = (int) ceil(($durSec * 0.92) / $steps);
                $pos = 0;
                $t = $startUtc->copy();
                for ($st = 1; $st <= $steps; $st++) {
                    $pos = min($durSec, $pos + $stepSize);
                    $t = $t->copy()->addSeconds(60);
                    $pushEv('playback', 'playback_heartbeat', $t, ['position_seconds' => $pos, 'watched_seconds' => min(60, $stepSize)]);
                }
                $pushEv('playback', 'playback_completed', $t->copy()->addSecond(), ['position_seconds' => $durSec]);
                $pushEv('playback', 'playback_ended', $t->copy()->addSeconds(2), ['position_seconds' => $durSec]);
            }

            if ($s % 5 === 0) {
                $q = $searchQueries[$s % count($searchQueries)];
                $pushEv('search', 'search_performed', $startUtc->copy()->subSeconds(20), [
                    'search_query' => $q,
                    'search_results_count' => str_contains($q, 'Missing') ? 0 : 4,
                    'content_type' => null,
                    'content_id' => null,
                ]);
            }

            if (count($eventBuffer) >= 500) {
                $flushEvents();
            }
        }

        $flushEvents();

        if ($sessionRows !== []) {
            foreach (array_chunk($sessionRows, 250) as $chunk) {
                DB::table('playback_sessions')->insertOrIgnore($chunk);
            }
        }

        // Seed engagement records (continue_watch, watchlist, reviews) for active subscribers
        $firstMovie = $movies[0];
        foreach (array_slice($customers, 0, min(10, count($customers))) as $idx => $cust) {
            $uid = $cust['user']->getKey();
            if (Schema::hasTable('watchlist')) {
                DB::table('watchlist')->insertOrIgnore([
                    'entertainment_id' => $firstMovie['id'],
                    'user_id' => $uid,
                    'profile_id' => $profiles[$uid] ?? null,
                    'type' => 'movie',
                    'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
            }
            if ($idx < 5 && Schema::hasTable('reviews')) {
                DB::table('reviews')->updateOrInsert(
                    ['user_id' => $uid, 'entertainment_id' => $firstMovie['id']],
                    [
                        'rating' => 4 + ($idx % 2),
                        'review' => 'Thoughtful, well-paced historical documentary.',
                        'created_at' => $now->copy()->subDay()->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]
                );
            }
        }

        $ctx->entities['playback_errors'] = $playbackErrors;

        if (! $skipAnalytics) {
            /** @var AnalyticsRollupService $rollup */
            $rollup = app(AnalyticsRollupService::class);
            for ($pass = 0; $pass < 20; $pass++) {
                $res = $rollup->runIncremental(2000);
                if (($res['events_processed'] ?? 0) === 0) {
                    break;
                }
            }
        }
    }
}
