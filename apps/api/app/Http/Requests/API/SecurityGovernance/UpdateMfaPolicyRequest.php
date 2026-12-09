<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMfaPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'security.governance.manage');
    }

    public function rules(): array
    {
        return [
            'mfa_enforced' => ['required', 'boolean'],
        ];
    }
}
