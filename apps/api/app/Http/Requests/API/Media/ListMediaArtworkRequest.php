<?php

namespace App\Http\Requests\API\Media;

use App\Support\Rbac\ExplicitPermission;
use Illuminate\Foundation\Http\FormRequest;

class ListMediaArtworkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExplicitPermission::allows($this->user(), 'media.view');
    }

    public function rules(): array
    {
        return [
            'category' => ['sometimes', 'string', 'in:poster,backdrop,thumbnail,artwork'],
            'search' => ['sometimes', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
