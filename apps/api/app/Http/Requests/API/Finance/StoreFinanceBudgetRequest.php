<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreFinanceBudgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_BUDGETS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'category' => ['required', 'in:content_acquisition,infrastructure,marketing,operations'],
            'currency' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
            'submission_reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
