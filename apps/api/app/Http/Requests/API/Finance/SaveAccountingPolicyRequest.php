<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class SaveAccountingPolicyRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'finance.accounting.manage');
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
