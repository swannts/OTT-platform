<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Admin\AdminAutomationService;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAutomationWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_sla_automation_is_audited_staff_only_and_idempotent(): void
    {
        Carbon::setTestNow('2026-12-08 18:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');
            $assignee = User::factory()->create();
            $assignee->assignRole('customer_support');
            $customer = User::factory()->create();

            $ruleId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/automation/rules', [
                'name' => 'Alert on missed first response',
                'breach_kind' => 'first_response',
                'reason' => 'Notify assigned support staff after the response target is missed.',
            ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

            $this->patchJson('/api/admin/automation/rules/'.$ruleId.'/status', [
                'status' => 'active', 'reason' => 'Enable the approved support SLA alert rule.',
            ])->assertOk()->assertJsonPath('data.version', 2);

            $ticketId = (string) Str::uuid7();
            \Illuminate\Support\Facades\DB::table('support_tickets')->insert([
                'public_id' => $ticketId, 'customer_id' => $customer->id, 'created_by' => $customer->id,
                'assigned_to' => $assignee->id, 'subject' => 'Playback assistance', 'description' => 'Unable to start playback.',
                'category' => 'playback', 'priority' => 'high', 'status' => 'open',
                'sla_first_response_minutes' => 30, 'first_response_due_at' => now('UTC')->subMinute(),
                'created_at' => now('UTC')->subHour(), 'updated_at' => now('UTC'),
            ]);

            $automation = app(AdminAutomationService::class);
            $this->assertSame(1, $automation->processSupportSlaBreaches());
            $this->assertSame(0, $automation->processSupportSlaBreaches());

            $this->assertSame(1, $assignee->notifications()->where('type', \App\Notifications\SupportSlaAutomationNotification::class)->count());
            $this->assertDatabaseHas('admin_automation_executions', [
                'rule_id' => $ruleId, 'status' => 'completed',
            ]);
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('admin_automation_executions')->where('rule_id', $ruleId)->count());
            $this->assertDatabaseHas('admin_automation_rule_versions', ['rule_id' => $ruleId, 'version' => 2, 'status' => 'active']);
            $this->assertDatabaseHas('admin_audit_logs', ['resource_type' => 'admin_automation_rule', 'resource_id' => $ruleId]);

            $editor = User::factory()->create();
            $editor->assignRole('content_editor');
            $this->actingAs($editor, 'sanctum')->getJson('/api/admin/automation/rules')->assertForbidden();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_approved_sla_automation_creates_one_audited_assignee_task(): void
    {
        Carbon::setTestNow('2026-12-08 18:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');
            $assignee = User::factory()->create();
            $assignee->assignRole('customer_support');
            $customer = User::factory()->create();

            $ruleId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/automation/rules', [
                'name' => 'Create a task for late resolutions',
                'breach_kind' => 'resolution',
                'action_type' => 'create_assignee_task',
                'reason' => 'Create auditable follow-up work for overdue resolution cases.',
            ])->assertCreated()->assertJsonPath('data.action_type', 'create_assignee_task')->json('data.id');
            $this->patchJson('/api/admin/automation/rules/'.$ruleId.'/status', [
                'status' => 'active', 'reason' => 'Enable approved follow-up task creation.',
            ])->assertOk();

            $ticketId = (string) Str::uuid7();
            \Illuminate\Support\Facades\DB::table('support_tickets')->insert([
                'public_id' => $ticketId, 'customer_id' => $customer->id, 'created_by' => $customer->id,
                'assigned_to' => $assignee->id, 'subject' => 'Cannot load purchased movie', 'description' => 'The player returns an error.',
                'category' => 'playback', 'priority' => 'high', 'status' => 'open',
                'sla_resolution_minutes' => 30, 'resolution_due_at' => now('UTC')->subMinute(),
                'created_at' => now('UTC')->subHour(), 'updated_at' => now('UTC'),
            ]);

            $automation = app(AdminAutomationService::class);
            $this->assertSame(1, $automation->processSupportSlaBreaches());
            $this->assertSame(0, $automation->processSupportSlaBreaches());

            $task = \Illuminate\Support\Facades\DB::table('admin_tasks')->where('assigned_to', $assignee->id)->first();
            $this->assertNotNull($task);
            $this->assertSame('high', $task->priority);
            $this->assertStringContainsString($ticketId, $task->description);
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('admin_tasks')->where('assigned_to', $assignee->id)->count());
            $this->assertDatabaseHas('admin_task_events', ['task_id' => $task->id, 'event_type' => 'created']);
            $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.task.automation_created', 'resource_id' => $task->id]);
            $this->assertSame(1, $assignee->notifications()->where('type', \App\Notifications\AdminTaskActivityNotification::class)->count());
            $this->assertDatabaseHas('admin_automation_executions', ['rule_id' => $ruleId, 'status' => 'completed']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_exhausted_sla_execution_can_be_manually_retried_once_with_a_reason(): void
    {
        Carbon::setTestNow('2026-12-08 18:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');
            $assignee = User::factory()->create();
            $assignee->assignRole('customer_support');
            $customer = User::factory()->create();
            $ruleId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/automation/rules', [
                'name' => 'Retry exhausted support alert', 'breach_kind' => 'first_response',
                'reason' => 'Create a controlled recovery rule for exhausted notifications.',
            ])->assertCreated()->json('data.id');
            $this->patchJson('/api/admin/automation/rules/'.$ruleId.'/status', [
                'status' => 'active', 'reason' => 'Enable controlled recovery for the alert rule.',
            ])->assertOk();

            $ticketId = (string) Str::uuid7();
            $dueAt = now('UTC')->subMinute();
            \Illuminate\Support\Facades\DB::table('support_tickets')->insert([
                'public_id' => $ticketId, 'customer_id' => $customer->id, 'created_by' => $customer->id,
                'assigned_to' => $assignee->id, 'subject' => 'Playback assistance', 'description' => 'Unable to start playback.',
                'category' => 'playback', 'priority' => 'high', 'status' => 'open', 'sla_first_response_minutes' => 30,
                'first_response_due_at' => $dueAt, 'created_at' => now('UTC')->subHour(), 'updated_at' => now('UTC'),
            ]);
            $executionId = (string) Str::uuid7();
            \Illuminate\Support\Facades\DB::table('admin_automation_executions')->insert([
                'id' => $executionId, 'rule_id' => $ruleId, 'rule_version' => 2,
                'idempotency_key' => hash('sha256', implode('|', [$ticketId, 'first_response', $dueAt])),
                'source_type' => 'support_ticket', 'source_id' => $ticketId, 'event_type' => 'first_response',
                'status' => 'failed', 'context' => json_encode(['ticket_id' => $ticketId, 'breach_kind' => 'first_response'], JSON_THROW_ON_ERROR),
                'attempt_count' => 5, 'manual_retry_count' => 0, 'failure_reason' => 'Automatic retry limit reached.',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);

            $this->postJson("/api/admin/automation/executions/{$executionId}/retry", ['reason' => 'Provider notification service recovered.'])
                ->assertAccepted()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.manual_retry_count', 1);
            $this->postJson("/api/admin/automation/executions/{$executionId}/retry", ['reason' => 'Do not allow a second manual retry.'])
                ->assertStatus(409);
            $this->assertDatabaseHas('admin_audit_logs', [
                'action' => 'admin.automation_execution.manual_retry_requested', 'resource_id' => $executionId,
            ]);

            $this->assertSame(1, app(AdminAutomationService::class)->processSupportSlaBreaches());
            $this->assertDatabaseHas('admin_automation_executions', [
                'id' => $executionId, 'status' => 'completed', 'attempt_count' => 6, 'manual_retry_count' => 1,
            ]);
            $this->assertSame(1, $assignee->notifications()->where('type', \App\Notifications\SupportSlaAutomationNotification::class)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_incident_created_rule_waits_for_assignment_then_creates_one_task(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('platform_admin');
        $assignee = User::factory()->create();
        $assignee->assignRole('technical_operations_admin');

        $this->actingAs($manager, 'sanctum')->postJson('/api/admin/automation/rules', [
            'name' => 'Reject incompatible incident action', 'trigger_type' => 'operations.incident_created',
            'breach_kind' => 'created', 'action_type' => 'create_assignee_task',
            'reason' => 'Verify the API rejects actions belonging to a different trigger.',
        ])->assertUnprocessable();

        $this->actingAs($manager, 'sanctum')->postJson('/api/admin/automation/rules', [
            'name' => 'Create incident follow-up', 'trigger_type' => 'operations.incident_created',
            'breach_kind' => 'created', 'action_type' => 'create_incident_task',
            'reason' => 'Create staff follow-up work when an operations incident is opened.',
        ])->assertCreated();
        $ruleId = (string) \Illuminate\Support\Facades\DB::table('admin_automation_rules')->where('name', 'Create incident follow-up')->value('id');
        $this->patchJson('/api/admin/automation/rules/'.$ruleId.'/status', [
            'status' => 'active', 'reason' => 'Enable incident follow-up for operations staff.',
        ])->assertOk();

        $incident = $this->postJson('/api/admin/operations/incidents', [
            'title' => 'Playback authorization failures', 'summary' => 'A regional playback authorization dependency is returning errors.',
            'severity' => 'high', 'affected_services' => ['playback'],
        ])->assertCreated()->json('data');
        $this->assertDatabaseHas('admin_automation_executions', [
            'rule_id' => $ruleId, 'source_type' => 'operations_incident', 'source_id' => (string) $incident['id'],
            'event_type' => 'incident_created', 'status' => 'pending',
        ]);
        $this->assertSame(0, app(AdminAutomationService::class)->processIncidentCreated());

        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['assigned_to' => $assignee->id])->assertOk();
        $automation = app(AdminAutomationService::class);
        $this->assertSame(1, $automation->processIncidentCreated());
        $this->assertSame(0, $automation->processIncidentCreated());

        $task = \Illuminate\Support\Facades\DB::table('admin_tasks')->where('assigned_to', $assignee->id)->first();
        $this->assertNotNull($task);
        $this->assertStringContainsString((string) $incident['id'], $task->description);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('admin_tasks')->where('assigned_to', $assignee->id)->count());
        $this->assertDatabaseHas('admin_automation_executions', ['rule_id' => $ruleId, 'status' => 'completed']);
        $this->assertSame(1, $assignee->notifications()->where('type', \App\Notifications\AdminTaskActivityNotification::class)->count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('admin_task_events')->where('task_id', $task->id)->where('event_type', 'created')->count());
    }

    public function test_exhausted_incident_execution_can_be_manually_retried_once(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('platform_admin');
        $assignee = User::factory()->create();
        $assignee->assignRole('technical_operations_admin');

        $ruleId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/automation/rules', [
            'name' => 'Retry exhausted incident alert', 'trigger_type' => 'operations.incident_created',
            'breach_kind' => 'created', 'action_type' => 'notify_incident_assignee',
            'reason' => 'Allow controlled recovery of incident notifications after the retry limit.',
        ])->assertCreated()->json('data.id');
        $this->patchJson('/api/admin/automation/rules/'.$ruleId.'/status', [
            'status' => 'active', 'reason' => 'Enable incident alert recovery.',
        ])->assertOk();

        $incident = $this->postJson('/api/admin/operations/incidents', [
            'title' => 'Playback authorization failures', 'summary' => 'Playback authorization is intermittently failing.',
            'severity' => 'high', 'affected_services' => ['playback'],
        ])->assertCreated()->json('data');
        $this->patchJson('/api/admin/operations/incidents/'.$incident['id'], ['assigned_to' => $assignee->id])->assertOk();
        $notificationCountBeforeRetry = $assignee->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count();

        $executionId = (string) \Illuminate\Support\Facades\DB::table('admin_automation_executions')->where('rule_id', $ruleId)->value('id');
        \Illuminate\Support\Facades\DB::table('admin_automation_executions')->where('id', $executionId)->update([
            'status' => 'failed', 'attempt_count' => 5,
            'manual_retry_count' => 0, 'failure_reason' => 'Automatic retry limit reached.',
            'updated_at' => now('UTC'),
        ]);

        $this->postJson("/api/admin/automation/executions/{$executionId}/retry", [
            'reason' => 'Incident notification delivery recovered.',
        ])->assertAccepted()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.manual_retry_count', 1);
        $this->postJson("/api/admin/automation/executions/{$executionId}/retry", [
            'reason' => 'A second retry must be rejected.',
        ])->assertStatus(409);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'admin.automation_execution.manual_retry_requested', 'resource_id' => $executionId,
        ]);

        $this->assertSame(1, app(AdminAutomationService::class)->processIncidentCreated());
        $this->assertDatabaseHas('admin_automation_executions', [
            'id' => $executionId, 'status' => 'completed', 'attempt_count' => 6, 'manual_retry_count' => 1,
        ]);
        $this->assertSame($notificationCountBeforeRetry + 1, $assignee->notifications()->where('type', \App\Notifications\OperationsIncidentInAppNotification::class)->count());
    }
}
