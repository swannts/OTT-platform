<?php

namespace App\Http\Requests\API\Executive;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ExecutiveOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ANALYTICS_REVENUE_VIEW)
            || ExplicitPermission::allows($this->user(), Permissions::ADMIN_DASHBOARD_VIEW);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['sometimes', 'string', 'regex:/^\\d{4}-(0[1-9]|1[0-2])$/'],
        ];
    }
}
