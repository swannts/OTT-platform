<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ListFinancePaymentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_PAYMENTS_VIEW);
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:191'],
            'gateway' => ['sometimes', 'string', 'max:32'],
            'status' => ['sometimes', 'string', 'in:paid,initiated,failed,pending,risk_held,risk_rejected,refunded'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
