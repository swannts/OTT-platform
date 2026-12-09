<?php

namespace App\Http\Requests\API\Marketing;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ApproveMarketingCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'marketing.campaigns.approve');
    }

    public function rules(): array
    {
        return [];
    }
}
