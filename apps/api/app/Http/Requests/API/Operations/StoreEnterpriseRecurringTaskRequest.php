<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreEnterpriseRecurringTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADMIN_TASKS_CREATE);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:3', 'max:191'],
            'cadence' => ['required', 'in:daily,weekly,monthly'],
            'priority' => ['required', 'in:low,medium,high,urgent'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'next_run_at' => ['required', 'date'],
        ];
    }
}
