<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ProposeMediaReplacementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), Permissions::MEDIA_VERSION_ACTIVATE);
    }

    public function rules(): array
    {
        return [
            'content_type' => ['required', 'string', 'in:entertainment,episode,video'],
            'content_id' => ['required', 'string', 'max:64'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
