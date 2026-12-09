<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class StoreSecurityCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_MANAGE);
    }

    public function rules(): array
    {
        return [
            'case_type' => ['required', 'in:fraud,account_takeover,abuse,payment_risk'],
            'severity' => ['required', 'in:low,medium,high,critical'],
            'subject_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'summary' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
