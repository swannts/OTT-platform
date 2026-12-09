<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class FulfillAcquisitionObligationRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && (
            ExplicitPermission::allows($this->user(), Permissions::LICENSING_ACQUISITION_MANAGE)
            || ExplicitPermission::allows($this->user(), Permissions::FINANCE_ROYALTIES_MANAGE)
        );
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:fulfilled,waived'],
            'evidence_ref' => ['nullable', 'string', 'max:255'],
        ];
    }
}
