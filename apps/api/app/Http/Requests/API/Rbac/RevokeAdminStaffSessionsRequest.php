<?php

namespace App\Http\Requests\API\Rbac;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class RevokeAdminStaffSessionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADMIN_STAFF_SESSIONS_REVOKE);
    }

    public function rules(): array
    {
        return [];
    }
}
