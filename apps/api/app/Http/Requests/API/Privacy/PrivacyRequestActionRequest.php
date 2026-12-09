<?php

namespace App\Http\Requests\API\Privacy;

use Illuminate\Foundation\Http\FormRequest;

class PrivacyRequestActionRequest extends FormRequest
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
