<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class AdminTaskActivityNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $taskId,
        private readonly string $subject,
        private readonly string $message,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, string> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'notification_type' => 'admin_task',
            'subject' => $this->subject,
            'message' => $this->message,
            'action_url' => '/dashboard/tasks?task='.$this->taskId,
        ];
    }
}
