<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class SupportSlaAutomationNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly string $breachKind) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'notification_type' => 'support_sla_breach',
            'subject' => 'Support ticket SLA breached',
            'message' => ucfirst(str_replace('_', ' ', $this->breachKind)).' target was missed for an assigned ticket.',
            'action_url' => '/dashboard/support',
        ];
    }
}
