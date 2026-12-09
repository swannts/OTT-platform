<?php

namespace App\Http\Requests\API\SecurityGovernance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class StoreDelegationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SECURITY_GOVERNANCE_MANAGE);
    }

    public function rules(): array
    {
        return [
            'delegator_id' => ['required', 'integer', 'exists:users,id'],
            'delegate_id' => ['required', 'integer', 'exists:users,id', 'different:delegator_id'],
            'domain' => ['required', 'in:content,acquisition,media,media_quality,campaigns,refunds,expenses,budgets,partners,pages,faqs,blogs,advertising,privacy'],
            'starts_at' => ['required', 'date'],
            'expires_at' => ['required', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
