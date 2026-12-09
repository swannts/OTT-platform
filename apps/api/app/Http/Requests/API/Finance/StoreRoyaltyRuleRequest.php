<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreRoyaltyRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::FINANCE_ROYALTIES_MANAGE);
    }

    public function rules(): array
    {
        return [
            'partner_id' => ['required', 'uuid', 'exists:commercial_partners,id'],
            'content_type' => ['sometimes', 'nullable', 'in:movie,tvshow,episode,video'],
            'content_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'licensing_model' => ['required', 'in:fixed_fee,revenue_share,minimum_guarantee'],
            'percentage_bps' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'fixed_fee_minor' => ['sometimes', 'integer', 'min:0'],
            'minimum_guarantee_minor' => ['sometimes', 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'allocation_rule' => ['sometimes', 'string', 'max:64'],
            'revenue_source' => ['sometimes', 'in:ppv,subscription,advertising,all'],
            'allocation_weight_bps' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:effective_from'],
        ];
    }
}
