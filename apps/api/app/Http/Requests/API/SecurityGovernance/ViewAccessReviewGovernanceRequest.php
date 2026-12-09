<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ViewAccessReviewGovernanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_VIEW)
            || ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_MANAGE)
            || ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_APPROVE);
    }

    public function rules(): array
    {
        return [];
    }
}
