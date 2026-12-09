<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class OperationsIncidentInAppNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $event,
        private readonly string $severity,
        private readonly string $status,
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
            'notification_type' => 'operations_incident_update',
            'subject' => 'Operations incident '.$this->event,
            'message' => 'Incident is '.$this->status.' with '.$this->severity.' severity.',
            'action_url' => '/dashboard/operations',
        ];
    }
}
