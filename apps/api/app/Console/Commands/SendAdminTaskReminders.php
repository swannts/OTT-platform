<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\AdminTaskActivityNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SendAdminTaskReminders extends Command
{
    protected $signature = 'admin:tasks-send-reminders {--limit=200}';

    protected $description = 'Deliver due administrative task reminders to active staff';

    public function handle(): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $now = now('UTC');
        $taskIds = DB::table('admin_tasks')
            ->whereIn('status', ['open', 'in_progress'])
            ->whereNotNull('reminder_at')->where('reminder_at', '<=', $now)
            ->whereNull('reminder_sent_at')
            ->orderBy('reminder_at')->limit($limit)->pluck('id');
        $sent = 0;

        foreach ($taskIds as $taskId) {
            $delivered = DB::transaction(function () use ($taskId): bool {
                $task = DB::table('admin_tasks')->where('id', $taskId)->lockForUpdate()->first();
                if ($task === null || ! in_array($task->status, ['open', 'in_progress'], true)
                    || $task->reminder_at === null || $task->reminder_sent_at !== null
                    || Carbon::parse($task->reminder_at, 'UTC')->isFuture()) {
                    return false;
                }

                $recipientId = $task->assigned_to ?? $task->created_by;
                $recipient = User::query()->whereKey($recipientId)->where('status', 1)->where('is_banned', 0)
                    ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true))
                    ->first();
                if ($recipient === null) return false;

                $sentAt = now('UTC');
                DB::table('admin_tasks')->where('id', $taskId)->update([
                    'reminder_sent_at' => $sentAt,
                    'updated_at' => $sentAt,
                ]);
                $recipient->notify(new AdminTaskActivityNotification(
                    (string) $taskId,
                    'Task reminder',
                    'Reminder: '.$task->title.($task->due_at ? ' (due '.$task->due_at.')' : ''),
                ));

                return true;
            }, 3);

            if ($delivered) $sent++;
        }

        $this->info("Delivered {$sent} administrative task reminder(s).");
        return self::SUCCESS;
    }
}
