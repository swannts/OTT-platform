<?php

namespace App\Http\Requests\API\Privacy;

use Illuminate\Foundation\Http\FormRequest;

class StorePrivacyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'request_type' => ['required', 'in:access_export,account_deletion'],
            'customer_note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
