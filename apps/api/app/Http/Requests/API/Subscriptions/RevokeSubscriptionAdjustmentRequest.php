<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class RevokeSubscriptionAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_ADJUSTMENTS_APPROVE);
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
