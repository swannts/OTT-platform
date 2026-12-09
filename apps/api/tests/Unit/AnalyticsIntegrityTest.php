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

    public function test_backfill_rejects_non_positive_chunk_size_before_mutating_data(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('chunk size must be greater than zero');

        app(AnalyticsRollupService::class)->runBackfill('2026-12-01', '2026-12-01', 0);
    }

    public function test_revenue_intelligence_keeps_currencies_separate_and_preserves_negative_net_cash(): void
    {
        $user = User::factory()->create();
        $now = now('UTC');
        $paymentIds = [];
        foreach ([['BDT', 10000], ['USD', 5000]] as [$currency, $amountMinor]) {
            $paymentIds[$currency] = DB::table('verified_payments')->insertGetId([
                'gateway' => 'sslcommerz',
                'provider_reference' => 'analytics-currency-'.strtolower($currency).'-'.Str::uuid7(),
                'user_id' => $user->getKey(),
                'purchase_type' => 'subscription',
                'purchase_id' => 1,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'fulfilled_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ([['BDT', 12500], ['USD', 1500]] as [$currency, $amountMinor]) {
            DB::table('refund_requests')->insert([
                'verified_payment_id' => $paymentIds[$currency],
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'reason' => 'Analytics currency regression fixture.',
                'status' => 'succeeded',
                'idempotency_key' => (string) Str::uuid7(),
                'requested_by' => $user->getKey(),
                'executed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $date = $now->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $result = app(EnterpriseAnalyticsHubService::class)->revenueIntelligence($date, $date);
        $currencyRows = collect($result['collected_by_currency'])->keyBy('currency');

        $this->assertSame(10000, (int) $currencyRows->get('BDT')['gross_minor']);
        $this->assertSame(12500, (int) $currencyRows->get('BDT')['refund_minor']);
        $this->assertSame(-2500, (int) $currencyRows->get('BDT')['net_collected_minor']);
        $this->assertSame(5000, (int) $currencyRows->get('USD')['gross_minor']);
        $this->assertSame(1500, (int) $currencyRows->get('USD')['refund_minor']);
        $this->assertSame(3500, (int) $currencyRows->get('USD')['net_collected_minor']);
        $this->assertSame(12500, (int) $result['refund_total_minor']);
    }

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
        $dhakaDate = $now->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $backfill = $rollup->runBackfill($dhakaDate, $dhakaDate, 100);
        $this->assertSame('completed', $backfill['status'], json_encode($backfill));
        $this->assertSame(4, $backfill['events_processed'], json_encode($backfill));

        // Events included by the rebuild are reconciled to processed, so the
        // incremental worker cannot count them a second time.
        $this->assertSame(4, DB::table('analytics_events')->whereNotNull('processed_at')->count());
        $rollupRes = $rollup->runIncremental(500);
        $this->assertSame('completed', $rollupRes['status'], json_encode($rollupRes));
        $this->assertSame(0, $rollupRes['events_processed'], json_encode($rollupRes));
        $this->assertNotEmpty($rollupRes['run_id']);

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
        $rollup->runBackfill($dhakaDate, $dhakaDate, 100);
        $rollup->runBackfill($dhakaDate, $dhakaDate, 100);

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
                'occurred_at' => $now->copy()->subSeconds(35)->toIso8601String(),
                'viewer_key' => 'v',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 30,
                'watched_seconds' => 30,
                'sequence_number' => 3,
            ],
            // A delayed lower-sequence heartbeat cannot extend the already observed frontier.
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(20)->toIso8601String(),
                'viewer_key' => 'v',
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 100,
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
        $this->assertSame(30, (int) $sessionRow->unique_coverage_seconds);
        $this->assertSame(0, (int) $sessionRow->rewatch_seconds);
        $this->assertSame(1, (int) $sessionRow->end_reached);
        $this->assertSame(0, (int) $sessionRow->completed);
    }

    public function test_accepted_late_heartbeat_repairs_daily_and_retention_buckets(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'Late Heartbeat Retention Movie',
            'type' => 'movie',
            'duration' => '00:10:00',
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
            'created_at' => now('UTC')->subMinute(),
            'updated_at' => now('UTC'),
        ]);

        $now = now('UTC');
        app(AnalyticsIngestionService::class)->ingestBatch($owner, [
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_started',
                'occurred_at' => $now->copy()->subSeconds(30)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 0, 'sequence_number' => 1,
            ],
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(20)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 120, 'watched_seconds' => 15, 'sequence_number' => 3,
            ],
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(10)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 90, 'watched_seconds' => 15, 'sequence_number' => 2,
            ],
        ]);

        app(AnalyticsRollupService::class)->runIncremental(100);

        $session = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $day = $now->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $daily = DB::table('analytics_content_daily')->where('metric_date', $day)->where('content_id', $movieUuid)->first();
        $this->assertSame(30, (int) $session->unique_coverage_seconds);
        $this->assertSame(1, (int) $session->qualified_counted);
        $this->assertSame(30, (int) $daily->total_watch_seconds);
        $this->assertSame(1, (int) $daily->qualified_views);
        $this->assertSame(15, (int) DB::table('analytics_content_retention_daily')->where('metric_date', $day)->where('content_id', $movieUuid)->where('bucket_index', 2)->value('watch_seconds'));
        $this->assertSame(15, (int) DB::table('analytics_content_retention_daily')->where('metric_date', $day)->where('content_id', $movieUuid)->where('bucket_index', 3)->value('watch_seconds'));
    }

    public function test_short_video_can_meet_completion_coverage_without_a_thirty_second_floor(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'Short Video',
            'type' => 'movie',
            'duration' => '00:00:10',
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
            'created_at' => now('UTC')->subMinute(),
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
                'occurred_at' => $now->copy()->subSeconds(20)->toIso8601String(),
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
                'occurred_at' => $now->copy()->subSeconds(10)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 9,
                'watched_seconds' => 9,
                'sequence_number' => 2,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_completed',
                'occurred_at' => $now->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 9,
                'sequence_number' => 3,
            ],
        ]);

        app(AnalyticsRollupService::class)->runIncremental(100);

        $session = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $day = $now->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $daily = DB::table('analytics_content_daily')->where('metric_date', $day)
            ->where('content_type', 'movie')->where('content_id', $movieUuid)->first();

        $this->assertSame(1, (int) $session->completed);
        $this->assertSame(1, (int) $daily->completions);
    }

    public function test_unknown_duration_content_is_not_classified_as_completed(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'Unknown Duration Clip',
            'type' => 'movie',
            'duration' => null,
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
            'created_at' => now('UTC')->subMinute(),
            'updated_at' => now('UTC'),
        ]);

        $now = now('UTC');
        app(AnalyticsIngestionService::class)->ingestBatch($owner, [
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_started',
                'occurred_at' => $now->copy()->subSeconds(40)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 0, 'sequence_number' => 1,
            ],
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(20)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 45, 'watched_seconds' => 45, 'sequence_number' => 2,
            ],
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(5)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 95, 'watched_seconds' => 50, 'sequence_number' => 3,
            ],
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_completed',
                'occurred_at' => $now->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 95, 'sequence_number' => 4,
            ],
        ]);

        app(AnalyticsRollupService::class)->runIncremental(100);

        $session = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertSame(0, (int) $session->completed);
        $this->assertSame(0, (int) DB::table('analytics_content_daily')->where('content_id', $movieUuid)->sum('completions'));
    }

    public function test_delayed_resume_does_not_override_newer_pause_state(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid, 'name' => 'Lifecycle Ordering Test', 'type' => 'movie',
            'duration' => '00:10:00', 'status' => 1, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId, 'user_id' => $owner->getKey(), 'content_type' => 'movie',
            'content_id' => $movieUuid, 'expires_at' => now('UTC')->addHour(),
            'created_at' => now('UTC')->subMinute(), 'updated_at' => now('UTC'),
        ]);

        $now = now('UTC');
        $ingestion = app(AnalyticsIngestionService::class);
        $ingestion->ingestBatch($owner, [
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_started',
                'occurred_at' => $now->copy()->subSeconds(30)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 0, 'sequence_number' => 1,
            ],
            [
                'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_paused',
                'occurred_at' => $now->copy()->subSeconds(10)->toIso8601String(), 'playback_session_id' => $sessionId,
                'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 20, 'sequence_number' => 2,
            ],
        ]);
        app(AnalyticsRollupService::class)->runIncremental(100);

        $ingestion->ingestBatch($owner, [[
            'event_id' => (string) Str::uuid(), 'event_category' => 'playback', 'event_type' => 'playback_resumed',
            'occurred_at' => $now->copy()->subSeconds(15)->toIso8601String(), 'playback_session_id' => $sessionId,
            'content_type' => 'movie', 'content_id' => $movieUuid, 'position_seconds' => 15, 'sequence_number' => 3,
        ]]);
        app(AnalyticsRollupService::class)->runIncremental(100);

        $session = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertSame(1, (int) $session->is_paused);
        $this->assertSame(2, (int) $session->last_sequence);
    }

    public function test_backfill_preserves_and_advances_session_state_across_dhaka_midnight(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'Midnight Session',
            'type' => 'movie',
            'duration' => '00:10:00',
            'status' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $boundary = now('UTC')->copy()->setTimezone('Asia/Dhaka')->startOfDay()->utc();
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'content_type' => 'movie',
            'content_id' => $movieUuid,
            'expires_at' => now('UTC')->addHour(),
            'created_at' => $boundary->copy()->subMinute(),
            'updated_at' => now('UTC'),
        ]);
        DB::table('analytics_session_rollups')->insert([
            'playback_session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'viewer_key' => 'user:'.$owner->getKey(),
            'content_type' => 'movie',
            'content_id' => $movieUuid,
            'media_version' => 'v1',
            'content_duration_seconds' => 600,
            'accumulated_watched_seconds' => 15,
            'unique_coverage_seconds' => 15,
            'rewatch_seconds' => 0,
            'qualified_counted' => false,
            'last_position_seconds' => 15,
            'last_sequence' => 1,
            'max_position_seconds' => 15,
            'watched_intervals' => json_encode([[0, 15]]),
            'is_paused' => false,
            'is_buffering' => false,
            'completed' => false,
            'end_reached' => false,
            'abandoned' => false,
            'last_heartbeat_at' => $boundary->copy()->subSeconds(15),
            'first_started_at' => $boundary->copy()->subMinute(),
            'created_at' => $boundary->copy()->subMinute(),
            'updated_at' => $boundary->copy()->subSeconds(15),
        ]);

        app(AnalyticsIngestionService::class)->ingestBatch($owner, [[
            'event_id' => (string) Str::uuid(),
            'event_category' => 'playback',
            'event_type' => 'playback_heartbeat',
            'occurred_at' => $boundary->copy()->addSeconds(15)->toIso8601String(),
            'playback_session_id' => $sessionId,
            'content_type' => 'movie',
            'content_id' => $movieUuid,
            'position_seconds' => 30,
            'watched_seconds' => 15,
            'sequence_number' => 2,
        ]]);

        $dhakaBoundaryDate = $boundary->copy()->setTimezone('Asia/Dhaka')->toDateString();
        app(AnalyticsRollupService::class)->runBackfill(
            $dhakaBoundaryDate,
            $dhakaBoundaryDate,
            100
        );

        $session = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertSame(30, (int) $session->unique_coverage_seconds);
        $this->assertSame(30, (int) $session->last_position_seconds);
        $this->assertSame(2, (int) $session->last_sequence);
        $this->assertSame(
            $boundary->copy()->subMinute()->toDateTimeString(),
            \Illuminate\Support\Carbon::parse((string) $session->first_started_at, 'UTC')->toDateTimeString()
        );
    }

    public function test_backfill_replays_full_session_history_without_rebuilding_other_dates(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'Cross Date Session',
            'type' => 'movie',
            'duration' => '00:10:00',
            'status' => 1,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $boundary = now('UTC')->copy()->setTimezone('Asia/Dhaka')->startOfDay()->utc();
        $sessionId = (string) Str::uuid();
        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $owner->getKey(),
            'content_type' => 'movie',
            'content_id' => $movieUuid,
            'expires_at' => now('UTC')->addHour(),
            'created_at' => $boundary->copy()->subMinute(),
            'updated_at' => now('UTC'),
        ]);

        app(AnalyticsIngestionService::class)->ingestBatch($owner, [
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_started',
                'occurred_at' => $boundary->copy()->subSeconds(45)->toIso8601String(),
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
                'occurred_at' => $boundary->copy()->subSeconds(15)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 15,
                'watched_seconds' => 15,
                'sequence_number' => 2,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $boundary->copy()->addSeconds(15)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 30,
                'watched_seconds' => 15,
                'sequence_number' => 3,
            ],
        ]);

        $day = $boundary->copy()->setTimezone('Asia/Dhaka')->toDateString();
        $previousDay = $boundary->copy()->subDay()->setTimezone('Asia/Dhaka')->toDateString();
        $result = app(AnalyticsRollupService::class)->runBackfill($day, $day, 100);

        $this->assertSame(3, $result['events_processed']);
        $session = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertSame(30, (int) $session->unique_coverage_seconds);
        $this->assertSame(30, (int) $session->last_position_seconds);
        $previousDayMetrics = DB::table('analytics_content_daily')->where('metric_date', $previousDay)->where('content_id', $movieUuid)->first();
        $this->assertSame(1, (int) $previousDayMetrics->playback_starts);
        $this->assertSame(15, (int) $previousDayMetrics->total_watch_seconds);
        $this->assertSame(15, (int) DB::table('analytics_content_daily')->where('metric_date', $day)->where('content_id', $movieUuid)->value('total_watch_seconds'));

        // Events replayed during the backfill must not be picked up a second time.
        $incremental = app(AnalyticsRollupService::class)->runIncremental(100);
        $this->assertSame(0, $incremental['events_processed']);
        $sessionAfterIncremental = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertSame(30, (int) $sessionAfterIncremental->unique_coverage_seconds);
        $this->assertSame(1, (int) $previousDayMetrics->playback_starts);
        $this->assertSame(15, (int) $previousDayMetrics->total_watch_seconds);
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

    public function test_duplicate_sequence_rejected_and_pause_buffer_and_canonical_metric_widget(): void
    {
        $owner = User::factory()->create();
        $movieUuid = (string) Str::uuid();
        DB::table('entertainments')->insert([
            'id' => $movieUuid,
            'name' => 'Seq & Pause Movie',
            'type' => 'movie',
            'duration' => '00:20:00',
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
                'occurred_at' => $now->copy()->subSeconds(90)->toIso8601String(),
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
                'occurred_at' => $now->copy()->subSeconds(70)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 20,
                'watched_seconds' => 20,
                'sequence_number' => 2,
            ],
            // Duplicate sequence 2 with different position and timestamp must NOT add watch time
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $now->copy()->subSeconds(65)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 40,
                'watched_seconds' => 20,
                'sequence_number' => 2,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_paused',
                'occurred_at' => $now->copy()->subSeconds(60)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 20,
                'sequence_number' => 3,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_resumed',
                'occurred_at' => $now->copy()->subSeconds(40)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 20,
                'sequence_number' => 4,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_buffering_started',
                'occurred_at' => $now->copy()->subSeconds(35)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 20,
                'sequence_number' => 5,
            ],
            [
                'event_id' => (string) Str::uuid(),
                'event_category' => 'playback',
                'event_type' => 'playback_buffering_ended',
                'occurred_at' => $now->copy()->subSeconds(30)->toIso8601String(),
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $movieUuid,
                'position_seconds' => 20,
                'sequence_number' => 6,
            ],
        ]);

        /** @var AnalyticsRollupService $rollup */
        $rollup = app(AnalyticsRollupService::class);
        $rollup->runIncremental(500);

        $sessionRow = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertNotNull($sessionRow);
        $this->assertSame(20, (int) $sessionRow->unique_coverage_seconds);
        $this->assertSame(20, (int) $sessionRow->paused_seconds);
        $this->assertSame(5, (int) $sessionRow->buffering_seconds);

        /** @var EnterpriseAnalyticsHubService $hub */
        $hub = app(EnterpriseAnalyticsHubService::class);
        $unauth = $hub->resolveCanonicalMetricWidget(
            $owner,
            'net_collected_revenue',
            now('Asia/Dhaka')->subDays(7)->toDateString(),
            now('Asia/Dhaka')->toDateString()
        );
        $this->assertSame('unauthorized', $unauth['status']);
        $this->assertNull($unauth['value']);
    }
}
