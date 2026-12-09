<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class SendCustomerPasswordResetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), 'admin.users.update');
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
