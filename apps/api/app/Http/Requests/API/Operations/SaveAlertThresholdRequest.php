<?php

namespace App\Http\Requests\API\Operations;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SaveAlertThresholdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::OPERATIONS_HEALTH_VIEW);
    }

    public function rules(): array
    {
        return [
            'metric_key' => ['required', 'string', 'max:64'],
            'warning_threshold' => ['required', 'integer', 'min:1'],
            'critical_threshold' => ['required', 'integer', 'gte:warning_threshold'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
