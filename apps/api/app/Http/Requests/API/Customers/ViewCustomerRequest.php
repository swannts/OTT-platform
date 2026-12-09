<?php

namespace App\Http\Requests\API\Customers;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ViewCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ExplicitPermission::allows($this->user(), Permissions::ADMIN_USERS_VIEW);
    }

    public function rules(): array
    {
        return [];
    }
}
