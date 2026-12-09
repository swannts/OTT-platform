<?php

namespace App\Http\Requests\API\Privacy;

use Illuminate\Foundation\Http\FormRequest;

class DecidePrivacyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
        ];
    }
}
