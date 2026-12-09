<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ListAccessReviewSubjectsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'security.governance.view')
            || ExplicitPermission::allows($this->user(), 'security.governance.manage')
            || ExplicitPermission::allows($this->user(), 'security.governance.approve');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:120'],
            'staff_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
