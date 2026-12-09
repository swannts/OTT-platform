<?php

namespace App\Http\Requests\API\Executive;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class SaveExecutiveTargetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_BUDGETS_MANAGE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'department' => ['required', 'string', 'max:64'],
            'metric_key' => ['required', 'string', 'max:64'],
            'target_value' => ['required', 'integer'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
        ];
    }
}
