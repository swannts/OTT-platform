<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class AdminMediaProcessingFailureNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $assetName,
        private readonly string $failureCode,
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
            'notification_type' => 'media_processing_failed',
            'subject' => 'Media processing failed',
            'message' => $this->assetName.' could not be processed ('.$this->failureCode.').',
            'action_url' => '/dashboard/media',
        ];
    }
}
