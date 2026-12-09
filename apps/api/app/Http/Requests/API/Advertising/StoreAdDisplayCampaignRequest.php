<?php

namespace App\Http\Requests\API\Advertising;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreAdDisplayCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADVERTISING_CAMPAIGNS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'advertiser_id' => ['required', 'uuid', 'exists:ad_advertisers,id'],
            'name' => ['required', 'string', 'max:191'],
            'format' => ['required', 'in:display_banner,custom_sponsor,companion'],
            'budget_minor' => ['required', 'integer', 'min:0'],
            'daily_budget_minor' => ['sometimes', 'integer', 'min:0'],
            'cpm_minor' => ['sometimes', 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'pacing_mode' => ['required', 'in:even,accelerated'],
            'frequency_cap_per_day' => ['required', 'integer', 'min:0', 'max:100'],
            'consent_required' => ['required', 'boolean'],
        ];
    }
}
