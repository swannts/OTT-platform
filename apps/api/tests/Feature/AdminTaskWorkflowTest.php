<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminTaskWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_task_assignment_is_staff_scoped_audited_and_collaborative(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('platform_admin');
        $assignee = User::factory()->create();
        $assignee->assignRole('content_editor');
        $outsider = User::factory()->create();
        $outsider->assignRole('customer_support');

        $this->actingAs($assignee, 'sanctum')->postJson('/api/admin/tasks', [
            'title' => 'Personal task',
            'assigned_to' => $manager->id,
        ])->assertForbidden();
        $this->assertDatabaseMissing('admin_tasks', ['created_by' => $assignee->id]);

        $taskId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
            'title' => 'Review subtitle package',
            'description' => 'Check the Bangla subtitle timing.',
            'priority' => 'high',
            'assigned_to' => $assignee->id,
        ])->assertCreated()->assertJsonPath('data.status', 'open')->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $taskId);
        $assignmentNotification = $assignee->notifications()->firstOrFail();
        $this->assertSame('admin_task', $assignmentNotification->data['notification_type']);
        $this->assertSame('/dashboard/tasks?task='.$taskId, $assignmentNotification->data['action_url']);

        $this->actingAs($assignee, 'sanctum')->getJson('/api/admin/tasks')
            ->assertOk()->assertJsonFragment(['id' => $taskId, 'title' => 'Review subtitle package']);
        $this->actingAs($outsider, 'sanctum')->getJson('/api/admin/tasks/'.$taskId)->assertNotFound();

        $this->actingAs($assignee, 'sanctum')->patchJson('/api/admin/tasks/'.$taskId, ['status' => 'in_progress'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson('/api/admin/tasks/'.$taskId.'/comments', ['body' => 'Timing review has started.'])
            ->assertCreated()->assertJsonPath('data.comments.0.body', 'Timing review has started.');

        $this->assertDatabaseHas('admin_task_events', ['task_id' => $taskId, 'event_type' => 'created']);
        $this->assertDatabaseHas('admin_task_events', ['task_id' => $taskId, 'event_type' => 'updated']);
        $this->assertDatabaseHas('admin_task_comments', ['task_id' => $taskId, 'author_id' => $assignee->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.task.created', 'resource_id' => $taskId]);
        $this->assertTrue($manager->notifications()->get()->contains(
            fn ($notification): bool => $notification->data['notification_type'] === 'admin_task'
                && $notification->data['action_url'] === '/dashboard/tasks?task='.$taskId
        ));
        $this->actingAs($manager, 'sanctum')->getJson('/api/admin/notifications')
            ->assertOk()
            ->assertJsonFragment(['action_url' => '/dashboard/tasks?task='.$taskId]);
    }

    public function test_bulk_task_updates_are_bounded_audited_and_notify_participants(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('platform_admin');
        $assignee = User::factory()->create();
        $assignee->assignRole('content_editor');
        $ids = [];
        foreach (['Prepare captions', 'Review encoding'] as $title) {
            $ids[] = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
                'title' => $title,
                'assigned_to' => $assignee->id,
            ])->assertCreated()->json('data.id');
        }

        $this->postJson('/api/admin/tasks/bulk', ['task_ids' => $ids, 'status' => 'in_progress'])
            ->assertOk()->assertJsonPath('data.updated', 2)->assertJsonPath('data.selected', 2);
        foreach ($ids as $id) {
            $this->assertDatabaseHas('admin_tasks', ['id' => $id, 'status' => 'in_progress']);
            $this->assertDatabaseHas('admin_task_events', ['task_id' => $id, 'event_type' => 'bulk_updated']);
            $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.task.bulk_updated', 'resource_id' => $id]);
        }
        $this->assertSame(2, $assignee->notifications()->whereJsonContains('data->subject', 'Task status changed')->count());

        $this->postJson('/api/admin/tasks/bulk', ['task_ids' => $ids, 'assigned_to' => $manager->id])
            ->assertOk()->assertJsonPath('data.updated', 2);
        $this->assertDatabaseHas('admin_tasks', ['id' => $ids[0], 'assigned_to' => $manager->id]);
        $this->assertSame(2, $assignee->notifications()->whereJsonContains('data->subject', 'Task assignment changed')->count());

        $this->postJson('/api/admin/tasks/bulk', ['task_ids' => array_fill(0, 51, $ids[0]), 'status' => 'completed'])
            ->assertUnprocessable();
        $this->postJson('/api/admin/tasks/bulk', ['task_ids' => $ids, 'status' => 'completed', 'assigned_to' => $manager->id])
            ->assertUnprocessable();
    }

    public function test_bulk_task_update_rolls_back_when_any_selected_task_is_not_visible(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('content_editor');
        $outsider = User::factory()->create();
        $outsider->assignRole('customer_support');
        $managerTaskId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
            'title' => 'Visible to manager',
        ])->assertCreated()->json('data.id');
        $hiddenTaskId = $this->actingAs($outsider, 'sanctum')->postJson('/api/admin/tasks', [
            'title' => 'Private task',
        ])->assertCreated()->json('data.id');

        $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks/bulk', [
            'task_ids' => [$managerTaskId, $hiddenTaskId], 'status' => 'completed',
        ])->assertNotFound();

        $this->assertDatabaseHas('admin_tasks', ['id' => $managerTaskId, 'status' => 'open']);
        $this->assertDatabaseMissing('admin_task_events', ['task_id' => $managerTaskId, 'event_type' => 'bulk_updated']);
    }

    public function test_task_deadline_filter_separates_overdue_and_upcoming_active_tasks(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');

            $overdueId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
                'title' => 'Overdue task',
                'due_at' => '2026-12-08T11:59:00Z',
            ])->assertCreated()->json('data.id');
            $upcomingId = $this->postJson('/api/admin/tasks', [
                'title' => 'Upcoming task',
                'due_at' => '2026-12-08T12:01:00Z',
            ])->assertCreated()->json('data.id');
            $this->postJson('/api/admin/tasks', [
                'title' => 'No deadline task',
            ])->assertCreated();
            $completedOverdueId = $this->postJson('/api/admin/tasks', [
                'title' => 'Completed overdue task',
                'due_at' => '2026-12-08T11:00:00Z',
            ])->assertCreated()->json('data.id');
            $this->patchJson('/api/admin/tasks/'.$completedOverdueId, ['status' => 'completed'])->assertOk();

            $this->getJson('/api/admin/tasks?scope=created&deadline=overdue')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $overdueId);
            $this->getJson('/api/admin/tasks?scope=created&deadline=upcoming')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $upcomingId);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_department_tasks_are_visible_and_actionable_only_to_department_members(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('platform_admin');
        $member = User::factory()->create();
        $member->assignRole('content_editor');
        $outsider = User::factory()->create();
        $outsider->assignRole('customer_support');
        $departmentId = (string) Str::uuid7();
        DB::table('admin_departments')->insert([
            'id' => $departmentId, 'name' => 'Editorial', 'slug' => 'editorial', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('admin_department_staff')->insert([
            'department_id' => $departmentId, 'user_id' => $member->id, 'created_at' => now(),
        ]);

        $taskId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
            'title' => 'Review department delivery', 'department_id' => $departmentId,
        ])->assertCreated()->assertJsonPath('data.department_id', $departmentId)
            ->assertJsonPath('data.department', 'Editorial')->json('data.id');

        $this->actingAs($member, 'sanctum')->getJson('/api/admin/tasks?scope=department')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $taskId);
        $this->actingAs($member, 'sanctum')->patchJson('/api/admin/tasks/'.$taskId, ['status' => 'in_progress'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->actingAs($outsider, 'sanctum')->getJson('/api/admin/tasks?scope=department')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/tasks/'.$taskId)->assertNotFound();
        $this->postJson('/api/admin/tasks', ['title' => 'Unauthorized department task', 'department_id' => $departmentId])
            ->assertForbidden();
    }

    public function test_recurring_task_schedules_are_scoped_audited_and_pauseable(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('platform_admin');
        $assignee = User::factory()->create();
        $assignee->assignRole('content_editor');
        $outsider = User::factory()->create();
        $outsider->assignRole('customer_support');

        $scheduleId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks/recurring', [
            'title' => 'Review weekly caption quality',
            'cadence' => 'weekly',
            'priority' => 'high',
            'assigned_to' => $assignee->id,
            'next_run_at' => '2026-12-15T09:00:00Z',
        ])->assertCreated()->assertJsonPath('data.assignee', trim($assignee->first_name.' '.$assignee->last_name))
            ->assertJsonPath('data.cadence', 'weekly')->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $scheduleId);
        $this->assertDatabaseHas('admin_recurring_tasks', ['id' => $scheduleId, 'created_by' => $manager->id, 'assigned_to' => $assignee->id, 'is_active' => true]);

        $this->actingAs($assignee, 'sanctum')->getJson('/api/admin/tasks/recurring')
            ->assertOk()->assertJsonFragment(['id' => $scheduleId]);
        $this->actingAs($outsider, 'sanctum')->getJson('/api/admin/tasks/recurring')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($assignee, 'sanctum')->patchJson('/api/admin/tasks/recurring/'.$scheduleId, ['is_active' => false])->assertForbidden();

        $this->actingAs($manager, 'sanctum')->patchJson('/api/admin/tasks/recurring/'.$scheduleId, ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson('/api/admin/tasks/recurring/'.$scheduleId, ['is_active' => true])
            ->assertOk()->assertJsonPath('data.is_active', true);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.recurring_task.created', 'resource_id' => $scheduleId]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.recurring_task.paused', 'resource_id' => $scheduleId]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.recurring_task.resumed', 'resource_id' => $scheduleId]);
    }

    public function test_task_reminder_is_delivered_once_and_recorded(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');
            $taskId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
                'title' => 'Review delivery report',
                'reminder_at' => '2026-12-08T12:01:00Z',
            ])->assertCreated()->assertJsonPath('data.reminder_sent_at', null)->json('data.id');

            Carbon::setTestNow('2026-12-08 12:01:00 UTC');
            Artisan::call('admin:tasks-send-reminders');

            $this->assertDatabaseHas('admin_tasks', ['id' => $taskId, 'reminder_sent_at' => '2026-12-08 12:01:00']);
            $this->assertSame(1, $manager->notifications()->whereJsonContains('data->subject', 'Task reminder')->count());
            Artisan::call('admin:tasks-send-reminders');
            $this->assertSame(1, $manager->notifications()->whereJsonContains('data->subject', 'Task reminder')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_overdue_delegated_task_escalates_once_to_its_creator(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');
            $assignee = User::factory()->create();
            $assignee->assignRole('content_editor');

            $taskId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
                'title' => 'Review overdue delivery',
                'assigned_to' => $assignee->id,
                'due_at' => '2026-12-08T11:59:00Z',
            ])->assertCreated()->json('data.id');

            Artisan::call('admin:tasks-escalate-overdue');
            Artisan::call('admin:tasks-escalate-overdue');

            $this->assertDatabaseHas('admin_task_escalations', [
                'task_id' => $taskId,
                'recipient_id' => $manager->id,
                'assigned_to' => $assignee->id,
                'due_at' => '2026-12-08 11:59:00',
            ]);
            $this->assertSame(1, $manager->notifications()->whereJsonContains('data->subject', 'Overdue task escalated')->count());
            $this->assertSame(0, $assignee->notifications()->whereJsonContains('data->subject', 'Overdue task escalated')->count());
            $detail = $this->getJson('/api/admin/tasks/'.$taskId)->assertOk()
                ->assertJsonPath('data.escalations.0.recipient', trim($manager->first_name.' '.$manager->last_name))
                ->assertJsonPath('data.escalations.0.assignee', trim($assignee->first_name.' '.$assignee->last_name));
            $this->assertCount(1, $detail->json('data.escalations'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_overdue_escalation_ignores_self_assigned_and_closed_tasks(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');
            $assignee = User::factory()->create();
            $assignee->assignRole('content_editor');
            $selfAssignedId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
                'title' => 'Self assigned overdue task',
                'due_at' => '2026-12-08T11:00:00Z',
            ])->assertCreated()->json('data.id');
            $closedId = $this->postJson('/api/admin/tasks', [
                'title' => 'Closed delegated overdue task',
                'assigned_to' => $assignee->id,
                'due_at' => '2026-12-08T11:00:00Z',
            ])->assertCreated()->json('data.id');
            $this->patchJson('/api/admin/tasks/'.$closedId, ['status' => 'completed'])->assertOk();

            Artisan::call('admin:tasks-escalate-overdue');

            $this->assertDatabaseMissing('admin_task_escalations', ['task_id' => $selfAssignedId]);
            $this->assertDatabaseMissing('admin_task_escalations', ['task_id' => $closedId]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_closing_task_cancels_unsent_reminder(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00 UTC');
        try {
            $manager = User::factory()->create();
            $manager->assignRole('platform_admin');
            $taskId = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/tasks', [
                'title' => 'Close before reminder',
                'reminder_at' => '2026-12-08T12:01:00Z',
            ])->assertCreated()->json('data.id');
            $this->patchJson('/api/admin/tasks/'.$taskId, ['status' => 'completed'])
                ->assertOk()->assertJsonPath('data.reminder_at', null);

            Carbon::setTestNow('2026-12-08 12:02:00 UTC');
            Artisan::call('admin:tasks-send-reminders');

            $this->assertDatabaseHas('admin_tasks', ['id' => $taskId, 'reminder_at' => null, 'reminder_sent_at' => null]);
            $this->assertSame(0, $manager->notifications()->whereJsonContains('data->subject', 'Task reminder')->count());
        } finally {
            Carbon::setTestNow();
        }
    }
}
