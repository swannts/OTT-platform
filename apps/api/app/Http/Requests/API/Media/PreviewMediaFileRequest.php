<?php

namespace App\Http\Requests\API\Media;

use Illuminate\Foundation\Http\FormRequest;

class PreviewMediaFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
