<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), Permissions::ADMIN_USERS_UPDATE);
    }

    public function rules(): array
    {
        $customer = (int) $this->route('customer');

        return [
            'first_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'username' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('users', 'username')->ignore($customer)],
            'email' => ['sometimes', 'email', 'max:191', Rule::unique('users', 'email')->ignore($customer)],
            'mobile' => ['sometimes', 'nullable', 'string', 'max:32'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
