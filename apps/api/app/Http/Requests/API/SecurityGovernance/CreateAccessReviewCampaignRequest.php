<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class CreateAccessReviewCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_MANAGE);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'due_at' => ['required', 'date', 'after:now'],
            'subject_staff_ids' => ['required', 'array', 'min:1', 'max:500'],
            'subject_staff_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'reviewer_staff_ids' => ['required', 'array', 'min:1', 'max:50'],
            'reviewer_staff_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
        ];
    }
}
