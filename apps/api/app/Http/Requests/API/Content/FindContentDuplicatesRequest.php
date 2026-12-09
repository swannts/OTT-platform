<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class FindContentDuplicatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_VIEW);
    }

    public function rules(): array
    {
        return [
            'content_type' => ['required', 'in:entertainment,video,episode'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'title_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'exclude_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
