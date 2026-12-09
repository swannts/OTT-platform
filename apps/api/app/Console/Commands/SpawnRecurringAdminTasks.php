<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\AdminTaskService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class SpawnRecurringAdminTasks extends Command
{
    protected $signature = 'admin:tasks-spawn-recurring {--limit=50}';

    protected $description = 'Create due administrative tasks from active recurring task schedules using AdminTaskService.';

    public function handle(AdminTaskService $tasks, AdminAuditLogger $audit): int
    {
        if (! Schema::hasTable('admin_recurring_tasks') || ! Schema::hasTable('admin_tasks')) {
            return self::SUCCESS;
        }

        $limit = max(1, min(200, (int) $this->option('limit')));
        $now = now('UTC');
        $dueIds = DB::table('admin_recurring_tasks')
            ->where('is_active', true)
            ->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')
            ->limit($limit)
            ->pluck('id');

        $spawned = 0;
        foreach ($dueIds as $recurringId) {
            $created = DB::transaction(function () use ($recurringId, $now, $tasks, $audit): bool {
                $row = DB::table('admin_recurring_tasks')->where('id', $recurringId)->lockForUpdate()->first();
                if (! $row || ! $row->is_active) {
                    return false;
                }

                $scheduledFor = Carbon::parse((string) $row->next_run_at, 'UTC');
                if ($scheduledFor->gt($now)) {
                    return false;
                }
                if ($row->last_spawned_for !== null && Carbon::parse((string) $row->last_spawned_for, 'UTC')->equalTo($scheduledFor)) {
                    return false;
                }

                $creator = User::query()
                    ->whereKey((int) $row->created_by)
                    ->where('status', 1)
                    ->where('is_banned', 0)
                    ->whereHas('roles', fn ($r) => $r->where('roles.is_admin_role', true)->where('roles.is_active', true))
                    ->first();

                if (! $creator || ! ExplicitPermission::allows($creator, Permissions::ADMIN_TASKS_CREATE)) {
                    DB::table('admin_recurring_tasks')->where('id', $row->id)->update([
                        'is_active' => false,
                        'updated_at' => $now,
                    ]);
                    $audit->record($creator ?? new User(), 'admin.recurring_task.deactivated_invalid_creator', 'admin_recurring_task', $row->id, null, [
                        'created_by' => (int) $row->created_by,
                    ], 'failure');

                    return false;
                }

                $assigneeId = $row->assigned_to ? (int) $row->assigned_to : (int) $creator->getKey();
                $invalidAssignment = false;
                if ($assigneeId !== (int) $creator->getKey()) {
                    $assigneeValid = ExplicitPermission::allows($creator, Permissions::ADMIN_TASKS_ASSIGN)
                        && User::query()
                            ->whereKey($assigneeId)
                            ->where('status', 1)
                            ->where('is_banned', 0)
                            ->whereHas('roles', fn ($r) => $r->where('roles.is_admin_role', true)->where('roles.is_active', true))
                            ->exists();
                    if (! $assigneeValid) {
                        $assigneeId = (int) $creator->getKey();
                        $invalidAssignment = true;
                    }
                }

                $dueAt = match ($row->cadence) {
                    'daily' => $now->copy()->addDay(),
                    'weekly' => $now->copy()->addWeek(),
                    default => $now->copy()->addMonth(),
                };

                $createdTask = $tasks->create($creator, [
                    'title' => $row->title,
                    'description' => 'Scheduled recurring task ('.$row->cadence.')',
                    'priority' => $row->priority,
                    'assigned_to' => $assigneeId,
                    'due_at' => $dueAt->toDateTimeString(),
                ], $audit);

                if ($invalidAssignment && ! empty($createdTask['id'])) {
                    DB::table('admin_task_events')->insert([
                        'id' => (string) Str::uuid7(),
                        'task_id' => (string) $createdTask['id'],
                        'actor_id' => $creator->getKey(),
                        'event_type' => 'recurring_assignment_fallback',
                        'from_values' => json_encode(['configured_assigned_to' => (int) $row->assigned_to]),
                        'to_values' => json_encode(['fallback_assigned_to' => $assigneeId]),
                        'created_at' => $now,
                    ]);
                }

                $nextRun = match ($row->cadence) {
                    'daily' => $scheduledFor->copy()->addDay(),
                    'weekly' => $scheduledFor->copy()->addWeek(),
                    default => $scheduledFor->copy()->addMonth(),
                };
                if ($nextRun->lte($now)) {
                    $nextRun = $dueAt;
                }

                DB::table('admin_recurring_tasks')->where('id', $row->id)->update([
                    'last_spawned_for' => $scheduledFor,
                    'next_run_at' => $nextRun,
                    'updated_at' => $now,
                ]);

                return true;
            }, 3);

            if ($created) {
                $spawned++;
            }
        }

        $this->info("Spawned {$spawned} recurring administrative task(s).");

        return self::SUCCESS;
    }
}
