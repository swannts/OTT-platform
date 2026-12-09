<?php

namespace App\Http\Requests\API\Advertising;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListVastRevisionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'published', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
