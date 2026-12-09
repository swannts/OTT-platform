<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateSuitabilityCriterionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SUITABILITY_MANAGE);
    }

    public function rules(): array
    {
        return [
            'label' => ['sometimes', 'required', 'string', 'max:160'],
            'label_bn' => ['sometimes', 'nullable', 'string', 'max:160'],
            'guidance' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ];
    }
}
