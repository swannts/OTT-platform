<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class GenerateRoyaltyStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ROYALTIES_MANAGE);
    }

    public function rules(): array
    {
        return [
            'rule_id' => ['required', 'uuid'],
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'deductions_minor' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
