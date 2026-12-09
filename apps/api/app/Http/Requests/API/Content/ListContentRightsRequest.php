<?php

namespace App\Http\Requests\API\Content;

use App\Repositories\Content\ContentRightsRepository;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListContentRightsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_VIEW);
    }

    public function rules(): array
    {
        return [
            'content_type' => ['sometimes', Rule::in(array_keys(ContentRightsRepository::MODELS))],
            'content_id' => ['sometimes', 'string', 'max:64'],
            'expiring_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
