<?php

namespace App\Http\Requests\API\Rbac;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAdminStaffRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'admin.staff.roles.update');
    }

    public function rules(): array
    {
        return [
            'role_names' => ['required', 'array', 'max:20'],
            'role_names.*' => ['required', 'string', 'distinct'],
            'current_password' => ['nullable', 'string', 'max:255'],
        ];
    }
}
