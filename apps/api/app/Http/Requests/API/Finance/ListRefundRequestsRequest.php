<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ListRefundRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_PAYMENTS_VIEW);
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', 'in:pending,approved,processing,succeeded,failed,rejected'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
