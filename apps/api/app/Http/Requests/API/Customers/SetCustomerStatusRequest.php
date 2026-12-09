<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class SetCustomerStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), Permissions::ADMIN_USERS_SUSPEND);
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:active,suspended,banned'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
