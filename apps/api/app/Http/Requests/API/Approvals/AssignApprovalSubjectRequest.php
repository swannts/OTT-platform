<?php

namespace App\Http\Requests\API\Approvals;

use Illuminate\Foundation\Http\FormRequest;

class AssignApprovalSubjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'assigned_to' => ['present', 'nullable', 'integer', 'exists:users,id'],
        ];
    }
}
