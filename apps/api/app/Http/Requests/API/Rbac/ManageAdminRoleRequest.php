<?php

namespace App\Http\Requests\API\Rbac;

use App\Models\Role;
use App\Policies\AdminRolePolicy;
use Illuminate\Foundation\Http\FormRequest;

class ManageAdminRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $role = $this->route('role');
        if (! $role instanceof Role) {
            return false;
        }

        return $this->isMethod('delete')
            ? app(AdminRolePolicy::class)->delete($this->user(), $role)
            : app(AdminRolePolicy::class)->view($this->user(), $role);
    }

    public function rules(): array
    {
        return [];
    }
}
