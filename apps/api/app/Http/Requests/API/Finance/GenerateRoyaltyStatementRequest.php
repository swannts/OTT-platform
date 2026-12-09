<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class GenerateRoyaltyStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'finance.royalties.manage');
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
