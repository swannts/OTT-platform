<?php

namespace App\Http\Requests\API\Public;

use Illuminate\Foundation\Http\FormRequest;

class PublicExperienceQueryRequest extends FormRequest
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
