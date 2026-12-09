<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ExtendPpvRentalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::PPV_OPERATIONS_VIEW)
            && ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_PLANS_UPDATE);
    }

    public function rules(): array
    {
        return [
            'days' => ['required', 'integer', 'min:1', 'max:90'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
