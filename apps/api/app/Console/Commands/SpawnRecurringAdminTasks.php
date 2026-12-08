<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class SpawnRecurringAdminTasks extends Command
{
    protected $signature = 'admin:tasks-spawn-recurring {--limit=50}';

    protected $description = 'Create due administrative tasks from active recurring task schedules.';

    public function handle(): int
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
            $created = DB::transaction(function () use ($recurringId, $now): bool {
                $row = DB::table('admin_recurring_tasks')->where('id', $recurringId)->lockForUpdate()->first();
                if (! $row || ! $row->is_active || Carbon::parse((string) $row->next_run_at, 'UTC')->gt($now)) {
                    return false;
                }

                $taskId = (string) Str::uuid7();
                $dueAt = match ($row->cadence) {
                    'daily' => $now->copy()->addDay(),
                    'weekly' => $now->copy()->addWeek(),
                    default => $now->copy()->addMonth(),
                };

                DB::table('admin_tasks')->insert([
                    'id' => $taskId,
                    'title' => $row->title,
                    'description' => 'Scheduled recurring task ('.$row->cadence.')',
                    'status' => 'open',
                    'priority' => $row->priority,
                    'created_by' => (int) $row->created_by,
                    'assigned_to' => $row->assigned_to ? (int) $row->assigned_to : null,
                    'due_at' => $dueAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('admin_task_events')->insert([
                    'id' => (string) Str::uuid7(),
                    'task_id' => $taskId,
                    'actor_id' => (int) $row->created_by,
                    'event_type' => 'recurring_spawned',
                    'payload' => json_encode(['recurring_task_id' => $row->id, 'cadence' => $row->cadence]),
                    'created_at' => $now,
                ]);

                $nextRun = match ($row->cadence) {
                    'daily' => Carbon::parse((string) $row->next_run_at, 'UTC')->addDay(),
                    'weekly' => Carbon::parse((string) $row->next_run_at, 'UTC')->addWeek(),
                    default => Carbon::parse((string) $row->next_run_at, 'UTC')->addMonth(),
                };
                if ($nextRun->lte($now)) {
                    $nextRun = $dueAt;
                }

                DB::table('admin_recurring_tasks')->where('id', $row->id)->update([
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
