<?php

namespace App\Http\Requests\API\Executive;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ExecutiveOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'analytics.revenue.view')
            || ExplicitPermission::allows($this->user(), 'admin.dashboard.view');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['sometimes', 'string', 'regex:/^\\d{4}-(0[1-9]|1[0-2])$/'],
        ];
    }
}
