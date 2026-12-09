<?php

namespace App\Http\Requests\API\Public;

use Illuminate\Foundation\Http\FormRequest;

class PublicFaqRequest extends FormRequest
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
