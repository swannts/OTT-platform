<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Foundation\Http\FormRequest;

class ApproveCmsRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'review_note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
