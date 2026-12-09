<?php

namespace App\Http\Requests\API\Marketing;

use App\Models\MarketingCampaign;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveMarketingCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MARKETING_CAMPAIGNS_MANAGE);
    }

    public function rules(): array
    {
        $routeCampaign = $this->route('campaign');
        $ignoreId = $routeCampaign instanceof MarketingCampaign ? $routeCampaign->id : null;

        return [
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'alpha_dash', 'max:150', Rule::unique('marketing_campaigns', 'slug')->ignore($ignoreId)],
            'kind' => ['required', Rule::in(['campaign', 'promotion', 'landing_page', 'featured_collection', 'notification'])],
            'channel' => ['nullable', Rule::in(['email', 'push', 'in_app'])],
            'audience_segment' => ['required', Rule::in(['all_consented', 'subscribers', 'registered', 'email_consented', 'push_consented'])],
            'subject' => ['nullable', 'string', 'max:191'],
            'body' => ['required', 'string', 'max:20000'],
            'call_to_action' => ['nullable', 'string', 'max:80'],
            'destination_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'coupon_id' => ['nullable', 'integer', 'exists:coupons,id'],
            'featured_content' => ['nullable', 'array', 'max:50'],
            'featured_content.*' => ['integer', 'min:1'],
            'landing_page' => ['nullable', 'array'],
            'landing_page.headline' => ['nullable', 'string', 'max:191'],
            'landing_page.description' => ['nullable', 'string', 'max:5000'],
            'landing_page.hero_image' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'variant_b' => ['nullable', 'array'],
            'variant_b.subject' => ['nullable', 'string', 'max:191'],
            'variant_b.body' => ['nullable', 'string', 'max:20000'],
            'variant_b.destination_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'variant_b_percent' => ['sometimes', 'integer', 'min:0', 'max:50'],
        ];
    }
}
