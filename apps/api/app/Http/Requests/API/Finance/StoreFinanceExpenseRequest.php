<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreFinanceExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_EXPENSES_MANAGE);
    }

    public function rules(): array
    {
        return [
            'supplier_name' => ['required', 'string', 'max:160'],
            'supplier_invoice_number' => ['required', 'string', 'max:120'],
            'category' => ['required', 'in:content_acquisition,infrastructure,marketing,operations'],
            'description' => ['required', 'string', 'min:5', 'max:5000'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
            'currency' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'incurred_on' => ['required', 'date_format:Y-m-d'],
            'evidence_reference' => ['required', 'string', 'min:3', 'max:255'],
            'submission_reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
