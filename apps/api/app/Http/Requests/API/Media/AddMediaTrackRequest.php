<?php

namespace App\Http\Requests\API\Media;

use Illuminate\Foundation\Http\FormRequest;

class AddMediaTrackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:subtitle,audio'],
            'language' => ['required', 'string', 'regex:/^[a-zA-Z]{2,3}([-_][a-zA-Z0-9]{2,8})?$/'],
            'display_name' => ['sometimes', 'string', 'max:255'],
            'role' => ['sometimes', 'string', 'in:main,dub,commentary,description,captions,forced,other'],
            'is_default' => ['sometimes', 'boolean'],
            'is_forced' => ['sometimes', 'boolean'],
            'is_accessibility' => ['sometimes', 'boolean'],
            'is_original' => ['sometimes', 'boolean'],
            'is_dubbed' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:255'],
            'file' => ['required', 'file', 'max:51200'],
        ];
    }
}
