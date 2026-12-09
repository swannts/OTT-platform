<?php

namespace App\Http\Requests\API\Privacy;

use Illuminate\Foundation\Http\FormRequest;

class ResolvePrivacyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'summary' => ['required', 'string', 'min:5', 'max:2000'],
            'evidence_reference' => ['required', 'string', 'max:255'],
        ];
    }
}
