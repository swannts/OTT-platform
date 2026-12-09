<?php

namespace App\Http\Requests\API\Analytics;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class AnalyticsRealtimeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ANALYTICS_AUDIENCE_VIEW)
            || ExplicitPermission::allows($this->user(), Permissions::ANALYTICS_PLAYBACK_VIEW);
    }

    public function rules(): array
    {
        return [];
    }
}
