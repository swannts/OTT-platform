<?php

namespace App\Http\Requests\API\Marketing;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMarketingCampaignsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MARKETING_CAMPAIGNS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'approved', 'scheduled', 'published', 'paused', 'expired', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
