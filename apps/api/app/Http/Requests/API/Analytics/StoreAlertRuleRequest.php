<?php

namespace App\Http\Requests\API\Analytics;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class StoreAlertRuleRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'operations.health.view');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'metric_key' => ['required', 'string', 'max:64'],
            'operator' => ['sometimes', 'string', 'in:gt,gte,lt,lte'],
            'warning_threshold' => ['required', 'integer'],
            'critical_threshold' => ['required', 'integer'],
            'window_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'min_sample_size' => ['sometimes', 'integer', 'min:1'],
            'cooldown_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'severity' => ['sometimes', 'string', 'in:info,warning,critical'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
