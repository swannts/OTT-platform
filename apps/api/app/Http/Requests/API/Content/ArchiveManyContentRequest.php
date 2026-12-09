<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class ArchiveManyContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_ARCHIVE);
    }

    public function rules(): array
    {
        return [
            'content_ids' => ['required', 'array', 'min:1', 'max:25'],
            'content_ids.*' => ['required', 'string', 'distinct'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }
}
