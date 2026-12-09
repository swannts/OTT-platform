<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ListContentArchivesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_VIEW);
    }

    public function rules(): array
    {
        return [
            'content_type' => ['sometimes', 'in:entertainment,episode,video'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
