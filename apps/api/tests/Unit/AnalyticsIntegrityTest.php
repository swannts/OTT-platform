<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use App\Services\Analytics\AnalyticsIngestionService;
use App\Services\Analytics\AnalyticsRollupService;
use App\Services\Analytics\EnterpriseAnalyticsHubService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AnalyticsIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_ingestion_rejects_foreign_playback_session_and_missing_session_for_heartbeat(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $videoId = DB::table('videos')->insertGetId([
            'name' => 'Test Video',
            'duration' => '01:00:00',
            'status' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'content_type' => 'video',
            'content_id' => $videoId,
            'expires_at' => now('UTC')->addHour(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        /** @var AnalyticsIngestionService $ingestion */
        $ingestion = app(AnalyticsIngestionService::class);

        $res = $ingestion->ingestBatch($other, [
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => now('UTC')->toIso8601String(),
                'viewer_key' => 'spoofed-viewer',
                'playback_session_id' => $sessionId,
                'content_type' => 'video',
                'content_id' => $videoId,
                'position_seconds' => 20,
                'watched_seconds' => 15,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => now('UTC')->toIso8601String(),
                'viewer_key' => 'spoofed-viewer-2',
                'content_type' => 'video',
                'content_id' => $videoId,
                'position_seconds' => 20,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'financial',
                'event_type' => 'payment_verified',
                'occurred_at' => now('UTC')->toIso8601String(),
                'viewer_key' => 'spoofed-viewer-3',
            ],
        ]);

        $this->assertSame(0, $res['accepted']);
        $this->assertSame(3, $res['rejected']);
    }

    public function test_rollup_deduplicates_unique_viewers_and_watched_intervals_across_batches(): void
    {
        $owner = User::factory()->create();
        $videoId = DB::table('videos')->insertGetId([
            'name' => 'Rollup Integrity Video',
            'duration' => '00:30:00',
            'status' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'content_type' => 'video',
            'content_id' => $videoId,
            'expires_at' => now('UTC')->addHour(),
            'created_at' => now('UTC')->subMinutes(5),
            'updated_at' => now('UTC'),
        ]);

        /** @var AnalyticsIngestionService $ingestion */
        $ingestion = app(AnalyticsIngestionService::class);
        $now = now('UTC');
        $ingested = $ingestion->ingestBatch($owner, [
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_started',
                'occurred_at' => $now->copy()->subSeconds(60)->toIso8601String(),
                'viewer_key' => 'client-ignored',
                'playback_session_id' => $sessionId,
                'content_type' => 'video',
                'content_id' => $videoId,
                'position_seconds' => 0,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(40)->toIso8601String(),
                'viewer_key' => 'client-ignored',
                'playback_session_id' => $sessionId,
                'content_type' => 'video',
                'content_id' => $videoId,
                'position_seconds' => 20,
                'watched_seconds' => 20,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(20)->toIso8601String(),
                'viewer_key' => 'client-ignored',
                'playback_session_id' => $sessionId,
                'content_type' => 'video',
                'content_id' => $videoId,
                'position_seconds' => 40,
                'watched_seconds' => 20,
            ],
            // Overlapping duplicate heartbeat at position 40 should add 0 watch seconds
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(10)->toIso8601String(),
                'viewer_key' => 'client-ignored',
                'playback_session_id' => $sessionId,
                'content_type' => 'video',
                'content_id' => $videoId,
                'position_seconds' => 40,
                'watched_seconds' => 20,
            ],
        ]);
        $this->assertSame(4, $ingested['accepted'], json_encode($ingested));

        /** @var AnalyticsRollupService $rollup */
        $rollup = app(AnalyticsRollupService::class);
        $rollupRes = $rollup->runIncremental(500);
        $this->assertSame('completed', $rollupRes['status'], json_encode($rollupRes));
        $this->assertSame(4, $rollupRes['events_processed'], json_encode($rollupRes));

        $dhakaDate = $now->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $daily = DB::table('analytics_content_daily')
            ->where('metric_date', $dhakaDate)
            ->where('content_type', 'video')
            ->where('content_id', $videoId)
            ->first();

        $this->assertNotNull($daily);
        $this->assertSame(1, (int) $daily->unique_viewers);
        $this->assertSame(1, (int) $daily->qualified_views);
        $this->assertSame(40, (int) $daily->total_watch_seconds);
    }

    public function test_subscription_intelligence_and_profitability_use_authoritative_tables(): void
    {
        /** @var EnterpriseAnalyticsHubService $hub */
        $hub = app(EnterpriseAnalyticsHubService::class);

        $subs = $hub->subscriptionIntelligence(
            now('Asia/Dhaka')->subDays(7)->toDateString(),
            now('Asia/Dhaka')->toDateString()
        );
        $this->assertArrayHasKey('summary', $subs);
        $this->assertArrayHasKey('active_paid_unique_users', $subs['summary']);

        $prof = $hub->contentProfitability(now('Asia/Dhaka')->format('Y-m'));
        $this->assertSame('BDT', $prof['currency']);
        $this->assertArrayHasKey('subscription_pool_minor', $prof);
    }
}
