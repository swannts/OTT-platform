<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DeactivateContentRightsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_SCHEDULE);
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['inactive', 'terminated'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
