<?php

namespace App\Http\Requests\API\Analytics;

use App\Services\AdminAnalyticsService;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class AnalyticsDashboardRequest extends FormRequest
{
    public function authorize(): bool
    {
        foreach (AdminAnalyticsService::GROUP_PERMISSIONS as $permission) {
            if (ExplicitPermission::allows($this->user(), $permission)) {
                return true;
            }
        }

        return false;
    }

    public function rules(): array
    {
        return [
            'content_type' => ['sometimes', 'nullable', 'in:movie,tvshow,episode,video,livetv'],
            'content_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'platform' => ['sometimes', 'nullable', 'string', 'max:32'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ];
    }
}
