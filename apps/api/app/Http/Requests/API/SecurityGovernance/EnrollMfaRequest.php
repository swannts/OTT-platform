<?php

namespace App\Http\Requests\API\SecurityGovernance;

use Illuminate\Foundation\Http\FormRequest;

class EnrollMfaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_code' => ['sometimes', 'nullable', 'string', 'min:6', 'max:32'],
        ];
    }
}
