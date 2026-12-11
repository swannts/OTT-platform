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

        $videos = array_values($ctx->entities['videos'] ?? []);
        $channels = array_values($ctx->entities['channels'] ?? []);

        if ($customers === [] || $movies === []) {
            return;
        }

        // Seed deterministic device rows so playback_sessions.device_token_id and QoE events have valid integers
        $deviceMap = $ctx->entities['devices'] ?? [];
        if (Schema::hasTable('devices')) {
            foreach ($customers as $cIdx => $cust) {
                $uid = $cust['user']->getKey();
                if (isset($deviceMap[$uid])) {
                    continue;
                }
                $devKey = "demo-device-{$uid}";
                $did = DB::table('devices')->where('user_id', $uid)->where('device_id', $devKey)->value('id');
                if (! $did) {
                    $did = (int) DB::table('devices')->insertGetId([
                        'user_id' => $uid,
                        'device_id' => $devKey,
                        'device_name' => $cIdx % 2 === 0 ? 'Dhaka Web Browser' : 'Android Mobile',
                        'active_profile' => $profiles[$uid] ?? null,
                        'platform' => $cIdx % 2 === 0 ? 'web' : 'android',
                        'last_activity' => $now->toDateTimeString(),
                        'created_at' => $now->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]);
                    $ctx->track('devices', (string) $did, 'device');
                }
                $deviceMap[$uid] = (int) $did;
            }
            $ctx->entities['devices'] = $deviceMap;
        }

        $targetSessions = (int) ($cfg['sessions'] ?? 1000);
        $totalDays = max(2, (int) ($ctx->entities['days'] ?? 30));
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

            // Distribute across movie (45%), episode w/ sequential binge (30%), video (15%), livetv (10%)
            $bucketMod = $s % 20;
            if ($bucketMod < 6 && $episodes !== []) {
                // Consecutive binge pairs for same viewer
                $epIdx = ($s % count($episodes));
                $ep = $episodes[$epIdx];
                $contentType = 'episode';
                $contentId = $ep['id'];
                $durSec = max(120, (int) ($ep['duration_seconds'] ?? 1500));
            } elseif ($bucketMod < 9 && $videos !== []) {
                $vid = $videos[$s % count($videos)];
                $contentType = 'video';
                $contentId = is_array($vid) ? $vid['id'] : $vid;
                $durSec = is_array($vid) ? max(120, (int) ($vid['duration_seconds'] ?? 600)) : 600;
            } elseif ($bucketMod >= 18 && $channels !== []) {
                $ch = $channels[$s % count($channels)];
                $contentType = 'livetv';
                $contentId = is_array($ch) ? $ch['id'] : $ch;
                $durSec = 1800;
            } else {
                // Zipf-like popularity skew toward first few movies
                $mIdx = ($s % 3 === 0) ? ($s % min(5, count($movies))) : ($s % count($movies));
                $mov = $movies[$mIdx];
                $contentType = 'movie';
                $contentId = $mov['id'];
                $durSec = max(180, (int) ($mov['duration_seconds'] ?? 1800));
            }

            $sessionId = $ctx->deterministicUuid("pb-session:{$s}");
            // 65% in recent 30 days for rich default BI dashboard; 35% distributed across full historical window
            $recentWindow = min(30, $totalDays);
            $daysAgo = ($s % 100 < 65)
                ? ($s % max(2, $recentWindow))
                : ($s % $totalDays);

            // Realistic Dhaka diurnal curve (daytime + evening peak)
            $hourDhaka = match ($s % 6) {
                0, 1, 2 => 19 + ($s % 5), // Evening peak 19:00-23:00
                3 => 13 + ($s % 4),       // Afternoon 13:00-16:00
                4 => 9 + ($s % 3),        // Morning 09:00-11:00
                default => 20 + ($s % 3),
            };
            $startDhaka = $ctx->asOfDhaka->copy()->subDays($daysAgo)->startOfDay()->addHours($hourDhaka)->addMinutes(($s * 7) % 55);
            if ($s === 0) {
                // Explicit cross-midnight Dhaka session (23:59 -> 00:02)
                $startDhaka = $ctx->asOfDhaka->copy()->subDays(1)->startOfDay()->addHours(23)->addMinutes(59);
            }

            // Last 4 sessions are active overlapping streams around asOfUtc so Live Concurrency > 0
            $isActiveLive = $s >= max(0, $targetSessions - 4);
            $startUtc = $isActiveLive
                ? $now->copy()->subMinutes(4 + ($targetSessions - $s))
                : $startDhaka->copy()->utc();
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
            if ($isActiveLive) {
                $scenario = 'pause_seek_rewatch';
            }

            $deviceClass = $devices[$s % count($devices)];
            $appId = str_contains($deviceClass, 'tv') ? 'tv' : (str_contains($deviceClass, 'mobile') ? 'mobile' : 'web');
            $osName = match ($deviceClass) {
                'mobile_ios' => 'iOS',
                'mobile_android', 'android_tv' => 'Android',
                default => 'Windows',
            };
            $division = $divisions[$s % count($divisions)];
            $playbackSpeed = ($s % 10 === 0) ? 1.5 : (($s % 7 === 0) ? 1.25 : 1.0);

            $seq = 1;
            $lastEventUtc = $startUtc->copy();
            $pushEv = function (string $cat, string $type, \Illuminate\Support\Carbon $at, array $extra = []) use (
                &$eventBuffer,
                &$seq,
                &$lastEventUtc,
                $ctx,
                $appId,
                $viewerKey,
                $uid,
                $profileId,
                $sessionId,
                $contentType,
                $contentId,
                $deviceClass,
                $osName,
                $division
            ): void {
                if ($at->gt($lastEventUtc)) {
                    $lastEventUtc = $at->copy();
                }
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
                    'os_name' => $osName,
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
            if ($s % 12 === 0) {
                $pushEv('content', 'content_watchlisted', $startUtc->copy()->subSeconds(4));
            }
            if ($s % 15 === 0) {
                $pushEv('content', 'content_favorited', $startUtc->copy()->subSeconds(3));
            }
            $pushEv('playback', 'playback_requested', $startUtc->copy()->subSeconds(2));

            if ($scenario === 'playback_error') {
                if ($s % 2 === 0) {
                    $pushEv('playback', 'playback_started', $startUtc, ['position_seconds' => 0, 'buffer_ms' => 550]);
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(30), ['position_seconds' => 30, 'watched_seconds' => 30]);
                    $pushEv('playback', 'playback_error', $startUtc->copy()->addSeconds(40), ['position_seconds' => 35, 'metadata' => json_encode(['error_code' => 'cdn_segment_error'])]);
                } else {
                    $pushEv('playback', 'playback_error', $startUtc, ['metadata' => json_encode(['error_code' => 'manifest_timeout'])]);
                }
                $playbackErrors[] = ['user_id' => $uid, 'session_id' => $sessionId, 'at' => $startUtc, 'content_id' => $contentId];
            } else {
                $pushEv('playback', 'playback_started', $startUtc, [
                    'position_seconds' => 0,
                    'buffer_ms' => 450 + (($s * 37) % 900),
                    'metadata' => json_encode(['playback_speed' => $playbackSpeed]),
                ]);

                if ($scenario === 'short_preview') {
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(15), ['position_seconds' => 15, 'watched_seconds' => 15]);
                    $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(16), ['position_seconds' => 15]);
                } elseif ($scenario === 'partial_abandon') {
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(30), ['position_seconds' => 30, 'watched_seconds' => 30]);
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(60), ['position_seconds' => 60, 'watched_seconds' => 30]);
                    if ($s % 6 === 3) {
                        // Forward seek telemetry
                        $pushEv('playback', 'playback_seeked', $startUtc->copy()->addSeconds(65), ['position_seconds' => min($durSec, 300)]);
                        $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(95), ['position_seconds' => min($durSec, 330), 'watched_seconds' => 30]);
                        $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(98), ['position_seconds' => min($durSec, 330)]);
                    } else {
                        $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(65), ['position_seconds' => 60]);
                    }
                } elseif ($scenario === 'pause_seek_rewatch') {
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(30), [
                        'position_seconds' => (int) round(30 * $playbackSpeed),
                        'watched_seconds' => 30,
                        'metadata' => json_encode(['playback_speed' => $playbackSpeed]),
                    ]);
                    $pushEv('playback', 'playback_paused', $startUtc->copy()->addSeconds(32), ['position_seconds' => 30]);
                    $pushEv('playback', 'playback_resumed', $startUtc->copy()->addSeconds(52), ['position_seconds' => 30]);
                    $pushEv('playback', 'playback_seeked', $startUtc->copy()->addSeconds(55), ['position_seconds' => 15]);
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(85), [
                        'position_seconds' => 45,
                        'watched_seconds' => 30,
                        'metadata' => json_encode(['playback_speed' => $playbackSpeed]),
                    ]);
                    if (! $isActiveLive) {
                        $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(86), ['position_seconds' => 45]);
                    }
                } elseif ($scenario === 'buffering_quality_drop') {
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(30), ['position_seconds' => 30, 'watched_seconds' => 30]);
                    $pushEv('playback', 'playback_buffering_started', $startUtc->copy()->addSeconds(35), ['position_seconds' => 35]);
                    $pushEv('playback', 'playback_buffering_ended', $startUtc->copy()->addSeconds(41), ['position_seconds' => 35, 'buffer_ms' => 6000]);
                    $pushEv('playback', 'playback_quality_changed', $startUtc->copy()->addSeconds(42), ['position_seconds' => 35, 'resolution' => '480p', 'bitrate_kbps' => 800]);
                    $pushEv('playback', 'playback_heartbeat', $startUtc->copy()->addSeconds(72), ['position_seconds' => 65, 'watched_seconds' => 30]);
                    $pushEv('playback', 'playback_ended', $startUtc->copy()->addSeconds(75), ['position_seconds' => 65]);
                } else {
                    // Complete viewing: keep every step <= 80s and real elapsed <= 50s so AnalyticsRollupService validates >= 90% coverage without clamping
                    $targetCover = (int) ceil($durSec * 0.92);
                    $steps = max(4, (int) ceil($targetCover / 80));
                    if ($steps > 24 && $s % 3 !== 0) {
                        // Cap filler long-movie sessions to partial+high progress while 1/3 complete full length
                        $steps = 20;
                    }
                    $stepPos = (int) ceil($targetCover / $steps);
                    $pos = 0;
                    $t = $startUtc->copy();
                    for ($st = 1; $st <= $steps; $st++) {
                        $pos = min($durSec, $pos + $stepPos);
                        $t = $t->copy()->addSeconds(45);
                        $pushEv('playback', 'playback_heartbeat', $t, ['position_seconds' => $pos, 'watched_seconds' => 45]);
                    }
                    if ($pos >= ($durSec * 0.85)) {
                        $pushEv('playback', 'playback_completed', $t->copy()->addSecond(), ['position_seconds' => $durSec]);
                    }
                    $pushEv('playback', 'playback_ended', $t->copy()->addSeconds(2), ['position_seconds' => $pos]);
                }
            }

            $hasSessionViewerKey = Schema::hasColumn('playback_sessions', 'viewer_key');
            $hasSessionMediaVer = Schema::hasColumn('playback_sessions', 'media_version');
            $sessionRow = [
                'session_id' => $sessionId,
                'user_id' => $uid,
                'device_token_id' => $deviceMap[$uid] ?? null,
                'profile_id' => $profileId,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'last_heartbeat_at' => $isActiveLive ? $now->copy()->subSeconds(20)->toDateTimeString() : $lastEventUtc->toDateTimeString(),
                'expires_at' => $isActiveLive ? $now->copy()->addHours(2)->toDateTimeString() : $startUtc->copy()->addHours(4)->toDateTimeString(),
                'ended_at' => $isActiveLive ? null : $lastEventUtc->toDateTimeString(),
                'created_at' => $startUtc->toDateTimeString(),
                'updated_at' => $lastEventUtc->toDateTimeString(),
            ];
            if ($hasSessionViewerKey) {
                $sessionRow['viewer_key'] = $viewerKey;
            }
            if ($hasSessionMediaVer) {
                $sessionRow['media_version'] = 'v1';
            }
            $sessionRows[] = $sessionRow;
            $ctx->track('playback_sessions', $sessionId, $scenario);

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

        // Seed engagement records (watchlists, reviews) for active subscribers
        $firstMovie = $movies[0];
        foreach (array_slice($customers, 0, min(10, count($customers))) as $idx => $cust) {
            $uid = $cust['user']->getKey();
            if (Schema::hasTable('watchlists')) {
                $existingWl = DB::table('watchlists')
                    ->where('user_id', $uid)
                    ->where('entertainment_id', $firstMovie['id'])
                    ->where('type', 'movie')
                    ->value('id');
                if (! $existingWl) {
                    $wlId = (int) DB::table('watchlists')->insertGetId([
                        'entertainment_id' => $firstMovie['id'],
                        'user_id' => $uid,
                        'profile_id' => $profiles[$uid] ?? null,
                        'type' => 'movie',
                        'created_by' => $uid,
                        'updated_by' => $uid,
                        'created_at' => $now->copy()->subDays(2)->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]);
                    $ctx->track('watchlists', (string) $wlId, 'engagement');
                }
            }
            if ($idx < 5 && Schema::hasTable('reviews')) {
                $existingRev = DB::table('reviews')->where('user_id', $uid)->where('entertainment_id', $firstMovie['id'])->value('id');
                if (! $existingRev) {
                    $revId = (int) DB::table('reviews')->insertGetId([
                        'user_id' => $uid,
                        'entertainment_id' => $firstMovie['id'],
                        'rating' => 4 + ($idx % 2),
                        'review' => 'Thoughtful, well-paced historical documentary.',
                        'created_at' => $now->copy()->subDay()->toDateTimeString(),
                        'updated_at' => $now->toDateTimeString(),
                    ]);
                    $ctx->track('reviews', (string) $revId, 'engagement');
                }
            }
        }

        $ctx->entities['playback_errors'] = $playbackErrors;

        if (! $skipAnalytics) {
            /** @var AnalyticsRollupService $rollup */
            $rollup = app(AnalyticsRollupService::class);
            for ($pass = 0; $pass < 200; $pass++) {
                $res = $rollup->runIncremental(2000);
                if (($res['events_processed'] ?? 0) === 0) {
                    break;
                }
            }
        }
    }
}
