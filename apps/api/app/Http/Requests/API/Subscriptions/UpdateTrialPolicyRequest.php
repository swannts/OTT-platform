<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateTrialPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_TRIALS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plan,id'],
            'trial_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:90'],
            'eligibility_rule' => ['sometimes', 'string', 'in:new_subscribers,all_users,winback'],
            'requires_payment_method' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'allowed_country_codes' => ['sometimes', 'nullable', 'array', 'max:249'],
            'allowed_country_codes.*' => ['string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_user_limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
