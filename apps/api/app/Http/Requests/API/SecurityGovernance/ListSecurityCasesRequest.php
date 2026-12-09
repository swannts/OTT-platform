<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListSecurityCasesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_VIEW);
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', 'in:all,open,investigating,resolved,dismissed'],
            'case_type' => ['sometimes', 'string', 'in:all,fraud,account_takeover,abuse,payment_risk'],
            'severity' => ['sometimes', 'string', 'in:all,low,medium,high,critical'],
            'search' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
