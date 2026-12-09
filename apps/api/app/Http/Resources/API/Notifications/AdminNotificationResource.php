<?php

namespace App\Http\Resources\API\Notifications;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * @mixin DatabaseNotification
 */
class AdminNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = is_array($this->data) ? $this->data : [];
        $nested = data_get($data, 'data', []);
        $nested = is_array($nested) ? $nested : [];
        $type = data_get($nested, 'notification_type', data_get($data, 'notification_type', class_basename($this->type)));
        $subject = data_get($data, 'subject', data_get($nested, 'subject'));
        $message = data_get($nested, 'message', data_get($data, 'message', data_get($data, 'description')));
        $actionUrl = data_get($data, 'action_url');
        $isTaskUrl = is_string($actionUrl)
            && preg_match('~^/dashboard/tasks(?:\?task=[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})?$~i', $actionUrl);
        $isAnalyticsReportUrl = is_string($actionUrl) && preg_match('~^/dashboard/analytics\?report=[1-9][0-9]*$~', $actionUrl);
        $actionUrl = $isTaskUrl || $isAnalyticsReportUrl || in_array($actionUrl, ['/dashboard/support', '/dashboard/media', '/dashboard/operations', '/dashboard/analytics'], true) ? $actionUrl : null;

        return [
            'id' => $this->id,
            'title' => $this->plainText(is_string($subject) && $subject !== '' ? $subject : $this->humanize((string) $type)),
            'message' => $this->plainText(is_string($message) ? $message : ''),
            'action_url' => $actionUrl,
            'category' => $this->humanize((string) $type),
            'created_at' => $this->created_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            'archived_at' => $this->getAttribute('archived_at')
                ? Carbon::parse($this->getAttribute('archived_at'))->toIso8601String()
                : null,
        ];
    }

    private function plainText(string $value): string
    {
        return trim(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function humanize(string $value): string
    {
        return ucfirst(str_replace(['_', '-'], ' ', $value));
    }
}
