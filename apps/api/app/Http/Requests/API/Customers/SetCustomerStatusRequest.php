<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class SetCustomerStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), 'admin.users.suspend');
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:active,suspended,banned'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
