<?php

namespace App\Http\Requests\API\Rbac;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListAdminPermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADMIN_PERMISSIONS_VIEW);
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:125'],
            'module' => ['sometimes', 'string', 'max:40'],
        ];
    }
}
