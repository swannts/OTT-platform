<?php

namespace App\Http\Requests\API\Finance;

use App\Http\Requests\API\ApiFormRequest;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;

final class ApprovePartnerCommissionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ExplicitPermission::allows($this->user(), Permissions::FINANCE_ROYALTIES_APPROVE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
