<?php

namespace App\Http\Requests\API\Partners;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecidePartnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['active', 'rejected'])],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ];
    }
}
