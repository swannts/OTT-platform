<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class AdminApprovalAssignmentNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly string $domain, private readonly string $href) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, string> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'notification_type' => 'admin_approval',
            'subject' => 'Approval assigned',
            'message' => 'A '.$this->domain.' item has been assigned to you for review.',
            'action_url' => $this->href,
        ];
    }
}
