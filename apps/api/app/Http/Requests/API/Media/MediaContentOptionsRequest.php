<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class MediaContentOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'content.view');
    }

    public function rules(): array
    {
        return [
            'search' => ['required', 'string', 'min:2', 'max:120'],
        ];
    }
}
