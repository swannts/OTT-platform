<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreRoyaltyDisputeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ROYALTIES_MANAGE);
    }

    public function rules(): array
    {
        return [
            'partner_id' => ['required', 'uuid', 'exists:commercial_partners,id'],
            'statement_id' => ['sometimes', 'nullable', 'uuid', 'exists:royalty_statements,id'],
            'summary' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
