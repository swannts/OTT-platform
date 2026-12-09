<?php

namespace App\Http\Requests\API\Departments;

use Illuminate\Foundation\Http\FormRequest;

class ShowDepartmentRequest extends FormRequest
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
