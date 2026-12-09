<?php

namespace App\Http\Requests\API\Public;

use Illuminate\Foundation\Http\FormRequest;

class ListPublicBlogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category' => ['sometimes', 'nullable', 'string', 'max:120'],
            'featured' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:160'],
            'tag' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
