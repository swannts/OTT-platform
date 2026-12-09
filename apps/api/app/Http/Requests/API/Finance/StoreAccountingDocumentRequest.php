<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreAccountingDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ACCOUNTING_MANAGE);
    }

    public function rules(): array
    {
        return [
            'doc_type' => ['required', 'in:ap_bill,ar_invoice,credit_note'],
            'doc_number' => ['required', 'string', 'max:64'],
            'counterparty_name' => ['required', 'string', 'max:191'],
            'counterparty_ref' => ['sometimes', 'nullable', 'string', 'max:120'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'subtotal_minor' => ['required', 'integer', 'min:1'],
            'tax_minor' => ['sometimes', 'integer', 'min:0'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
