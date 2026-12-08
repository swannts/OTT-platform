<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class AdminApprovalSlaEscalationNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $domainLabel,
        private readonly string $href,
        private readonly string $domain,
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
            'notification_type' => 'admin_approval_sla_escalation',
            'subject' => 'Approval review overdue',
            'message' => 'A '.$this->domainLabel.' item has exceeded its configured review SLA.',
            'domain' => $this->domain,
            'action_url' => $this->href,
        ];
    }
}
