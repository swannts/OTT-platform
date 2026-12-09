<?php

namespace App\Http\Requests\API\Advertising;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

final class StoreAdAdvertiserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'advertising.campaigns.manage');
    }

    public function rules(): array
    {
        return [
            'agency_id' => ['sometimes', 'nullable', 'uuid', 'exists:ad_agencies,id'],
            'name' => ['required', 'string', 'max:191'],
            'billing_email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'currency' => ['sometimes', 'string', 'size:3'],
        ];
    }
}
