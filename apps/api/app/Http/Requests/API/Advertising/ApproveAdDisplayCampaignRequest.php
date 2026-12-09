<?php

namespace App\Http\Requests\API\Advertising;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ApproveAdDisplayCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADVERTISING_CAMPAIGNS_APPROVE);
    }

    public function rules(): array
    {
        return [];
    }
}
