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
        $this->assertStringStartsWith('anon_v2.', $token);

        // Renewing preserves underlying HMAC viewer identity without inflating unique counts
        $renewed = $this->postJson('/api/v3/analytics/anonymous-identity', [
            'current_viewer_key' => $token,
        ])->assertStatus(201);
        $this->assertTrue((bool) $renewed->json('data.renewed'));
        $renewedToken = (string) $renewed->json('data.viewer_key');

        $eventId = (string) Str::uuid7();
        $eventId2 = (string) Str::uuid7();
        $this->postJson('/api/v3/analytics/events/batch', [
            'events' => [
                [
                    'event_id' => $eventId,
                    'schema_version' => '1.0',
                    'event_category' => 'search',
                    'event_type' => 'search_performed',
                    'occurred_at' => now('UTC')->toIso8601String(),
                    'app_id' => 'web',
                    'viewer_key' => $token,
                    'search_query' => 'noor@example.com documentary',
                    'search_results_count' => 3,
                ],
                [
                    'event_id' => $eventId2,
                    'schema_version' => '1.0',
                    'event_category' => 'search',
                    'event_type' => 'search_performed',
                    'occurred_at' => now('UTC')->toIso8601String(),
                    'app_id' => 'web',
                    'viewer_key' => $renewedToken,
                    'search_query' => 'noor documentary',
                    'search_results_count' => 3,
                ],
            ],
        ])->assertStatus(202)->assertJsonPath('data.accepted', 2);

        $stored1 = (string) DB::table('analytics_events')->where('event_id', $eventId)->value('viewer_key');
        $stored2 = (string) DB::table('analytics_events')->where('event_id', $eventId2)->value('viewer_key');
        $this->assertStringStartsWith('anon:', $stored1);
        $this->assertSame($stored1, $stored2);
        $this->assertSame('[redacted] documentary', DB::table('analytics_events')->where('event_id', $eventId)->value('search_query'));

        // Unsigned legacy key & expired/tampered tokens must be rejected
        $parts = explode('.', $token);
        $expiredSig = substr(hash_hmac('sha256', "anon_v2|{$parts[1]}|".(time() - 10), (string) (config('app.analytics_hmac_secret') ?: config('app.key'))), 0, 24);
        $expiredToken = "anon_v2.{$parts[1]}.".(time() - 10).".{$expiredSig}";
        $tampered = substr($token, 0, -4).'ffff';

        $this->postJson('/api/v3/analytics/events/batch', [
            'events' => [
                [
                    'event_id' => (string) Str::uuid7(),
                    'schema_version' => '1.0',
                    'event_category' => 'search',
                    'event_type' => 'search_performed',
                    'occurred_at' => now('UTC')->toIso8601String(),
                    'app_id' => 'web',
                    'viewer_key' => $tampered,
                    'search_query' => 'tampered',
                    'search_results_count' => 0,
                ],
                [
                    'event_id' => (string) Str::uuid7(),
                    'schema_version' => '1.0',
                    'event_category' => 'search',
                    'event_type' => 'search_performed',
                    'occurred_at' => now('UTC')->toIso8601String(),
                    'app_id' => 'web',
                    'viewer_key' => $expiredToken,
                    'search_query' => 'expired',
                    'search_results_count' => 0,
                ],
                [
                    'event_id' => (string) Str::uuid7(),
                    'schema_version' => '1.0',
                    'event_category' => 'search',
                    'event_type' => 'search_performed',
                    'occurred_at' => now('UTC')->toIso8601String(),
                    'app_id' => 'web',
                    'viewer_key' => 'unsigned-client-generated-id-12345',
                    'search_query' => 'unsigned',
                    'search_results_count' => 0,
                ],
            ],
        ])->assertStatus(202)
            ->assertJsonPath('data.accepted', 0)
            ->assertJsonPath('data.rejected', 3);
    }

    public function test_domain_summary_and_entity_endpoints_enforce_strict_permissions(): void
    {
        $viewer = User::factory()->create();
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/admin/analytics/hub/domain-summary?domain=finance&from=2026-12-01&to=2026-12-09')
            ->assertStatus(403);
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/admin/analytics/hub/entity?entity_type=customer&entity_id='.$viewer->id)
            ->assertStatus(403);

        // Customer account viewing does not authorize customer financial history
        $supportAgent = User::factory()->create();
        $supportAgent->givePermissionTo(['admin.access', 'admin.users.view', 'support.playback.view']);
        $custRes = $this->actingAs($supportAgent, 'sanctum')
            ->getJson('/api/admin/analytics/hub/entity?entity_type=customer&entity_id='.$viewer->id)
            ->assertOk();
        $this->assertFalse((bool) $custRes->json('data.financial_access_authorized'));
        $this->assertSame('restricted', $custRes->json('data.kpis.0.status'));

        // Marketing permissions cannot access advertising domain or advertising_campaign entity
        $marketing = User::factory()->create();
        $marketing->givePermissionTo(['admin.access', 'marketing.campaigns.manage']);
        $this->actingAs($marketing, 'sanctum')
            ->getJson('/api/admin/analytics/hub/domain-summary?domain=advertising&from=2026-12-01&to=2026-12-09')
            ->assertStatus(403);
        $this->actingAs($marketing, 'sanctum')
            ->getJson('/api/admin/analytics/hub/entity?entity_type=advertising_campaign&entity_id=non-existent')
            ->assertStatus(403);

        // Marketing campaign entity analytics works with marketing.campaigns.manage
        $mktCampId = DB::table('marketing_campaigns')->insertGetId([
            'name' => 'Ramadan Launch',
            'kind' => 'campaign',
            'channel' => 'email',
            'status' => 'active',
            'body' => 'Synthetic body',
            'created_by' => $marketing->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $mktRes = $this->actingAs($marketing, 'sanctum')
            ->getJson("/api/admin/analytics/hub/entity?entity_type=marketing_campaign&entity_id={$mktCampId}")
            ->assertOk();
        $this->assertSame('marketing_campaign', $mktRes->json('data.entity_type'));
        $this->assertSame('Ramadan Launch', $mktRes->json('data.title'));

        // Content approval sees content approvals only, not pending refunds/expenses; content.view cannot access acquisition
        $contentApprover = User::factory()->create();
        $contentApprover->givePermissionTo(['admin.access', 'content.view', 'content.approve']);
        $this->actingAs($contentApprover, 'sanctum')
            ->getJson('/api/admin/analytics/hub/domain-summary?domain=acquisition&from=2026-12-01&to=2026-12-09')
            ->assertStatus(403);
        $approvalsRes = $this->actingAs($contentApprover, 'sanctum')
            ->getJson('/api/admin/analytics/hub/domain-summary?domain=approvals&from=2026-12-01&to=2026-12-09')
            ->assertOk();
        $labels = collect($approvalsRes->json('data.kpis'))->pluck('label')->all();
        $this->assertNotContains('Pending Refunds', $labels);
        $this->assertNotContains('Pending Expense Claims', $labels);

        // Partner directory viewing cannot expose partner royalty financial figures
        $partnerViewer = User::factory()->create();
        $partnerViewer->givePermissionTo(['admin.access', 'partners.directory.view']);
        $partnerId = (string) Str::uuid7();
        DB::table('commercial_partners')->insert([
            'id' => $partnerId,
            'legal_name' => 'Dhaka Studio Ltd',
            'display_name' => 'Dhaka Studio',
            'partner_type' => 'licensor',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $partnerRes = $this->actingAs($partnerViewer, 'sanctum')
            ->getJson("/api/admin/analytics/hub/entity?entity_type=partner&entity_id={$partnerId}")
            ->assertOk();
        $this->assertTrue((bool) $partnerRes->json('data.financial_access_restricted'));

        $manager = User::factory()->create();
        $manager->assignRole('analytics_manager');
        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/analytics/hub/domain-summary?domain=catalog&from=2026-12-01&to=2026-12-09')
            ->assertOk()
            ->assertJsonStructure(['data' => ['domain', 'kpis', 'charts']]);
    }

    public function test_streaming_success_uses_matched_sessions_and_staged_backfill_marks_published(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 18:00:00', 'UTC'));
        $manager = User::factory()->create();
        $manager->assignRole('analytics_manager');

        $u = User::factory()->create();
        $sOk = (string) Str::uuid7();
        $sMidErr = (string) Str::uuid7();
        $sFail = (string) Str::uuid7();

        foreach ([$sOk, $sMidErr, $sFail] as $sid) {
            DB::table('playback_sessions')->insert([
                'session_id' => $sid,
                'user_id' => $u->id,
                'content_type' => 'movie',
                'content_id' => '9901',
                'last_heartbeat_at' => now(),
                'expires_at' => now()->addHour(),
                'created_at' => now()->subMinutes(10),
                'updated_at' => now(),
            ]);
        }

        $t = Carbon::parse('2026-12-09 17:52:00', 'UTC');
        $baseRow = [
            'schema_version' => '1.0',
            'event_category' => 'playback',
            'app_id' => 'web',
            'viewer_key' => "user:{$u->id}",
            'user_id' => $u->id,
            'content_type' => 'movie',
            'content_id' => '9901',
            'device_class' => 'desktop_web',
            'buffer_ms' => null,
            'received_at' => $t,
            'created_at' => $t,
        ];
        DB::table('analytics_events')->insert([
            $baseRow + ['id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'event_type' => 'playback_requested', 'occurred_at' => $t, 'playback_session_id' => $sOk],
            array_merge($baseRow, ['id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'event_type' => 'playback_started', 'occurred_at' => $t->copy()->addSecond(), 'playback_session_id' => $sOk, 'buffer_ms' => 300]),
            array_merge($baseRow, ['id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'event_type' => 'playback_started', 'occurred_at' => $t->copy()->addSeconds(5), 'playback_session_id' => $sMidErr, 'buffer_ms' => 700]),
            $baseRow + ['id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'event_type' => 'playback_error', 'occurred_at' => $t->copy()->addSeconds(20), 'playback_session_id' => $sMidErr],
            $baseRow + ['id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'event_type' => 'playback_error', 'occurred_at' => $t->copy()->addSeconds(25), 'playback_session_id' => $sMidErr],
            $baseRow + ['id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'event_type' => 'playback_requested', 'occurred_at' => $t->copy()->addSeconds(30), 'playback_session_id' => $sFail],
            $baseRow + ['id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'event_type' => 'playback_error', 'occurred_at' => $t->copy()->addSeconds(32), 'playback_session_id' => $sFail],
        ]);

        // Run staged historical backfill for 2026-12-09
        $backfill = app(AnalyticsRollupService::class)->runBackfill('2026-12-09', '2026-12-10');
        $this->assertSame('completed', $backfill['status']);
        $runRow = DB::table('analytics_aggregation_runs')->where('id', $backfill['run_id'])->first();
        $this->assertSame('published', $runRow->stage_status);
        $this->assertSame(1, (int) $runRow->is_authoritative);

        $streamRes = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/analytics/hub/streaming?hours=24')
            ->assertOk();

        // 2 started out of 3 attempted sessions = 66.67%, 1 mid-stream fail out of 2 started = 50%
        $this->assertEquals(66.67, (float) $streamRes->json('data.summary.playback_success_rate_pct'));
        $this->assertEquals(50.0, (float) $streamRes->json('data.summary.mid_stream_failure_rate_pct'));
        $this->assertSame(1, (int) $streamRes->json('data.summary.startup_failed_sessions'));
        $this->assertSame(1, (int) $streamRes->json('data.summary.mid_stream_failed_sessions'));

        // Small cohort suppression check across devices (< 5 viewers must be masked)
        $audRes = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/analytics/hub/audience?from=2026-12-09&to=2026-12-10')
            ->assertOk();
        $devices = collect($audRes->json('data.devices'));
        $desktop = $devices->firstWhere('device_class', 'desktop_web');
        $this->assertNotNull($desktop);
        $this->assertTrue((bool) $desktop['suppressed']);
        $this->assertNull($desktop['viewers']);
    }
}
