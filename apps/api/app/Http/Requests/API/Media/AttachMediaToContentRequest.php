<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class AttachMediaToContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_UPDATE)
            && ExplicitPermission::allows($this->user(), Permissions::CONTENT_UPDATE);
    }

    public function rules(): array
    {
        return [
            'content_type' => ['sometimes', 'string', 'in:entertainment,episode,video'],
            'content_id' => ['required', 'string', 'max:64'],
        ];
    }
}
