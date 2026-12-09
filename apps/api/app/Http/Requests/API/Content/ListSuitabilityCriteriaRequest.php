<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ListSuitabilityCriteriaRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $value = $this->query('include_disabled');

        if (is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
            $this->merge(['include_disabled' => strtolower($value) === 'true']);
        }
    }

    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SUITABILITY_MANAGE)
            || ExplicitPermission::allows($this->user(), Permissions::CONTENT_SUITABILITY_REVIEW);
    }

    public function rules(): array
    {
        return [
            'include_disabled' => ['sometimes', 'boolean'],
        ];
    }
}
