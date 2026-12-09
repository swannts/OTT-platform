<?php

namespace App\Http\Requests\API\Analytics;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class AnalyticsRealtimeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'analytics.audience.view')
            || ExplicitPermission::allows($this->user(), 'analytics.playback.view');
    }

    public function rules(): array
    {
        return [];
    }
}
