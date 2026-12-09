<?php

namespace App\Http\Requests\API\Rbac;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAdminStaffRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADMIN_STAFF_ROLES_UPDATE);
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
