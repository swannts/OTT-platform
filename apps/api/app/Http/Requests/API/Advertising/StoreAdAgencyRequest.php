<?php

namespace App\Http\Requests\API\Advertising;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class StoreAdAgencyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'advertising.campaigns.manage');
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:191'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:191'],
        ];
    }
}
