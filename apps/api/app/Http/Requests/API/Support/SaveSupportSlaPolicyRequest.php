<?php

namespace App\Http\Requests\API\Support;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class SaveSupportSlaPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null
            && ExplicitPermission::allows($this->user(), Permissions::SUPPORT_TICKETS_MANAGE)
            && ExplicitPermission::allows($this->user(), Permissions::SUPPORT_SLA_MANAGE);
    }

    public function rules(): array
    {
        return [
            'first_response_minutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'resolution_minutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'is_active' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
