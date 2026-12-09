<?php

namespace App\Http\Requests\API\Departments;

use Illuminate\Foundation\Http\FormRequest;

class SaveDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $partial = $this->isMethod('put') || $this->isMethod('patch');

        return [
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'min:2', 'max:120'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:140', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'parent_id' => ['sometimes', 'nullable', 'uuid', 'exists:admin_departments,id'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'staff_ids' => ['sometimes', 'array', 'max:500'],
            'staff_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ];
    }

    public function validatedPayload(): array
    {
        $data = $this->validated();
        $data['reason'] = trim($data['reason']);
        abort_if(mb_strlen($data['reason']) < 5, 422, 'Explain the department change in at least five non-space characters.');

        return $data;
    }
}
