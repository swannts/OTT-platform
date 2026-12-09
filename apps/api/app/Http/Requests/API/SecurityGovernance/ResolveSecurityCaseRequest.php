<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ResolveSecurityCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_APPROVE);
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:investigating,resolved,dismissed'],
            'resolution_note' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
