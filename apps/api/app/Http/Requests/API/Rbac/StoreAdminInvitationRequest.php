<?php

namespace App\Http\Requests\API\Rbac;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class StoreAdminInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADMIN_STAFF_INVITE);
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:191'],
            'role_names' => ['required', 'array', 'min:1', 'max:10'],
            'role_names.*' => ['required', 'string', 'distinct'],
            'current_password' => ['nullable', 'string', 'max:255'],
        ];
    }
}
