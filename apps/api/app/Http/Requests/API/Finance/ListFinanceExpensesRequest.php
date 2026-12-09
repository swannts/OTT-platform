<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class ListFinanceExpensesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'finance.expenses.view');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:160'],
            'category' => ['sometimes', 'in:content_acquisition,infrastructure,marketing,operations'],
            'status' => ['sometimes', 'in:pending_approval,approved,rejected'],
            'currency' => ['sometimes', 'regex:/^[A-Za-z]{3}$/'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
