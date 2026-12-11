<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Analytics\AnalyticsIngestionService;
use App\Services\Analytics\AnalyticsRollupService;
use Carbon\Carbon;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Subscriptions\Models\Plan;
use Modules\Subscriptions\Models\Subscription;
use Tests\TestCase;

final class AnalyticsFinalIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_content_intelligence_exposes_total_watch_seconds_and_watch_seconds_parity(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        $manager = User::factory()->create();
        $manager->assignRole('analytics_manager');

        $movieId = 'test-movie-' . Str::uuid7();
        DB::table('entertainments')->insert([
            'id' => $movieId,
            'name' => 'Parity Check Movie',
            'type' => 'movie',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('analytics_content_daily')->insert([
            'id' => (string) Str::uuid7(),
            'metric_date' => '2026-12-09',
            'content_type' => 'movie',
            'content_id' => $movieId,
            'impressions' => 100,
            'detail_visits' => 40,
            'playback_requests' => 30,
            'playback_starts' => 25,
            'qualified_views' => 20,
            'completions' => 8,
            'total_watch_seconds' => 7200,
            'unique_viewers' => 15,
            'playback_errors' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/analytics/hub/content?from=2026-12-08&to=2026-12-10')
            ->assertOk();

        $daily = $res->json('data.daily_trend');
        $this->assertNotEmpty($daily);
        $this->assertSame(7200, (int) $daily[0]['total_watch_seconds']);
        $this->assertSame(7200, (int) $daily[0]['watch_seconds']);
    }

    public function test_streaming_intelligence_calculates_interval_overlap_concurrency_separately_from_starts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 20:00:00', 'Asia/Dhaka')->utc());
        $manager = User::factory()->create();
        $manager->assignRole('analytics_manager');

        $user = User::factory()->create();
        // 3 sessions all overlapping at 2026-12-09 10:25 UTC (16:25 Asia/Dhaka), plus 1 separate at 11:15 UTC (all <= 14:00 UTC = 20:00 Dhaka)
        $intervals = [
            ['2026-12-09 10:00:00', '2026-12-09 10:40:00'],
            ['2026-12-09 10:10:00', '2026-12-09 10:50:00'],
            ['2026-12-09 10:20:00', '2026-12-09 10:35:00'],
            ['2026-12-09 11:10:00', '2026-12-09 11:30:00'],
        ];
        foreach ($intervals as $idx => [$start, $end]) {
            DB::table('playback_sessions')->insert([
                'session_id' => (string) Str::uuid7(),
                'user_id' => $user->id,
                'content_type' => 'movie',
                'content_id' => '99900' . $idx,
                'last_heartbeat_at' => $end,
                'expires_at' => Carbon::parse($end)->addHour(),
                'ended_at' => $end,
                'created_at' => $start,
                'updated_at' => $end,
            ]);
        }

        $res = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/analytics/hub/streaming?from=2026-12-09&to=2026-12-09&hours=24')
            ->assertOk();

        $res->assertJsonStructure([
            'data' => [
                'hourly_overlap_concurrency',
                'hourly_session_starts',
                'summary' => ['historical_peak_concurrency', 'historical_avg_concurrency', 'total_concurrent_viewers'],
            ],
        ]);
        $this->assertGreaterThanOrEqual(3, (int) $res->json('data.summary.historical_peak_concurrency'));
    }

    public function test_subscriber_cohorts_return_month_by_month_retention_matrix(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        $manager = User::factory()->create();
        $manager->assignRole('analytics_manager');

        $customer = User::factory()->create();
        $plan = Plan::query()->create([
            'name' => 'Cohort Matrix Plan',
            'identifier' => 'cohort-matrix-' . Str::random(6),
            'price' => 399,
            'duration' => 'month',
            'duration_value' => 2,
            'status' => 1,
        ]);
        $subStart = Carbon::parse('2026-10-05 08:00:00', 'Asia/Dhaka')->utc();
        $subEnd = Carbon::parse('2026-12-20 08:00:00', 'Asia/Dhaka')->utc();

        $sub = Subscription::query()->create([
            'user_id' => $customer->id,
            'plan_id' => $plan->id,
            'name' => $plan->name,
            'identifier' => 'cohort-sub-' . Str::random(6),
            'status' => 'active',
            'is_trial' => 0,
            'is_manual' => 0,
            'start_date' => $subStart,
            'end_date' => $subEnd,
            'amount' => 399,
            'total_amount' => 399,
            'level' => 1,
        ]);
        DB::table('verified_payments')->insert([
            'gateway' => 'sslcommerz',
            'provider_reference' => 'COHORT-VP-' . Str::random(8),
            'user_id' => $customer->id,
            'purchase_type' => 'subscription',
            'purchase_id' => $plan->id,
            'amount_minor' => 39900,
            'currency' => 'BDT',
            'fulfillment_type' => 'subscription',
            'fulfillment_id' => $sub->id,
            'fulfilled_at' => $subStart,
            'created_at' => $subStart,
            'updated_at' => $subStart,
        ]);

        $res = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/analytics/hub/subscribers?from=2026-10-01&to=2026-12-09')
            ->assertOk();

        $matrix = $res->json('data.cohort_retention_matrix');
        $this->assertIsArray($matrix);
        $this->assertNotEmpty($matrix);
        $this->assertArrayHasKey('months', $matrix[0]);
    }

    public function test_rollup_applies_playback_speed_and_rejects_duplicate_sequence_numbers(): void
    {
        $user = User::factory()->create();
        $sessionId = (string) Str::uuid7();
        $contentId = 'speed-movie-' . Str::uuid7();

        DB::table('entertainments')->insert([
            'id' => $contentId,
            'name' => 'Speed Rollup Feature',
            'type' => 'movie',
            'duration' => '00:10:00',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('playback_sessions')->insert([
            'session_id' => $sessionId,
            'user_id' => $user->id,
            'content_type' => 'movie',
            'content_id' => $contentId,
            'last_heartbeat_at' => now(),
            'expires_at' => now()->addHour(),
            'created_at' => now()->subMinutes(5),
            'updated_at' => now(),
        ]);

        $t0 = Carbon::parse('2026-12-09 10:00:00', 'UTC');
        $events = [
            [
                'id' => (string) Str::uuid7(),
                'event_id' => (string) Str::uuid7(),
                'schema_version' => '1.0',
                'event_category' => 'playback',
                'event_type' => 'playback_started',
                'occurred_at' => $t0->toDateTimeString(),
                'received_at' => $t0->copy()->addSecond()->toDateTimeString(),
                'app_id' => 'web',
                'viewer_key' => "user:{$user->id}",
                'user_id' => $user->id,
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $contentId,
                'media_version' => 'v1',
                'device_class' => 'desktop_web',
                'country_code' => 'BD',
                'position_seconds' => 0,
                'watched_seconds' => null,
                'sequence_number' => 1,
                'metadata' => json_encode(['playback_speed' => 1.5]),
                'created_at' => $t0->toDateTimeString(),
            ],
            [
                'id' => (string) Str::uuid7(),
                'event_id' => (string) Str::uuid7(),
                'schema_version' => '1.0',
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $t0->copy()->addSeconds(30)->toDateTimeString(),
                'received_at' => $t0->copy()->addSeconds(31)->toDateTimeString(),
                'app_id' => 'web',
                'viewer_key' => "user:{$user->id}",
                'user_id' => $user->id,
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $contentId,
                'media_version' => 'v1',
                'device_class' => 'desktop_web',
                'country_code' => 'BD',
                'position_seconds' => 45,
                'watched_seconds' => 30,
                'sequence_number' => 2,
                'metadata' => json_encode(['playback_speed' => 1.5]),
                'created_at' => $t0->copy()->addSeconds(30)->toDateTimeString(),
            ],
            // Duplicate sequence number 2 with inflated position/timestamp must be ignored
            [
                'id' => (string) Str::uuid7(),
                'event_id' => (string) Str::uuid7(),
                'schema_version' => '1.0',
                'event_category' => 'playback',
                'event_type' => 'playback_heartbeat',
                'occurred_at' => $t0->copy()->addSeconds(60)->toDateTimeString(),
                'received_at' => $t0->copy()->addSeconds(61)->toDateTimeString(),
                'app_id' => 'web',
                'viewer_key' => "user:{$user->id}",
                'user_id' => $user->id,
                'playback_session_id' => $sessionId,
                'content_type' => 'movie',
                'content_id' => $contentId,
                'media_version' => 'v1',
                'device_class' => 'desktop_web',
                'country_code' => 'BD',
                'position_seconds' => 999,
                'watched_seconds' => 30,
                'sequence_number' => 2,
                'metadata' => json_encode(['playback_speed' => 1.5]),
                'created_at' => $t0->copy()->addSeconds(60)->toDateTimeString(),
            ],
        ];
        DB::table('analytics_events')->insert($events);

        app(AnalyticsRollupService::class)->runIncremental(500);

        $rollup = DB::table('analytics_session_rollups')->where('playback_session_id', $sessionId)->first();
        $this->assertNotNull($rollup);
        $this->assertSame(30, (int) $rollup->accumulated_watched_seconds);
        $this->assertSame(45, (int) $rollup->unique_coverage_seconds);
    }

    public function test_anonymous_identity_endpoint_issues_signed_token(): void
    {
        $res = $this->postJson('/api/v3/analytics/anonymous-identity')->assertStatus(201);
        $token = (string) $res->json('data.viewer_key');
        $this->assertStringStartsWith('anon_v1.', $token);

        $eventId = (string) Str::uuid7();
        $this->postJson('/api/v3/analytics/events/batch', [
            'events' => [[
                'event_id' => $eventId,
                'schema_version' => '1.0',
                'event_category' => 'search',
                'event_type' => 'search_performed',
                'occurred_at' => now('UTC')->toIso8601String(),
                'app_id' => 'web',
                'viewer_key' => $token,
                'search_query' => 'noor documentary',
                'search_results_count' => 3,
            ]],
        ])->assertStatus(202);

        $storedViewer = DB::table('analytics_events')->where('event_id', $eventId)->value('viewer_key');
        $this->assertNotNull($storedViewer);
        $this->assertStringStartsWith('anon:', (string) $storedViewer);

        // Tampered anon_v1 token signature must be rejected
        $tampered = substr($token, 0, -4) . 'ffff';
        $tamperedEventId = (string) Str::uuid7();
        $this->postJson('/api/v3/analytics/events/batch', [
            'events' => [[
                'event_id' => $tamperedEventId,
                'schema_version' => '1.0',
                'event_category' => 'search',
                'event_type' => 'search_performed',
                'occurred_at' => now('UTC')->toIso8601String(),
                'app_id' => 'web',
                'viewer_key' => $tampered,
                'search_query' => 'tampered',
                'search_results_count' => 0,
            ]],
        ])->assertStatus(202)
            ->assertJsonPath('data.rejected', 1);
        $this->assertNull(DB::table('analytics_events')->where('event_id', $tamperedEventId)->value('viewer_key'));
    }

    public function test_domain_summary_and_entity_endpoints_enforce_permissions(): void
    {
        $viewer = User::factory()->create();
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/admin/analytics/hub/domain-summary?domain=finance&from=2026-12-01&to=2026-12-09')
            ->assertStatus(403);
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/admin/analytics/hub/entity?entity_type=customer&entity_id=' . $viewer->id)
            ->assertStatus(403);

        $manager = User::factory()->create();
        $manager->assignRole('analytics_manager');
        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/analytics/hub/domain-summary?domain=catalog&from=2026-12-01&to=2026-12-09')
            ->assertOk()
            ->assertJsonStructure(['data' => ['domain', 'kpis', 'charts']]);
    }
}
