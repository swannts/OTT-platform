<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SettleRoyaltyStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ROYALTIES_APPROVE);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'in:approve,settle'],
            'settlement_reference' => ['required_if:action,settle', 'nullable', 'string', 'max:120'],
        ];
    }
}
