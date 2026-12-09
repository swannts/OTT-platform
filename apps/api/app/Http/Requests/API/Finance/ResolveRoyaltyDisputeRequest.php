<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;

final class ResolveRoyaltyDisputeRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), 'finance.royalties.approve');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:resolved,rejected'],
            'resolution_note' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
