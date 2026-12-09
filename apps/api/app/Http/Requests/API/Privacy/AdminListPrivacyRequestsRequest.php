<?php

namespace App\Http\Requests\API\Privacy;

use Illuminate\Foundation\Http\FormRequest;

class AdminListPrivacyRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'in:received,in_review,approved,rejected,resolved'],
            'request_type' => ['sometimes', 'in:access_export,account_deletion'],
            'search' => ['sometimes', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
