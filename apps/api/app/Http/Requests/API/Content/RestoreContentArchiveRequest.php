<?php

namespace App\Http\Requests\API\Content;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

final class RestoreContentArchiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::CONTENT_ARCHIVE_RESTORE);
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }
}
