<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class StorePartnerCommissionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::FINANCE_ROYALTIES_MANAGE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'commission_type' => ['required', 'string', 'in:percentage_bps,fixed_minor'],
            'rate_bps' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'fixed_minor' => ['sometimes', 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:effective_from'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
