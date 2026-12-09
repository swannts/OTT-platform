<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class AdminAnalyticsReportNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly int $reportId,
        private readonly string $metricGroup,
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
        $ready = $this->status === 'ready';

        return [
            'notification_type' => $ready ? 'analytics_report_ready' : 'analytics_report_failed',
            'subject' => $ready ? 'Analytics report ready' : 'Analytics report failed',
            'message' => sprintf(
                'Scheduled %s report #%d is %s.',
                str_replace('_', ' ', $this->metricGroup),
                $this->reportId,
                $ready ? 'ready to view' : 'unable to generate',
            ),
            'action_url' => '/dashboard/analytics',
        ];
    }
}
