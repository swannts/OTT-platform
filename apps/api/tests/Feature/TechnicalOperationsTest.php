<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class TechnicalOperationsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_health_endpoint_reports_real_dependencies_and_requires_permission(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('technical_operations_admin');
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('unavailable'));
        config(['services.go_worker_health_url' => 'http://worker:8081/health']);
        Http::fake([
            'http://worker:8081/health' => Http::response(['status' => 'ok', 'checks' => ['rabbitmq' => 'ok']], 200),
            '*rabbitmq:15672*' => Http::response([['name' => 'ott.dead-letter', 'messages' => 2, 'messages_ready' => 2, 'messages_unacknowledged' => 0, 'consumers' => 0]], 200),
        ]);

        $this->actingAs($operator, 'sanctum')->getJson('/api/admin/operations/health')
            ->assertOk()->assertJsonPath('data.services.application.status', 'ok')
            ->assertJsonPath('data.services.go_worker.status', 'ok')
            ->assertJsonPath('data.rabbitmq_queues.0.name', 'ott.dead-letter')
            ->assertJsonStructure(['data' => ['checked_at', 'services' => ['database', 'redis', 'rabbitmq', 'rabbitmq_management', 'go_worker'], 'queue']]);

        $operator->removeRole('technical_operations_admin');
        $operator->assignRole('customer_support');
        $this->getJson('/api/admin/operations/health')->assertForbidden();
    }

    public function test_health_endpoint_treats_unconfigured_go_worker_as_optional(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('technical_operations_admin');
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('unavailable'));
        config(['services.go_worker_health_url' => '']);
        Http::fake();

        $this->actingAs($operator, 'sanctum')->getJson('/api/admin/operations/health')
            ->assertOk()
            ->assertJsonPath('data.services.go_worker.status', 'not_configured');
    }

    public function test_playback_diagnostics_are_filterable_paginated_and_do_not_expose_viewer_identifiers(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('technical_operations_admin');
        $viewer = User::factory()->create();
        $session = (string) Str::uuid();
        $successfulSession = (string) Str::uuid();
        $ambiguousSession = (string) Str::uuid();
        \Illuminate\Support\Facades\DB::table('playback_diagnostic_events')->insert([
            ['user_id' => $viewer->id, 'device_id' => 987654, 'session_id' => $session, 'event_code' => 'playback.startup_failed', 'content_type' => 'movie', 'content_id' => 'movie-uuid', 'occurred_at' => now()->subHours(2), 'duration_ms' => null, 'quality' => null, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $viewer->id, 'device_id' => 987654, 'session_id' => $session, 'event_code' => 'playback.started', 'content_type' => 'movie', 'content_id' => 'movie-uuid', 'occurred_at' => now()->subDays(10), 'duration_ms' => 1500, 'quality' => '720p', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $viewer->id, 'device_id' => 987654, 'session_id' => $successfulSession, 'event_code' => 'playback.started', 'content_type' => 'movie', 'content_id' => 'movie-uuid', 'occurred_at' => now()->subHour(), 'duration_ms' => 900, 'quality' => '1080p', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $viewer->id, 'device_id' => 987654, 'session_id' => $ambiguousSession, 'event_code' => 'playback.startup_failed', 'content_type' => 'movie', 'content_id' => 'movie-uuid', 'occurred_at' => now()->subMinutes(3), 'duration_ms' => null, 'quality' => null, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $viewer->id, 'device_id' => 987654, 'session_id' => $ambiguousSession, 'event_code' => 'playback.started', 'content_type' => 'movie', 'content_id' => 'movie-uuid', 'occurred_at' => now()->subMinutes(2), 'duration_ms' => 1100, 'quality' => '720p', 'created_at' => now(), 'updated_at' => now()],
        ]);
        \Illuminate\Support\Facades\DB::table('playback_sessions')->insert([
            'session_id' => $successfulSession, 'user_id' => $viewer->id, 'device_token_id' => 987654, 'profile_id' => 123,
            'content_id' => 'movie-uuid', 'content_type' => 'movie', 'last_heartbeat_at' => now(),
            'expires_at' => now()->addMinute(), 'ended_at' => null, 'created_at' => now()->subMinutes(20), 'updated_at' => now(),
        ]);

        $this->actingAs($operator, 'sanctum')->getJson('/api/admin/operations/playback?hours=24&event_code=playback.startup_failed&per_page=1')
            ->assertOk()->assertJsonPath('data.window_hours', 24)->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.records.0.event_code', 'playback.startup_failed')
            ->assertJsonPath('data.summary.active_sessions', 1)
            ->assertJsonPath('data.summary.active_accounts', 1)
            ->assertJsonPath('data.summary.startup_success_rate_percent', 50)
            ->assertJsonPath('data.summary.startup_ambiguous_sessions_excluded', 1)
            ->assertJsonPath('data.summary.average_startup_ms', 1000)
            ->assertJsonPath('data.viewer_trend.6.sessions', 1)
            ->assertJsonPath('data.viewer_trend.6.accounts', 1)
            ->assertJsonPath('data.records.0.content_id', 'movie-uuid')
            ->assertJsonMissing(['user_id' => $viewer->id])->assertJsonMissing(['device_id' => 987654])
            ->assertJsonMissing(['session_id' => $session]);
        $this->getJson('/api/admin/operations/playback?hours=72&event_code=playback.started')
            ->assertOk()->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/admin/operations/playback?hours=48')->assertUnprocessable();

        $operator->removeRole('technical_operations_admin');
        $operator->assignRole('customer_support');
        $this->getJson('/api/admin/operations/playback')->assertForbidden();
    }

    public function test_incident_lifecycle_is_permission_checked_and_audited(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('technical_operations_admin');
        $incidentManager = User::factory()->create();
        $incidentManager->assignRole('technical_operations_admin');
        $incident = $this->actingAs($operator, 'sanctum')->postJson('/api/admin/operations/incidents', [
            'title' => 'Queue processing delay', 'summary' => 'The worker backlog is above the normal range.',
            'severity' => 'high', 'affected_services' => ['rabbitmq', 'go_worker'],
        ])->assertCreated()->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.affected_services.0', 'rabbitmq')->json('data');
        $this->assertSame(1, $incidentManager->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count());
        $this->actingAs($incidentManager, 'sanctum')->getJson('/api/admin/notifications')
            ->assertOk()->assertJsonFragment(['action_url' => '/dashboard/operations']);
        $this->actingAs($operator, 'sanctum');

        $customer = User::factory()->create();
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['assigned_to' => $customer->id])->assertStatus(422);
        $contentEditor = User::factory()->create();
        $contentEditor->assignRole('content_editor');
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['assigned_to' => $contentEditor->id])->assertStatus(422);
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['assigned_to' => $incidentManager->id])->assertOk();
        $this->assertSame(2, $incidentManager->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count());
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['status' => 'acknowledged'])
            ->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->assertSame(3, $incidentManager->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count());
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['status' => 'acknowledged'])->assertOk();
        $this->assertSame(3, $incidentManager->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count());
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['status' => 'resolved'])
            ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.resolved_by', $operator->id);
        $this->assertSame(4, $incidentManager->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count());
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['status' => 'acknowledged'])->assertStatus(409);
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['status' => 'open'])
            ->assertOk()->assertJsonPath('data.status', 'open');
        $this->assertSame(5, $incidentManager->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count());
        $this->getJson('/api/admin/operations/incidents?status=resolved')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/operations/incidents?status=open')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/operations/incidents?severity=high&service=go_worker')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $incident['id'])
            ->assertJsonPath('data.0.affected_services.1', 'go_worker');
        $this->getJson('/api/admin/operations/incidents?service=cdn')->assertOk()->assertJsonCount(0, 'data');

        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'operations.incident.created', 'resource_id' => (string) $incident['id']]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'operations.incident.updated', 'resource_id' => (string) $incident['id']]);
    }

    public function test_failed_job_listing_is_sanitized_and_retry_is_allowlisted(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('technical_operations_admin');
        $uuid = (string) Str::uuid();
        $this->actingAs($operator, 'sanctum');
        \Illuminate\Support\Facades\DB::table('failed_jobs')->insert([
            'uuid' => $uuid, 'connection' => 'database', 'queue' => 'notifications',
            'payload' => json_encode(['data' => ['commandName' => \App\Jobs\DispatchMarketingCampaign::class]]),
            'exception' => 'private exception trace', 'failed_at' => now(),
        ]);
        $this->getJson('/api/admin/operations/jobs')->assertOk()
            ->assertJsonPath('data.0.retry_allowed', true)->assertJsonMissing(['private exception trace']);
        $this->postJson('/api/admin/operations/jobs/'.$uuid.'/retry')->assertOk()->assertJsonPath('data.status', 'queued');
        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
        $this->assertDatabaseHas('jobs', ['queue' => 'notifications']);

        $unsupported = (string) Str::uuid();
        \Illuminate\Support\Facades\DB::table('failed_jobs')->insert([
            'uuid' => $unsupported, 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['data' => ['commandName' => 'App\\Jobs\\ImportUsersJob']]),
            'exception' => 'private exception trace', 'failed_at' => now(),
        ]);
        $this->getJson('/api/admin/operations/jobs')->assertJsonPath('data.0.retry_allowed', false);
        $this->postJson('/api/admin/operations/jobs/'.$unsupported.'/retry')->assertStatus(409);
    }
}
