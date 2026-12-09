<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class SaveAccountingPolicyRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::FINANCE_ACCOUNTING_MANAGE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'policy_key' => ['required', 'string', 'max:64'],
            'policy_value' => ['required', 'array'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
