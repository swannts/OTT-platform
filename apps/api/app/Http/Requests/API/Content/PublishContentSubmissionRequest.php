<?php

namespace App\Http\Requests\API\Content;

use Illuminate\Foundation\Http\FormRequest;

final class PublishContentSubmissionRequest extends FormRequest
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
