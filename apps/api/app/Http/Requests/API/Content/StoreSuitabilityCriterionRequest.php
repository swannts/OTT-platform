<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class StoreSuitabilityCriterionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SUITABILITY_MANAGE);
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,63}$/', 'unique:content_suitability_criteria,code'],
            'label' => ['required', 'string', 'max:160'],
            'label_bn' => ['nullable', 'string', 'max:160'],
            'guidance' => ['nullable', 'string', 'max:2000'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ];
    }
}
