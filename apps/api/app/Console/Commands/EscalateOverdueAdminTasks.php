<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\AdminTaskActivityNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EscalateOverdueAdminTasks extends Command
{
    protected $signature = 'admin:tasks-escalate-overdue {--limit=200}';

    protected $description = 'Notify task creators about overdue work assigned to another staff member';

    public function handle(): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $now = now('UTC');
        $taskIds = DB::table('admin_tasks as tasks')
            ->join('users as creators', function ($join): void {
                $join->on('creators.id', '=', 'tasks.created_by')
                    ->where('creators.status', '=', 1)
                    ->where('creators.is_banned', '=', 0);
            })
            ->whereIn('tasks.status', ['open', 'in_progress'])
            ->whereNotNull('tasks.due_at')->where('tasks.due_at', '<=', $now)
            ->whereNotNull('tasks.assigned_to')->whereColumn('tasks.assigned_to', '<>', 'tasks.created_by')
            ->whereExists(function ($roleQuery): void {
                $roleQuery->selectRaw('1')
                    ->from('model_has_roles')
                    ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                    ->whereColumn('model_has_roles.model_id', 'creators.id')
                    ->where('model_has_roles.model_type', User::class)
                    ->where('roles.is_admin_role', true)
                    ->where('roles.is_active', true);
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('admin_task_escalations as escalations')
                    ->whereColumn('escalations.task_id', 'tasks.id')
                    ->whereColumn('escalations.assigned_to', 'tasks.assigned_to')
                    ->whereColumn('escalations.due_at', 'tasks.due_at');
            })
            ->orderBy('tasks.due_at')->limit($limit)->pluck('tasks.id');

        $escalated = 0;
        foreach ($taskIds as $taskId) {
            $didEscalate = DB::transaction(function () use ($taskId): bool {
                $task = DB::table('admin_tasks')->where('id', $taskId)->lockForUpdate()->first();
                if ($task === null || ! in_array($task->status, ['open', 'in_progress'], true)
                    || $task->assigned_to === null || (int) $task->assigned_to === (int) $task->created_by
                    || $task->due_at === null || Carbon::parse($task->due_at, 'UTC')->isFuture()) {
                    return false;
                }

                $idempotencyKey = hash('sha256', implode('|', [
                    (string) $task->id,
                    (string) $task->assigned_to,
                    (string) $task->due_at,
                ]));
                if (DB::table('admin_task_escalations')->where('idempotency_key', $idempotencyKey)->exists()) {
                    return false;
                }

                $recipient = User::query()->whereKey($task->created_by)->where('status', 1)->where('is_banned', 0)
                    ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true))
                    ->first();
                if ($recipient === null) return false;

                $sentAt = now('UTC');
                DB::table('admin_task_escalations')->insert([
                    'id' => (string) Str::uuid7(),
                    'task_id' => (string) $task->id,
                    'recipient_id' => (int) $recipient->getKey(),
                    'assigned_to' => (int) $task->assigned_to,
                    'due_at' => $task->due_at,
                    'idempotency_key' => $idempotencyKey,
                    'created_at' => $sentAt,
                ]);
                $recipient->notify(new AdminTaskActivityNotification(
                    (string) $task->id,
                    'Overdue task escalated',
                    'A task you created is overdue and remains assigned to another staff member: '.$task->title,
                ));

                return true;
            }, 3);

            if ($didEscalate) $escalated++;
        }

        $this->info("Escalated {$escalated} overdue administrative task(s).");
        return self::SUCCESS;
    }
}
