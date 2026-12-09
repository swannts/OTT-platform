<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class RequestTemporaryPermissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'security.governance.manage');
    }

    public function rules(): array
    {
        return [
            'grantee_id' => ['required', 'integer', 'exists:users,id'],
            'permission' => ['required', 'string', 'max:120'],
            'department_scope' => ['sometimes', 'nullable', 'string', 'max:64'],
            'expires_at' => ['required', 'date', 'after:now'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
