<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListCustomersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), 'admin.users.view');
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status' => ['sometimes', 'nullable', 'in:active,suspended,banned'],
            'registered_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'registered_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'subscription_lifecycle' => ['sometimes', 'nullable', Rule::in(['active', 'expiring_7_days', 'expired', 'trial', 'none'])],
            'device_presence' => ['sometimes', 'nullable', Rule::in(['registered', 'none'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
