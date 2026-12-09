<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class TransitionFinancePeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ACCOUNTING_APPROVE);
    }

    public function rules(): array
    {
        return [
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'action' => ['required', 'in:open,close,lock'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
