<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ViewCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), 'admin.users.view');
    }

    public function rules(): array
    {
        return [];
    }
}
