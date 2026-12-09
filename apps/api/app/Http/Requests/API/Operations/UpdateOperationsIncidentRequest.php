<?php

namespace App\Http\Requests\API\Operations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateOperationsIncidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['acknowledged', 'resolved', 'open'])],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'summary' => ['sometimes', 'string', 'max:3000'],
        ];
    }
}
