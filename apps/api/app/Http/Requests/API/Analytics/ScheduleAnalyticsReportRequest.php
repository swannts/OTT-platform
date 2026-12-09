<?php

namespace App\Http\Requests\API\Analytics;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ScheduleAnalyticsReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'analytics.export');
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
