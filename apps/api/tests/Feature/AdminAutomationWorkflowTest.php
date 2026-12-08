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
}
