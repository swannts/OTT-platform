<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SaveTaxRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ACCOUNTING_MANAGE);
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'scope' => ['required', 'in:subscription,pay_per_view,advertising,general'],
            'rate_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            'is_inclusive' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:effective_from'],
        ];
    }
}
