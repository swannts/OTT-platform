<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class StoreAccountingAdjustmentRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::FINANCE_ACCOUNTING_MANAGE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'entry_date' => ['required', 'date'],
            'adjustment_type' => ['sometimes', 'string', 'in:manual_adjustment,settlement_correction'],
            'reference_batch_id' => ['sometimes', 'nullable', 'uuid'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_code' => ['required', 'string', 'max:32'],
            'lines.*.debit_minor' => ['sometimes', 'integer', 'min:0'],
            'lines.*.credit_minor' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
