<?php

namespace App\Http\Requests\API\Analytics;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class EnterpriseAnalyticsQueryRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        foreach ([
            'analytics.audience.view',
            'analytics.subscriptions.view',
            'analytics.content.view',
            'analytics.revenue.view',
            'analytics.playback.view',
            'operations.health.view',
            'finance.royalties.view',
            'advertising.campaigns.view',
        ] as $permission) {
            if (ExplicitPermission::allows($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'period' => ['sometimes', 'regex:/^\d{4}-\d{2}$/'],
            'granularity' => ['sometimes', 'in:daily,weekly,monthly'],
            'content_type' => ['sometimes', 'nullable', 'in:movie,tvshow,season,episode,video,livetv,trailer,clip'],
            'content_id' => ['sometimes', 'integer', 'min:1'],
            'media_version' => ['sometimes', 'string', 'max:64'],
            'entertainment_id' => ['sometimes', 'integer', 'min:1'],
            'hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'status' => ['sometimes', 'nullable', 'in:open,acknowledged,resolved'],
        ];
    }
}
