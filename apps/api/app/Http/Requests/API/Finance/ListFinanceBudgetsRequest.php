<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ListFinanceBudgetsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_BUDGETS_VIEW);
    }

    public function rules(): array
    {
        return [
            'period' => ['sometimes', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'category' => ['sometimes', 'in:content_acquisition,infrastructure,marketing,operations'],
            'currency' => ['sometimes', 'regex:/^[A-Za-z]{3}$/'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
