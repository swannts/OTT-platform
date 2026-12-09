<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ReassignAccessReviewItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'security.governance.manage');
    }

    public function rules(): array
    {
        return [
            'reviewer_staff_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
