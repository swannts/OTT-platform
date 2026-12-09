<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveApprovalPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'admin.roles.manage');
    }

    public function rules(): array
    {
        return [
            'domain' => ['required', 'string', 'max:64'],
            'default_sla_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'escalation_role' => ['sometimes', 'nullable', 'string', 'max:64', Rule::exists('roles', 'name')->where('is_admin_role', true)->where('is_active', true)],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
