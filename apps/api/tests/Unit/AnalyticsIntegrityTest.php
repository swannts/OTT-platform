<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use App\Services\Analytics\AnalyticsAlertService;
use App\Services\Analytics\AnalyticsIngestionService;
use App\Services\Analytics\AnalyticsRollupService;
use App\Services\Analytics\EnterpriseAnalyticsHubService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AnalyticsIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_ingestion_rejects_foreign_playback_session_and_public_operational_events(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'UUID Movie',
            'type' => 'movie',
            'duration' => '01:00:00',
            'status' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'content_type' => 'movie',
            'content_id' => $movieUuid,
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
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 20,
                'watched_seconds' => 15,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'operational',
                'event_type' => 'media_processing_failed',
                'occurred_at' => now('UTC')->toIso8601String(),
                'viewer_key' => 'spoofed-viewer-2',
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

    public function test_rollup_distributes_retention_buckets_and_deduplicates_unique_viewers(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'UUID Retention Movie',
            'type' => 'movie',
            'duration' => '00:30:00',
            'status' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'content_type' => 'movie',
            'content_id' => $movieUuid,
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
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 0,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(45)->toIso8601String(),
                'viewer_key' => 'client-ignored',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 15,
                'watched_seconds' => 15,
            ],
            // Interval [15, 45] crosses bucket 0 (15s) and bucket 1 (15s)
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(15)->toIso8601String(),
                'viewer_key' => 'client-ignored',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 45,
                'watched_seconds' => 30,
            ],
            // Duplicate heartbeat at position 45 adds 0s
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(5)->toIso8601String(),
                'viewer_key' => 'client-ignored',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 45,
                'watched_seconds' => 15,
            ],
        ]);
        $this->assertSame(4, $ingested['accepted'], json_encode($ingested));

        /** @var AnalyticsRollupService $rollup */
        $rollup = app(AnalyticsRollupService::class);
        $rollupRes = $rollup->runIncremental(500);
        $this->assertSame('completed', $rollupRes['status'], json_encode($rollupRes));
        $this->assertSame(4, $rollupRes['events_processed'], json_encode($rollupRes));
        $this->assertNotEmpty($rollupRes['run_id']);

        $dhakaDate = $now->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $daily = DB::table('analytics_content_daily')
            ->where('metric_date', $dhakaDate)
            ->where('content_type', 'movie')
            ->where('content_id', $movieUuid)
            ->first();

        $this->assertNotNull($daily);
        $this->assertSame(1, (int) $daily->unique_viewers);
        $this->assertSame(1, (int) $daily->qualified_views);
        $this->assertSame(45, (int) $daily->total_watch_seconds);

        $bucket0 = DB::table('analytics_content_retention')
            ->where('content_type', 'movie')
            ->where('content_id', $movieUuid)
            ->where('bucket_index', 0)
            ->first();
        $bucket1 = DB::table('analytics_content_retention')
            ->where('content_type', 'movie')
            ->where('content_id', $movieUuid)
            ->where('bucket_index', 1)
            ->first();

        $this->assertNotNull($bucket0);
        $this->assertNotNull($bucket1);
        $this->assertSame(30, (int) $bucket0->watch_seconds);
        $this->assertSame(15, (int) $bucket1->watch_seconds);
        $this->assertSame(1, (int) $bucket1->viewers_reached);

        // Task 1: Repeated historical backfill must remain idempotent and never double retention counters
        $dhakaDateStr = $now->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $rollup->runBackfill($dhakaDateStr, $dhakaDateStr, 100);
        $rollup->runBackfill($dhakaDateStr, $dhakaDateStr, 100);

        $bucket0After = DB::table('analytics_content_retention')
            ->where('content_type', 'movie')
            ->where('content_id', $movieUuid)
            ->where('bucket_index', 0)
            ->first();
        $this->assertSame(30, (int) $bucket0After->watch_seconds);
        $this->assertSame(1, (int) $bucket0After->viewers_reached);
    }

    public function test_delayed_out_of_order_heartbeat_and_skip_to_end_completion_gate(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'Completion Gate Movie',
            'type' => 'movie',
            'duration' => '00:10:00', // 600s -> requires >= 510s coverage
            'status' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'content_type' => 'movie',
            'content_id' => $movieUuid,
            'expires_at' => now('UTC')->addHour(),
            'created_at' => now('UTC')->subMinutes(5),
            'updated_at' => now('UTC'),
        ]);

        /** @var AnalyticsIngestionService $ingestion */
        $ingestion = app(AnalyticsIngestionService::class);
        $now = now('UTC');
        $ingestion->ingestBatch($owner, [
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_started',
                'occurred_at' => $now->copy()->subSeconds(50)->toIso8601String(),
                'viewer_key' => 'v',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 0,
                'sequence_number' => 1,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(20)->toIso8601String(),
                'viewer_key' => 'v',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 30,
                'watched_seconds' => 30,
                'sequence_number' => 3,
            ],
            // Delayed out-of-order heartbeat (older timestamp & lower sequence)
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(35)->toIso8601String(),
                'viewer_key' => 'v',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 15,
                'watched_seconds' => 15,
                'sequence_number' => 2,
            ],
            // Skip-to-end completion with only 30s/600s coverage
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_completed',
                'occurred_at' => $now->copy()->subSeconds(10)->toIso8601String(),
                'viewer_key' => 'v',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 595,
                'sequence_number' => 4,
            ],
        ]);

        /** @var AnalyticsRollupService $rollup */
        $rollup = app(AnalyticsRollupService::class);
        $rollup->runIncremental(500);

        $sessionRow = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertNotNull($sessionRow);
        $this->assertSame(30, (int) $sessionRow->last_position_seconds);
        $this->assertSame(0, (int) $sessionRow->rewatch_seconds);
        $this->assertSame(1, (int) $sessionRow->end_reached);
        $this->assertSame(0, (int) $sessionRow->completed);
    }

    public function test_subscription_profitability_alerts_and_department_dashboard_auth(): void
    {
        /** @var EnterpriseAnalyticsHubService $hub */
        $hub = app(EnterpriseAnalyticsHubService::class);

        $subs = $hub->subscriptionIntelligence(
            now('Asia/Dhaka')->subDays(7)->toDateString(),
            now('Asia/Dhaka')->toDateString()
        );
        $this->assertArrayHasKey('active_paid_unique_users', $subs['summary']);

        $prof = $hub->contentProfitability(now('Asia/Dhaka')->format('Y-m'));
        $this->assertSame('BDT', $prof['currency']);
        $this->assertArrayHasKey('advertising_pool_minor', $prof);

        /** @var AnalyticsAlertService $alerts */
        $alerts = app(AnalyticsAlertService::class);
        $alertRes = $alerts->evaluateAll();
        $this->assertSame('completed', $alertRes['status']);

        $user = User::factory()->create();
        $this->expectException(HttpException::class);
        $hub->storeDashboard($user, [
            'name' => 'Unauthorized Dept Board',
            'scope' => 'department',
            'department_id' => (string) Str::uuid(),
            'widgets' => [['key' => 'kpi_revenue']],
        ]);
    }
}
