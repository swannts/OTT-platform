<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class EnterpriseOpsOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SETTINGS_GENERAL_MANAGE)
            || ExplicitPermission::allows($this->user(), Permissions::OPERATIONS_HEALTH_VIEW);
    }

    public function rules(): array
    {
        return [];
    }
}
