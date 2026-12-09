<?php

namespace App\Http\Requests\API\Advertising;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class MarkAdInvoicePaidRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::ADVERTISING_CAMPAIGNS_APPROVE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'payment_reference' => ['required', 'string', 'min:3', 'max:120'],
        ];
    }
}
