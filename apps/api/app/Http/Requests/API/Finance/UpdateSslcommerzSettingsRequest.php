<?php

namespace App\Http\Requests\API\Finance;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateSslcommerzSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::SETTINGS_INTEGRATIONS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'sandbox' => ['required', 'boolean'],
            'store_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'store_password' => ['sometimes', 'nullable', 'string', 'max:191'],
            'sandbox_store_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sandbox_store_password' => ['sometimes', 'nullable', 'string', 'max:191'],
            'live_store_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'live_store_password' => ['sometimes', 'nullable', 'string', 'max:191'],
        ];
    }
}
