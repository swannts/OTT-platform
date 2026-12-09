<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class AddCustomerNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), 'admin.users.update');
    }

    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:3', 'max:4000'],
        ];
    }
}
