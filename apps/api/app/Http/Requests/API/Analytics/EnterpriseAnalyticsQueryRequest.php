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
            'finance.accounting.view',
            'finance.expenses.view',
            'finance.budgets.view',
            'advertising.campaigns.view',
            'marketing.campaigns.manage',
            'support.tickets.manage',
            'support.accounts.view',
            'security.governance.view',
            'partners.directory.view',
            'licensing.acquisition.view',
            'ppv.operations.view',
            'admin.tasks.view',
            'content.approve',
            'content.view',
            'media.view',
            'admin.users.view',
            'subscriptions.view',
            'finance.payments.view',
            'operations.livetv.view',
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
            'content_type' => ['sometimes', 'nullable', 'in:movie,tvshow,tv_show,season,episode,video,livetv,trailer,clip'],
            'content_id' => ['sometimes', 'string', 'max:64'],
            'media_version' => ['sometimes', 'string', 'max:64'],
            'entertainment_id' => ['sometimes', 'string', 'max:64'],
            'metric_key' => ['sometimes', 'string', 'max:64'],
            'domain' => ['sometimes', 'string', 'in:catalog,media,livetv,customers,subscriptions,ppv,finance,accounting,expenses,royalties,advertising,acquisition,marketing,support,security,approvals,tasks,partners,operations'],
            'entity_type' => ['sometimes', 'string', 'in:movie,tvshow,tv_show,season,episode,video,livetv,customer,plan,advertising_campaign,marketing_campaign,campaign,advertiser,licensor,partner'],
            'entity_id' => ['sometimes', 'string', 'max:64'],
            'hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'status' => ['sometimes', 'nullable', 'in:open,acknowledged,resolved'],
        ];
    }
}
