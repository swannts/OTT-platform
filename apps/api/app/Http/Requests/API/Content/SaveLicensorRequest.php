<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class SaveLicensorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::LICENSING_ACQUISITION_MANAGE);
    }

    protected function baseRules(bool $updating): array
    {
        return [
            'legal_name' => ['required', 'string', 'min:2', 'max:180'],
            'display_name' => ['nullable', 'string', 'max:180'],
            'country_code' => [
                'nullable',
                'string',
                'size:2',
                'regex:/^[A-Z]{2}$/',
                Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at')),
            ],
            'primary_contact_name' => ['nullable', 'string', 'max:160'],
            'primary_contact_email' => ['nullable', 'email', 'max:254'],
            'primary_contact_phone' => ['nullable', 'string', 'max:40'],
            'website_url' => ['nullable', 'url', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'status' => [$updating ? 'required' : 'prohibited', Rule::in(['active', 'inactive'])],
            'status_reason' => [$updating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:1000'],
        ];
    }
}
