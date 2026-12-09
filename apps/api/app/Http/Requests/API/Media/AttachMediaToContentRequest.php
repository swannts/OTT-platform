<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class AttachMediaToContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'media.update')
            && ExplicitPermission::allows($this->user(), 'content.update');
    }

    public function rules(): array
    {
        return [
            'content_type' => ['sometimes', 'string', 'in:entertainment,episode,video'],
            'content_id' => ['required', 'string', 'max:64'],
        ];
    }
}
