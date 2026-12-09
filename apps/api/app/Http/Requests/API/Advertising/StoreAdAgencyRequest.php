<?php

namespace App\Http\Requests\API\Advertising;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreAdAgencyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::ADVERTISING_CAMPAIGNS_MANAGE);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:191'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:191'],
        ];
    }
}
