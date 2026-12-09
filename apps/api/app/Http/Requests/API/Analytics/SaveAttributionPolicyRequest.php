<?php

namespace App\Http\Requests\API\Analytics;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class SaveAttributionPolicyRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'finance.budgets.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'method' => ['required', 'string', 'in:watch_time_share,qualified_view_share,contractual_weight,direct_conversion,manual'],
            'is_active' => ['required', 'boolean'],
            'config' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
