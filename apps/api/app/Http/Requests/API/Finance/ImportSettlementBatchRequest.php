<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ImportSettlementBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ACCOUNTING_MANAGE);
    }

    public function rules(): array
    {
        return [
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'reference_no' => ['required', 'string', 'max:120'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'store_id' => ['required', 'string', 'max:120'],
            'sandbox' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.tran_id' => ['required', 'string', 'max:191'],
            'lines.*.bank_tran_id' => ['sometimes', 'nullable', 'string', 'max:191'],
            'lines.*.gross_minor' => ['required', 'integer', 'min:1'],
            'lines.*.gateway_fee_minor' => ['required', 'integer', 'min:0'],
            'lines.*.net_minor' => ['required', 'integer', 'min:0'],
            'lines.*.currency' => ['sometimes', 'string', 'size:3'],
            'lines.*.settled_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
