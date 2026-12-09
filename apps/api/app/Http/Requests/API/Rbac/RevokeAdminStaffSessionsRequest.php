<?php

namespace App\Http\Requests\API\Rbac;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class RevokeAdminStaffSessionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'admin.staff.sessions.revoke');
    }

    public function rules(): array
    {
        return [];
    }
}
