<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateContentLicenseWindowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SCHEDULE);
    }

    protected function prepareForValidation(): void
    {
        $countryCodes = $this->input('allowed_country_codes');
        if (is_array($countryCodes)) {
            $this->merge([
                'allowed_country_codes' => array_map(
                    static fn ($code) => is_string($code) ? strtoupper(trim($code)) : $code,
                    $countryCodes
                ),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'allowed_country_codes' => ['sometimes', 'array', 'max:249'],
            'allowed_country_codes.*' => [
                'required',
                'string',
                'size:2',
                'regex:/^[A-Z]{2}$/',
                'distinct:strict',
                Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at')),
            ],
        ];
    }
}
