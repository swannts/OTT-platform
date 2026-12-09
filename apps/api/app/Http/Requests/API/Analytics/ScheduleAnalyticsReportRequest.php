<?php

namespace App\Http\Requests\API\Analytics;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ScheduleAnalyticsReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ANALYTICS_EXPORT);
    }

    public function rules(): array
    {
        return [
            'group' => ['required', 'in:audience,subscriptions,content,revenue,playback'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
            'scheduled_at' => ['required', 'date', 'after:now'],
        ];
    }
}
