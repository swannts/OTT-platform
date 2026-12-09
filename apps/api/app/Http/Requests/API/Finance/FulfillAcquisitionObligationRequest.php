<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class FulfillAcquisitionObligationRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && (
            ExplicitPermission::allows($this->user(), 'licensing.acquisition.manage')
            || ExplicitPermission::allows($this->user(), 'finance.royalties.manage')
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
