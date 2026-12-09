<?php

namespace App\Http\Requests\API\Media;

use Illuminate\Foundation\Http\FormRequest;

class DeleteMediaTrackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'priority' => ['sometimes', 'integer', 'min:1', 'max:255'],
        ];
    }
}
