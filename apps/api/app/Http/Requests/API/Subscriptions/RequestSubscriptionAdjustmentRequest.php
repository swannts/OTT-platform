<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class RequestSubscriptionAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_ADJUSTMENTS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'subscription_id' => ['sometimes', 'nullable', 'integer', 'exists:subscriptions,id'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plan,id'],
            'adjustment_type' => ['required', 'in:complimentary,extension,grace_period,reconciliation'],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
